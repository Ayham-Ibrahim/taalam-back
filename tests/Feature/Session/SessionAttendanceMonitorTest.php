<?php

namespace Tests\Feature\Session;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Package;
use App\Models\SessionAttendanceReport;
use App\Models\SessionAttendee;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BigBlueButtonService;
use App\Services\SessionAttendanceReportService as Reports;
use App\Services\SessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * مراقبة الحضور من تقرير BBB (SessionAttendanceReportService::monitor): مهلة 20 دقيقة، وأقل التقاء 10
 * دقائق (الافتراضي). تُعرض للأدمن فقط بلا أي أثر على النتيجة المحسومة أو المستحقات.
 */
class SessionAttendanceMonitorTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{0: list<array{bool, list<array{int, int}>}>, 1: string, 2: string}> */
    public static function cases(): iterable
    {
        // [moderator?, [[من دقيقة, إلى دقيقة], ...]] — دقائق من موعد الجلسة (60 دقيقة)
        yield '1 حضور عادي' => [[[true, [[0, 60]]], [false, [[3, 55]]]], ClassSession::OUTCOME_ATTENDED, Reports::REASON_MET];
        yield '1 اتفقا على الإنهاء بعد 15 دقيقة لقاء' => [[[true, [[0, 20]]], [false, [[5, 20]]]], ClassSession::OUTCOME_ATTENDED, Reports::REASON_MET];
        yield '2 التقيا 3 دقائق واتفقا على الإلغاء' => [[[true, [[0, 8]]], [false, [[5, 8]]]], ClassSession::OUTCOME_TEACHER_ABSENT, Reports::REASON_SHORT_MEETING];
        yield '3 المعلم بقي حتى المهلة والطالب خرج قبل وصوله' => [[[true, [[10, 25]]], [false, [[0, 5]]]], ClassSession::OUTCOME_STUDENT_NO_SHOW, Reports::REASON_TEACHER_WAITED];
        yield '4 المعلم خرج ثم دخل الطالب ولم يجده' => [[[true, [[0, 2]]], [false, [[10, 15]]]], ClassSession::OUTCOME_TEACHER_ABSENT, Reports::REASON_TEACHER_LEFT];
        yield '5 خرج الاثنان قبل المهلة دون لقاء' => [[[true, [[0, 2]]], [false, [[5, 8]]]], ClassSession::OUTCOME_TEACHER_ABSENT, Reports::REASON_TEACHER_LEFT];
        yield '6 الطالب لم يدخل والمعلم خرج فوراً' => [[[true, [[1, 2]]]], ClassSession::OUTCOME_STUDENT_NO_SHOW, Reports::REASON_STUDENT_NOT_JOINED];
        yield '6 الطالب دخل بعد المهلة' => [[[true, [[0, 60]]], [false, [[25, 60]]]], ClassSession::OUTCOME_STUDENT_NO_SHOW, Reports::REASON_STUDENT_NOT_JOINED];
        yield '7 الطالب دخل والمعلم لم يدخل' => [[[false, [[0, 30]]]], ClassSession::OUTCOME_TEACHER_ABSENT, Reports::REASON_TEACHER_NOT_JOINED];
        yield '7 المعلم دخل بعد المهلة' => [[[true, [[25, 60]]], [false, [[0, 60]]]], ClassSession::OUTCOME_TEACHER_ABSENT, Reports::REASON_TEACHER_NOT_JOINED];
        yield 'الدخول المبكر المسموح يُحسب' => [[[true, [[-4, 60]]], [false, [[-3, 60]]]], ClassSession::OUTCOME_ATTENDED, Reports::REASON_MET];
    }

    #[DataProvider('cases')]
    public function test_monitor_follows_the_rules(array $attendees, string $outcome, string $reason): void
    {
        $session = $this->createEndedSession();
        $this->report($session, array_map(fn ($a) => $this->attendee($session, $a[0], $a[1]), $attendees));

        $monitor = app(Reports::class)->monitor($session->load('attendanceReports'));

        $this->assertSame($reason, $monitor['reason']);
        $this->assertSame($outcome, $monitor['outcome']);
    }

    public function test_the_admin_is_not_counted_as_the_teacher(): void
    {
        $session = $this->createEndedSession();
        $this->report($session, [
            $this->attendee($session, true, [[0, 60]], BigBlueButtonService::ADMIN_USER_ID),
            $this->attendee($session, false, [[0, 60]]),
        ]);

        $this->assertSame(Reports::REASON_TEACHER_NOT_JOINED, app(Reports::class)->monitor($session->load('attendanceReports'))['reason']);
    }

    /** أُعيد إنشاء الغرفة: المعلم في الاجتماع الأول (0–12) والطالب في الثاني (10–60) — يُجمعان فيلتقيان */
    public function test_reports_of_a_recreated_room_are_combined(): void
    {
        $session = $this->createEndedSession();
        $this->report($session, [$this->attendee($session, true, [[0, 9]])], 'one', -5, 9);
        $this->report($session, [$this->attendee($session, true, [[10, 60]]), $this->attendee($session, false, [[10, 60]])], 'two', 10, 60);

        $monitor = app(Reports::class)->monitor($session->load('attendanceReports'));

        $this->assertSame(Reports::REASON_MET, $monitor['reason']);
        $this->assertCount(2, $monitor['reports']);
    }

    /** المعلم خرج (-3 → 6) ثم عاد (7) في نفس الاتصال بلا خروج بعدها — بقي حتى نهاية الاجتماع فالتقى الطالب */
    public function test_a_rejoin_within_one_connection_counts_until_the_meeting_ends(): void
    {
        $session = $this->createEndedSession();
        $at = fn (int $minutes) => ['timestamp' => $session->scheduled_at->clone()->addMinutes($minutes)->toIso8601String()];
        $teacher = $this->attendee($session, true, []);
        $teacher['sessions'] = [['joins' => [$at(-3), $at(7)], 'lefts' => [$at(6)]]];
        $this->report($session, [$teacher, $this->attendee($session, false, [[13, 51]])], 'one', -10, 54);

        $monitor = app(Reports::class)->monitor($session->load('attendanceReports'));

        $this->assertSame(Reports::REASON_MET, $monitor['reason']);
        $this->assertSame((9 + 47) * 60, $monitor['teacher_seconds']);
        $this->assertSame(38 * 60, $monitor['overlap_seconds']);
        $this->assertCount(2, $monitor['reports'][0]['participants'][0]['connections']);
    }

    public function test_reports_outside_the_session_time_are_ignored(): void
    {
        $session = $this->createEndedSession();
        // من موعد سابق قبل تغييره، وغرفة جُهّزت قبل الموعد ولم يدخلها أحد
        $this->report($session, [$this->attendee($session, true, [[-200, -150]]), $this->attendee($session, false, [[-200, -150]])], 'old', -200, -150);
        $this->report($session, [], 'empty', -20, 0);

        $this->assertNull(app(Reports::class)->monitor($session->load('attendanceReports')));

        $this->report($session, [$this->attendee($session, true, [[0, 60]])], 'now');

        $monitor = app(Reports::class)->monitor($session->load('attendanceReports'));
        $this->assertSame(Reports::REASON_STUDENT_NOT_JOINED, $monitor['reason']);
        $this->assertCount(1, $monitor['reports']);
    }

    public function test_the_monitor_does_not_change_the_settled_outcome(): void
    {
        $session = $this->createEndedSession();
        $this->report($session, [$this->attendee($session, true, [[0, 60]]), $this->attendee($session, false, [[0, 60]])]);

        app(SessionService::class)->completeEndedSessions();

        // لا أحد ضغط "انضم" — الحسم من سجل الانضمام كما هو، والتقرير للعرض فقط
        $this->assertNotSame(ClassSession::OUTCOME_ATTENDED, $session->fresh()->attendance_outcome);
    }

    public function test_the_admin_sees_the_monitor_in_the_list_and_its_details(): void
    {
        $session = $this->createEndedSession();
        $this->report($session, [$this->attendee($session, true, [[0, 60]]), $this->attendee($session, false, [[3, 55]])]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/class-sessions')
            ->assertOk()
            ->assertJsonPath('data.0.report_monitor', ['outcome' => ClassSession::OUTCOME_ATTENDED, 'reason' => Reports::REASON_MET]);

        $this->getJson("/api/class-sessions/{$session->id}/attendance-report")
            ->assertOk()
            ->assertJsonPath('data.reason', Reports::REASON_MET)
            ->assertJsonPath('data.overlap_seconds', 52 * 60)
            ->assertJsonCount(2, 'data.reports.0.participants');
    }

    public function test_only_the_admin_sees_the_attendance_details(): void
    {
        $session = $this->createEndedSession();
        Sanctum::actingAs($session->teacher->user);

        $this->getJson("/api/class-sessions/{$session->id}/attendance-report")->assertForbidden();
    }

    public function test_the_admin_joins_with_the_admin_user_id(): void
    {
        config(['services.bbb.url' => 'https://bbb.test/bigbluebutton/api', 'services.bbb.secret' => 'secret']);
        Http::fake(['*' => Http::response('<response><returncode>SUCCESS</returncode></response>')]);
        $session = $this->createEndedSession(now()->subMinutes(10));
        $session->update(['bbb_moderator_pw' => 'mp', 'join_url_teacher' => 'https://bbb.test/teacher']);

        $result = app(SessionService::class)->resolveJoinUrl($session->fresh(), User::factory()->admin()->create());

        $this->assertStringContainsString('userID=admin', $result['url']);
        $this->assertSame('https://bbb.test/teacher', app(SessionService::class)->resolveJoinUrl($session->fresh(), $session->teacher->user)['url']);
    }

    /** @param list<array> $attendees */
    private function report(ClassSession $session, array $attendees, string $instance = 'one', int $startMinutes = -5, int $finishMinutes = 60): void
    {
        $at = fn (int $minutes) => $session->scheduled_at->clone()->addMinutes($minutes);

        SessionAttendanceReport::create([
            'class_session_id' => $session->id,
            'internal_meeting_id' => "internal-{$session->id}-{$instance}",
            'started_at' => $at($startMinutes),
            'finished_at' => $at($finishMinutes),
            'payload' => [
                'meeting_id' => $session->bbb_meeting_id,
                'internal_meeting_id' => "internal-{$session->id}-{$instance}",
                'data' => ['start' => $at($startMinutes)->toIso8601String(), 'finish' => $at($finishMinutes)->toIso8601String(), 'attendees' => $attendees],
            ],
        ]);
    }

    /** @param list<array{int, int}> $connections دقائق من موعد الجلسة */
    private function attendee(ClassSession $session, bool $moderator, array $connections, ?string $extUserId = null): array
    {
        $at = fn (int $minutes) => $session->scheduled_at->clone()->addMinutes($minutes)->toIso8601String();
        $ext = $extUserId ?? 'w_'.uniqid();

        return [
            'ext_user_id' => $ext,
            'name' => $moderator ? 'Teacher' : 'Student',
            'moderator' => $moderator,
            'sessions' => array_map(fn ($c) => [
                'joins' => [['timestamp' => $at($c[0]), 'ext_userid' => $ext, 'event' => 'join']],
                'lefts' => [['timestamp' => $at($c[1]), 'ext_userid' => $ext, 'event' => 'left']],
            ], $connections),
        ];
    }

    private function createEndedSession(?\Illuminate\Support\Carbon $scheduledAt = null): ClassSession
    {
        $teacher = Teacher::create(['user_id' => User::factory()->teacher()->create()->id, 'teacher_type' => 'school', 'status' => 'verified']);
        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => Subject::create(['code' => 'ar-'.uniqid(), 'name_ar' => 'مادة'])->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 1,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 160,
            'platform_revenue' => 60,
            'status' => 'active',
            'approved_at' => now(),
        ]);
        $student = Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);
        $booking = Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'package_id' => $package->id,
            'amount_paid' => 160,
            'teacher_amount' => 100,
            'platform_amount' => 60,
            'margin_percent_snapshot' => 60,
            'sessions_total' => 1,
            'sessions_remaining' => 1,
            'status' => 'confirmed',
        ]);
        $session = $booking->sessions()->create([
            'teacher_id' => $teacher->id,
            'sequence_no' => 1,
            'scheduled_at' => $scheduledAt ?? now()->subHours(2)->startOfMinute(),
            'duration_min' => 60,
            'status' => 'scheduled',
            'bbb_meeting_id' => (string) Str::uuid(),
        ]);
        SessionAttendee::create([
            'class_session_id' => $session->id,
            'student_id' => $student->id,
            'booking_id' => $booking->id,
            'attendance' => 'registered',
        ]);

        return $session;
    }
}
