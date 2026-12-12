<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Package;
use App\Models\PackageSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * الأوقات المتاحة للباقة الفردية وقواعد الحجز الفوري (بلا موافقة المعلم).
 *
 * باقة "بأوقات": صفوف package_schedules فيها start_time — نطاق (start–end، يبدأ الطالب
 *   في أي خطوة booking_slot_step_minutes من بدايته) أو ساعة محددة (start_time بالضبط)،
 *   أو الاثنان معاً. الساعات بمنطقة الباقة (schedule_timezone) وتحل محل ساعات توفّر
 *   المعلم العامة.
 * باقة "أيام فقط" (القديمة): أيام بلا ساعات — الساعات من teacher_availability_times
 *   (يوم بلا نافذة = اليوم كله)، وفحصها باقٍ في BookingService كما كان.
 */
class PackageAvailabilityService
{
    /** أقصى مدى يُولَّد له الأوقات المتاحة في طلب واحد */
    public const MAX_RANGE_DAYS = 31;

    public function __construct(private readonly SettingsService $settings) {}

    public function durationMinutes(): int
    {
        return (int) $this->settings->get('session_duration_minutes', 60);
    }

    public function stepMinutes(): int
    {
        return max(5, (int) $this->settings->get('booking_slot_step_minutes', 30));
    }

    public function minNoticeMinutes(): int
    {
        return max(0, (int) round((float) $this->settings->get('booking_min_notice_hours', 3) * 60));
    }

    public function maxAdvanceDays(): int
    {
        return max(1, (int) $this->settings->get('booking_max_advance_days', 90));
    }

    public function hasTimedWindows(Package $package): bool
    {
        return $package->schedules()->whereNull('date')->whereNotNull('start_time')->exists();
    }

    /** لا حجز قبل الموعد بأقل من مهلة التحضير، ولا أبعد من المدى المسموح */
    public function assertWithinBookingWindow(Collection $anchors): void
    {
        $earliest = now()->addMinutes($this->minNoticeMinutes());
        $latest = now()->addDays($this->maxAdvanceDays());

        foreach ($anchors as $anchor) {
            if ($anchor->lt($earliest)) {
                $hours = round($this->minNoticeMinutes() / 60, 1);

                throw ValidationException::withMessages([
                    'slots' => ["يجب الحجز قبل موعد الجلسة بـ {$hours} ساعة على الأقل"],
                ]);
            }

            if ($anchor->gt($latest)) {
                throw ValidationException::withMessages([
                    'slots' => ["لا يمكن الحجز لأكثر من {$this->maxAdvanceDays()} يوماً مقدماً"],
                ]);
            }
        }
    }

    /** فترات إجازة المعلم (teacher_blackouts) — تواريخ بمنطقته، والحدّان شاملان */
    public function assertNotInBlackout(Package $package, Collection $anchors, int $durationMinutes): void
    {
        $blackouts = $this->blackoutsFor($package);

        foreach ($anchors as $anchor) {
            if ($this->inBlackout($blackouts, $anchor, $durationMinutes, $this->teacherTimezone($package))) {
                throw ValidationException::withMessages([
                    'slots' => ['أحد المواعيد المختارة يقع ضمن إجازة المعلم'],
                ]);
            }
        }
    }

    /** كل جلسة يجب أن توافق ساعة محددة بالضبط أو تقع بكاملها داخل نطاق وعلى خطوة منه */
    public function assertSlotsFitTimedWindows(Package $package, Collection $anchors, int $durationMinutes): void
    {
        $windows = $this->timedWindows($package);
        $timezone = $package->schedule_timezone ?? 'UTC';

        foreach ($anchors as $anchor) {
            $start = $anchor->copy()->setTimezone($timezone);

            if (! $this->startsForDay($windows, $start, $durationMinutes)->contains(fn (Carbon $c) => $c->eq($start))) {
                throw ValidationException::withMessages([
                    'slots' => ['أحد المواعيد المختارة ليس ضمن الأوقات المتاحة لهذه الباقة'],
                ]);
            }
        }
    }

    /**
     * أوقات البداية المتاحة للحجز بين تاريخين (شاملين، بمنطقة المشاهد) — بعد استبعاد ما
     * مضى/خارج مدى الحجز، وإجازات المعلم، وما يتعارض مع جلساته القائمة.
     *
     * @return array<int, array{starts_at: string, date: string, start_time: string}>
     */
    public function availableStarts(Package $package, string $fromDate, string $toDate, string $viewerTimezone): array
    {
        $durationMinutes = $this->durationMinutes();
        $rangeStart = Carbon::parse($fromDate, $viewerTimezone)->startOfDay();
        $rangeEnd = Carbon::parse($toDate, $viewerTimezone)->startOfDay()->addDay();

        $candidates = $this->hasTimedWindows($package)
            ? $this->timedCandidates($package, $rangeStart, $rangeEnd, $durationMinutes)
            : $this->dayOnlyCandidates($package, $rangeStart, $rangeEnd, $viewerTimezone, $durationMinutes);

        $earliest = now()->addMinutes($this->minNoticeMinutes());
        $latest = now()->addDays($this->maxAdvanceDays());
        $blackouts = $this->blackoutsFor($package);
        $teacherTimezone = $this->teacherTimezone($package);
        $busy = $this->busyIntervals($package, $rangeStart, $rangeEnd);

        return $candidates
            ->map(fn (Carbon $c) => $c->copy()->setTimezone(config('app.timezone')))
            ->filter(fn (Carbon $c) => $c->gte($rangeStart) && $c->lt($rangeEnd))
            ->filter(fn (Carbon $c) => $c->gte($earliest) && $c->lte($latest))
            ->reject(fn (Carbon $c) => $this->inBlackout($blackouts, $c, $durationMinutes, $teacherTimezone))
            ->reject(function (Carbon $c) use ($busy, $durationMinutes) {
                $end = $c->copy()->addMinutes($durationMinutes);

                return $busy->contains(fn (array $b) => $b[0]->lt($end) && $c->lt($b[1]));
            })
            ->unique(fn (Carbon $c) => $c->getTimestamp())
            ->sortBy(fn (Carbon $c) => $c->getTimestamp())
            ->values()
            ->map(function (Carbon $c) use ($viewerTimezone) {
                $local = $c->copy()->setTimezone($viewerTimezone);

                return [
                    'starts_at' => $c->toIso8601String(),
                    'date' => $local->toDateString(),
                    'start_time' => $local->format('H:i'),
                ];
            })
            ->all();
    }

    /** @return Collection<int, PackageSchedule> */
    private function timedWindows(Package $package): Collection
    {
        return $package->schedules()->whereNull('date')->whereNotNull('start_time')
            ->get(['id', 'day_of_week', 'start_time', 'end_time']);
    }

    /**
     * أوقات البداية الممكنة في يوم $day (بمنطقة الباقة) من صفوفه. الساعة المحددة كما هي،
     * والنطاق من بدايته بخطوة ثابتة ما دامت الجلسة كلها تنتهي داخله.
     *
     * @return Collection<int, Carbon>
     */
    private function startsForDay(Collection $windows, Carbon $day, int $durationMinutes): Collection
    {
        $step = $this->stepMinutes();

        return $windows->where('day_of_week', $day->dayOfWeek)->flatMap(function (PackageSchedule $window) use ($day, $durationMinutes, $step) {
            $windowStart = $day->copy()->setTimeFromTimeString((string) $window->start_time);

            if ($window->slotType() === PackageSchedule::SLOT_FIXED) {
                return [$windowStart];
            }

            $windowEnd = $day->copy()->setTimeFromTimeString((string) $window->end_time);
            $starts = [];

            for ($t = $windowStart->copy(); $t->copy()->addMinutes($durationMinutes)->lte($windowEnd); $t->addMinutes($step)) {
                $starts[] = $t->copy();
            }

            return $starts;
        })->values();
    }

    private function timedCandidates(Package $package, Carbon $rangeStart, Carbon $rangeEnd, int $durationMinutes): Collection
    {
        $windows = $this->timedWindows($package);
        $timezone = $package->schedule_timezone ?? 'UTC';

        return $this->daysCovering($rangeStart, $rangeEnd, $timezone)
            ->flatMap(fn (Carbon $day) => $this->startsForDay($windows, $day, $durationMinutes));
    }

    /**
     * الباقة القديمة (أيام فقط): يوم الطالب المحلي ضمن أيام الباقة (نفس assertDateMatchesPackageDays)،
     * والساعات من نوافذ توفّر المعلم بمنطقته — يوم بلا نافذة متاح طوال اليوم.
     */
    private function dayOnlyCandidates(Package $package, Carbon $rangeStart, Carbon $rangeEnd, string $viewerTimezone, int $durationMinutes): Collection
    {
        $packageDays = $package->schedules()->pluck('day_of_week')->map(fn ($d) => (int) $d)->all();
        $teacherWindows = $package->teacher->availabilityTimes()->get(['day_of_week', 'start_time', 'end_time']);
        $timezone = $this->teacherTimezone($package);
        $step = $this->stepMinutes();

        return $this->daysCovering($rangeStart, $rangeEnd, $timezone)->flatMap(function (Carbon $day) use ($teacherWindows, $durationMinutes, $step) {
            $dayWindows = $teacherWindows->where('day_of_week', $day->dayOfWeek);
            $ranges = $dayWindows->isEmpty()
                ? [[$day->copy()->startOfDay(), $day->copy()->startOfDay()->addDay()]]
                : $dayWindows->map(fn ($w) => [
                    $day->copy()->setTimeFromTimeString((string) $w->start_time),
                    $day->copy()->setTimeFromTimeString((string) $w->end_time),
                ])->all();

            $starts = [];

            foreach ($ranges as [$from, $to]) {
                for ($t = $from->copy(); $t->copy()->addMinutes($durationMinutes)->lte($to); $t->addMinutes($step)) {
                    $starts[] = $t->copy();
                }
            }

            return $starts;
        })->filter(fn (Carbon $c) => in_array($c->copy()->setTimezone($viewerTimezone)->dayOfWeek, $packageDays, true))->values();
    }

    /** أيام منطقة $timezone التي تغطي المدى، بيوم هامش من كل طرف لفارق المناطق */
    private function daysCovering(Carbon $rangeStart, Carbon $rangeEnd, string $timezone): Collection
    {
        $day = $rangeStart->copy()->setTimezone($timezone)->startOfDay()->subDay();
        $last = $rangeEnd->copy()->setTimezone($timezone)->startOfDay()->addDay();
        $days = collect();

        while ($day->lte($last)) {
            $days->push($day->copy());
            $day->addDay();
        }

        return $days;
    }

    /** نفس شرط busySlots: جلسات المعلم القائمة فعلاً (حضور باشتراك حي) التي لم تنتهِ */
    private function busyIntervals(Package $package, Carbon $rangeStart, Carbon $rangeEnd): Collection
    {
        return ClassSession::where('teacher_id', $package->teacher_id)
            ->whereIn('status', ['scheduled', 'active'])
            ->where('scheduled_at', '<', $rangeEnd->copy()->setTimezone(config('app.timezone')))
            ->where('scheduled_at', '>', $rangeStart->copy()->setTimezone(config('app.timezone'))->subDay())
            ->where(fn ($q) => $q->whereDoesntHave('attendees')
                ->orWhereHas('attendees', fn ($a) => ClassSession::constrainToLiveAttendee($a, excludeLapsedHolds: true)))
            ->get(['scheduled_at', 'duration_min'])
            ->map(fn (ClassSession $s) => [$s->scheduled_at->copy(), $s->scheduled_at->copy()->addMinutes($s->duration_min)]);
    }

    private function blackoutsFor(Package $package): Collection
    {
        return $package->teacher->blackouts()
            ->whereDate('end_date', '>=', now()->subDay()->toDateString())
            ->get(['start_date', 'end_date']);
    }

    private function inBlackout(Collection $blackouts, Carbon $start, int $durationMinutes, string $teacherTimezone): bool
    {
        if ($blackouts->isEmpty()) {
            return false;
        }

        $startDate = $start->copy()->setTimezone($teacherTimezone)->toDateString();
        $endDate = $start->copy()->addMinutes($durationMinutes)->subSecond()->setTimezone($teacherTimezone)->toDateString();

        return $blackouts->contains(fn ($b) => $b->start_date->toDateString() <= $endDate && $startDate <= $b->end_date->toDateString());
    }

    private function teacherTimezone(Package $package): string
    {
        return $package->loadMissing('teacher.user')->teacher?->user?->timezone ?? 'UTC';
    }
}
