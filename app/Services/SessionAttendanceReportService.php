<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\SessionAttendanceReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * تقرير BBB بعد انتهاء الاجتماع (meta_analytics-callback-url): دخول وخروج كل مشارك — يُحفظ كما وصل،
 * ويُستنتج منه حضور الجلسة للمراقبة فقط (monitor) بلا أثر على النتيجة المحسومة أو المستحقات.
 *
 * لا يُربط المشارك بمستخدم بعينه — الدور وحده يكفي: moderator = المعلم، والباقي طلاب. الأدمن يدخل
 * مشرفاً أيضاً فيُستبعد بـ userID ثابت (BigBlueButtonService::ADMIN_USER_ID) لا يحمله غيره.
 */
class SessionAttendanceReportService
{
    public const REASON_TEACHER_NOT_JOINED = 'teacher_not_joined';

    public const REASON_STUDENT_NOT_JOINED = 'student_not_joined';

    public const REASON_MET = 'met';

    public const REASON_SHORT_MEETING = 'short_meeting';

    public const REASON_TEACHER_WAITED = 'teacher_waited';

    public const REASON_TEACHER_LEFT = 'teacher_left';

    public function __construct(private readonly SettingsService $settings) {}

    /** يحفظ التقرير لجلسته (meeting_id = bbb_meeting_id) — null لتقرير لا يخص أي جلسة أو ناقص */
    public function store(array $payload): ?SessionAttendanceReport
    {
        $session = filled($payload['meeting_id'] ?? null)
            ? ClassSession::where('bbb_meeting_id', $payload['meeting_id'])->first()
            : null;
        $internalId = $payload['internal_meeting_id'] ?? null;
        $start = $this->time($payload['data']['start'] ?? null);
        $finish = $this->time($payload['data']['finish'] ?? null);

        if (! $session || ! filled($internalId) || ! $start || ! $finish) {
            Log::warning('bbb.analytics_callback_ignored', ['meeting_id' => $payload['meeting_id'] ?? null]);

            return null;
        }

        return SessionAttendanceReport::updateOrCreate(
            ['internal_meeting_id' => $internalId],
            ['class_session_id' => $session->id, 'started_at' => $start, 'finished_at' => $finish, 'payload' => $payload],
        );
    }

    /**
     * نتيجة الحضور كما يراها تقرير BBB (محمّلة attendanceReports) — null إن لم يصل تقرير للموعد الحالي.
     * تقارير الجلسة كلها ضمن وقتها تُجمع (أُعيد إنشاء الغرفة = اجتماع وتقرير جديد)، ويُستبعد تقرير من
     * موعد سابق قبل تغييره، وغرفة جُهّزت قبل الموعد ولم يدخلها أحد. الأوقات تُقصّ على نافذة الجلسة.
     *
     * المهلة (student_no_show_after_minutes) من الموعد، ويُقبل الدخول المبكر المسموح قبله:
     * 1. المعلم لم يدخل في المهلة → غياب المعلم (ولو دخل الطالب، أو لم يدخل أحد).
     * 2. لم يدخل أي طالب في المهلة → غياب الطالب، أياً كان وقت خروج المعلم.
     * 3. التقيا attendance_min_overlap_minutes على الأقل → حضور (ولو أنهيا الحصة مبكراً).
     * 4. التقيا أقل منها → غياب المعلم (اتفقا على الإلغاء).
     * 5. لم يلتقيا: المعلم في الغرفة عند انتهاء المهلة → غياب الطالب، وإلا غياب المعلم (خرج قبلها).
     *
     * @return array{outcome: string, reason: string, deadline: Carbon, min_overlap_minutes: int, teacher_first_join: ?Carbon, student_first_join: ?Carbon, teacher_seconds: int, student_seconds: int, overlap_seconds: int, reports: list<array>}|null
     */
    public function monitor(ClassSession $session): ?array
    {
        $windowStart = $session->scheduled_at->clone()->subMinutes(SessionService::EARLY_JOIN_MINUTES);
        $endsAt = $session->scheduled_at->clone()->addMinutes($session->duration_min);
        $deadline = $session->scheduled_at->clone()->addMinutes((int) $this->settings->get('student_no_show_after_minutes', 20))->min($endsAt);
        $minOverlapMinutes = (int) $this->settings->get('attendance_min_overlap_minutes', 10);

        $reports = $session->attendanceReports
            ->filter(fn (SessionAttendanceReport $report) => $report->finished_at->gte($windowStart) && $report->started_at->lte($endsAt))
            ->map(fn (SessionAttendanceReport $report) => ['report' => $report, 'participants' => $this->participants($report)])
            ->filter(fn (array $item) => $item['participants']->isNotEmpty())
            ->values();

        if ($reports->isEmpty()) {
            return null;
        }

        $participants = $reports->flatMap(fn (array $item) => $item['participants']);
        $presence = fn (string $role) => $this->union($this->clip(
            $participants->where('role', $role)->flatMap(fn ($p) => $p['intervals'])->all(),
            $windowStart,
            $endsAt,
        ));

        $teacher = $presence('teacher');
        $students = $presence('student');
        $overlap = $this->length($this->intersect($teacher, $students));
        $teacherFirstJoin = $teacher ? $teacher[0][0] : null;
        $studentFirstJoin = $students ? $students[0][0] : null;
        $teacherAtDeadline = collect($teacher)->contains(fn ($i) => $i[0] <= $deadline->timestamp && $i[1] >= $deadline->timestamp);

        $reason = match (true) {
            $teacherFirstJoin === null || $teacherFirstJoin > $deadline->timestamp => self::REASON_TEACHER_NOT_JOINED,
            $studentFirstJoin === null || $studentFirstJoin > $deadline->timestamp => self::REASON_STUDENT_NOT_JOINED,
            $overlap >= min($minOverlapMinutes, $session->duration_min) * 60 => self::REASON_MET,
            $overlap > 0 => self::REASON_SHORT_MEETING,
            $teacherAtDeadline => self::REASON_TEACHER_WAITED,
            default => self::REASON_TEACHER_LEFT,
        };

        return [
            'outcome' => match ($reason) {
                self::REASON_MET => ClassSession::OUTCOME_ATTENDED,
                self::REASON_STUDENT_NOT_JOINED, self::REASON_TEACHER_WAITED => ClassSession::OUTCOME_STUDENT_NO_SHOW,
                default => ClassSession::OUTCOME_TEACHER_ABSENT,
            },
            'reason' => $reason,
            'deadline' => $deadline,
            'min_overlap_minutes' => $minOverlapMinutes,
            'teacher_first_join' => $teacherFirstJoin ? Carbon::createFromTimestamp($teacherFirstJoin, config('app.timezone')) : null,
            'student_first_join' => $studentFirstJoin ? Carbon::createFromTimestamp($studentFirstJoin, config('app.timezone')) : null,
            'teacher_seconds' => $this->length($teacher),
            'student_seconds' => $this->length($students),
            'overlap_seconds' => $overlap,
            'reports' => $reports->map(fn (array $item) => [
                'internal_meeting_id' => $item['report']->internal_meeting_id,
                'started_at' => $item['report']->started_at,
                'finished_at' => $item['report']->finished_at,
                'participants' => $item['participants']->map(fn ($p) => [
                    'role' => $p['role'],
                    'name' => $p['name'],
                    'connections' => array_map(fn ($i) => [
                        'joined_at' => Carbon::createFromTimestamp($i[0], config('app.timezone')),
                        'left_at' => Carbon::createFromTimestamp($i[1], config('app.timezone')),
                    ], $p['intervals']),
                    'seconds' => $this->length($this->union($this->clip($p['intervals'], $windowStart, $endsAt))),
                ])->values()->all(),
            ])->all(),
        ];
    }

    /**
     * مشاركو تقرير واحد بفترات حضورهم، بلا الأدمن. الاتصالات المتداخلة (تبويبان معاً) تُدمج عند الحساب.
     *
     * @return Collection<int, array{role: string, name: string, intervals: list<array{int, int}>}>
     */
    private function participants(SessionAttendanceReport $report): Collection
    {
        $finish = $report->finished_at->timestamp;

        return collect($report->payload['data']['attendees'] ?? [])
            ->reject(fn ($attendee) => ($attendee['ext_user_id'] ?? null) === BigBlueButtonService::ADMIN_USER_ID)
            ->map(fn ($attendee) => [
                'role' => ($attendee['moderator'] ?? false) ? 'teacher' : 'student',
                'name' => (string) ($attendee['name'] ?? ''),
                'intervals' => collect($attendee['sessions'] ?? [])
                    ->flatMap(fn ($connection) => $this->connectionIntervals($connection, $finish))
                    ->sortBy(fn ($i) => $i[0])
                    ->values()
                    ->all(),
            ])
            ->filter(fn ($p) => $p['intervals'] !== [])
            ->values();
    }

    /**
     * فترات عنصر واحد من sessions: قد يحوي أكثر من دخول وخروج (خرج ثم عاد)، فيُقابَل كل دخول بأول
     * خروج بعده. دخول بلا خروج بعده بقي حتى نهاية الاجتماع، وخروج بلا دخول قبله يُهمل.
     *
     * @return list<array{int, int}>
     */
    private function connectionIntervals(array $connection, int $finish): array
    {
        $events = collect($connection['joins'] ?? [])->map(fn ($e) => [$this->time($e['timestamp'] ?? null)?->timestamp, 'join'])
            ->concat(collect($connection['lefts'] ?? [])->map(fn ($e) => [$this->time($e['timestamp'] ?? null)?->timestamp, 'left']))
            ->filter(fn ($e) => $e[0] !== null)
            ->sortBy(fn ($e) => [$e[0], $e[1] === 'join' ? 0 : 1]);

        $intervals = [];
        $open = null;

        foreach ($events as [$at, $type]) {
            if ($type === 'join') {
                $open ??= $at;
            } elseif ($open !== null) {
                $intervals[] = [$open, $at];
                $open = null;
            }
        }

        if ($open !== null) {
            $intervals[] = [$open, max($finish, $open)];
        }

        return $intervals;
    }

    /** @param list<array{int, int}> $intervals */
    private function clip(array $intervals, Carbon $from, Carbon $to): array
    {
        return collect($intervals)
            ->map(fn ($i) => [max($i[0], $from->timestamp), min($i[1], $to->timestamp)])
            ->filter(fn ($i) => $i[1] > $i[0])
            ->values()
            ->all();
    }

    /** @param list<array{int, int}> $intervals */
    private function union(array $intervals): array
    {
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($intervals as $interval) {
            if ($merged && $interval[0] <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $interval[1]);
            } else {
                $merged[] = $interval;
            }
        }

        return $merged;
    }

    /** تقاطع قائمتين مدموجتين (union) */
    private function intersect(array $a, array $b): array
    {
        $result = [];

        foreach ($a as $x) {
            foreach ($b as $y) {
                $start = max($x[0], $y[0]);
                $end = min($x[1], $y[1]);

                if ($end > $start) {
                    $result[] = [$start, $end];
                }
            }
        }

        return $result;
    }

    private function length(array $intervals): int
    {
        return array_sum(array_map(fn ($i) => $i[1] - $i[0], $intervals));
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
