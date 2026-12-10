<?php

namespace Tests\Feature\Session;

use App\Models\ClassSession;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BigBlueButtonService;
use App\Services\SessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * تقرير الجلسة PDF يأتي من BBB كتنسيق report_pdf لكل تسجيل في getRecordings —
 * يُجلب دورياً ضمن نافذة البحث، ولكل الجلسات القديمة عبر sessions:fetch-bbb-reports.
 */
class FetchBbbReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_collects_reports_per_meeting_ordered_by_start_time(): void
    {
        config(['services.bbb.url' => 'https://meet.example/bigbluebutton/api', 'services.bbb.secret' => 'secret']);

        Http::fake(['meet.example/*' => Http::response(<<<'XML'
            <response><returncode>SUCCESS</returncode><recordings>
              <recording><meetingID>meeting-a</meetingID><published>true</published><startTime>2000000</startTime><endTime>2600000</endTime>
                <playback>
                  <format><type>video_mp4</type><url>https://meet.example/video_mp4/r2</url></format>
                  <format><type>report_pdf</type><url>https://meet.example/reports/pdf/r2</url></format>
                </playback></recording>
              <recording><meetingID>meeting-a</meetingID><published>true</published><startTime>1000000</startTime><endTime>1300000</endTime>
                <playback><format><type>report_pdf</type><url>https://meet.example/reports/pdf/r1</url></format></playback></recording>
              <recording><meetingID>meeting-b</meetingID><published>true</published><startTime>1000000</startTime><endTime>1300000</endTime>
                <playback><format><type>presentation</type><url>https://meet.example/presentation/r3</url></format></playback></recording>
            </recordings></response>
            XML)]);

        $this->assertSame(
            ['meeting-a' => [
                ['url' => 'https://meet.example/reports/pdf/r1', 'start' => 1000, 'end' => 1300],
                ['url' => 'https://meet.example/reports/pdf/r2', 'start' => 2000, 'end' => 2600],
            ]],
            app(BigBlueButtonService::class)->getMeetingReports(['meeting-a', 'meeting-b']),
        );
    }

    public function test_it_saves_reports_for_ended_sessions_inside_the_lookup_window_only(): void
    {
        $teacher = $this->createTeacher();
        $recent = $this->createSession($teacher, now()->subHours(2), 'meeting-a');
        $old = $this->createSession($teacher, now()->subDays(30), 'meeting-b');
        $this->createSession($teacher, now()->addHour(), 'meeting-c');

        $this->mock(BigBlueButtonService::class, function ($mock) use ($recent) {
            $mock->shouldReceive('getMeetingReports')->once()->with(['meeting-a'])
                ->andReturn(['meeting-a' => [$this->report('r1', $recent->scheduled_at, 50)]]);
        });

        $this->assertSame(1, app(SessionService::class)->fetchAvailableReports());
        $this->assertSame(['https://meet.example/reports/pdf/r1'], $recent->fresh()->bbb_report_urls);
        $this->assertNull($old->fresh()->bbb_report_urls);
    }

    public function test_it_keeps_only_reports_of_meetings_within_the_session_time(): void
    {
        // غرفة أُنشئت عند الحجز قبل الموعد بيوم وأغلقها BBB بعد 5 دقائق، واجتماع بعد نهاية الموعد.
        $teacher = $this->createTeacher();
        $session = $this->createSession($teacher, now()->subHours(2), 'meeting-a');
        $session->update(['bbb_report_urls' => ['https://meet.example/reports/pdf/early']]);
        $unchanged = $this->createSession($teacher, now()->subHours(3), 'meeting-b');
        $unchanged->update(['bbb_report_urls' => ['https://meet.example/reports/pdf/b']]);
        $scheduledAt = $session->scheduled_at;

        $this->mock(BigBlueButtonService::class, function ($mock) use ($scheduledAt, $unchanged) {
            $mock->shouldReceive('getMeetingReports')->once()->andReturn([
                'meeting-a' => [
                    $this->report('early', $scheduledAt->clone()->subDay(), 5),
                    $this->report('prewarm', $scheduledAt->clone()->subMinutes(10), 40),
                    $this->report('rejoin', $scheduledAt->clone()->addMinutes(45), 30),
                    $this->report('late', $scheduledAt->clone()->addMinutes(90), 5),
                ],
                'meeting-b' => [$this->report('b', $unchanged->scheduled_at, 60)],
            ]);
        });

        $this->assertSame(1, app(SessionService::class)->fetchAvailableReports());
        $this->assertSame(
            ['https://meet.example/reports/pdf/prewarm', 'https://meet.example/reports/pdf/rejoin'],
            $session->fresh()->bbb_report_urls,
        );
    }

    public function test_it_clears_a_saved_report_that_is_outside_the_session_time(): void
    {
        $teacher = $this->createTeacher();
        $session = $this->createSession($teacher, now()->subHours(2), 'meeting-a');
        $session->update(['bbb_report_urls' => ['https://meet.example/reports/pdf/early']]);

        $this->mock(BigBlueButtonService::class, function ($mock) use ($session) {
            $mock->shouldReceive('getMeetingReports')->once()->andReturn([
                'meeting-a' => [$this->report('early', $session->scheduled_at->clone()->subDay(), 5)],
            ]);
        });

        $this->assertSame(1, app(SessionService::class)->fetchAvailableReports());
        $this->assertSame([], $session->fresh()->bbb_report_urls);
    }

    public function test_backfill_command_includes_old_sessions(): void
    {
        $teacher = $this->createTeacher();
        $old = $this->createSession($teacher, now()->subDays(60), 'meeting-old');

        $this->mock(BigBlueButtonService::class, function ($mock) use ($old) {
            $mock->shouldReceive('getMeetingReports')->once()->with(['meeting-old'])
                ->andReturn(['meeting-old' => [$this->report('old', $old->scheduled_at, 60)]]);
        });

        $this->artisan('sessions:fetch-bbb-reports')->assertSuccessful();
        $this->assertSame(['https://meet.example/reports/pdf/old'], $old->fresh()->bbb_report_urls);
    }

    public function test_report_urls_are_shown_to_admins_and_session_teacher(): void
    {
        $teacher = $this->createTeacher();
        $session = $this->createSession($teacher, now()->subHours(2), 'meeting-a');
        $session->update(['bbb_report_urls' => ['https://meet.example/reports/pdf/r1']]);

        $this->actingAs(User::factory()->admin()->create())->getJson("/api/class-sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('data.bbb_report_urls', ['https://meet.example/reports/pdf/r1']);

        $this->actingAs($teacher->user)->getJson("/api/class-sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('data.bbb_report_urls', ['https://meet.example/reports/pdf/r1']);
    }

    /** @return array{url: string, start: int, end: int} */
    private function report(string $name, \Illuminate\Support\Carbon $start, int $minutes): array
    {
        return ['url' => "https://meet.example/reports/pdf/{$name}", 'start' => $start->timestamp, 'end' => $start->timestamp + $minutes * 60];
    }

    private function createTeacher(): Teacher
    {
        $user = User::factory()->teacher()->create();

        return Teacher::create(['user_id' => $user->id, 'teacher_type' => 'school', 'status' => 'verified']);
    }

    private function createSession(Teacher $teacher, \Illuminate\Support\Carbon $scheduledAt, string $bbbMeetingId): ClassSession
    {
        return ClassSession::create([
            'teacher_id' => $teacher->id,
            'sequence_no' => 1,
            'scheduled_at' => $scheduledAt,
            'duration_min' => 60,
            'status' => 'scheduled',
            'bbb_meeting_id' => $bbbMeetingId,
        ]);
    }
}
