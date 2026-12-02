<?php

namespace Tests\Feature\Session;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BigBlueButtonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** تقرير BBB بعد انتهاء الاجتماع (meta_analytics-callback-url): يُطلب في create ويُحفظ بتوقيع صحيح فقط */
class BbbAnalyticsCallbackTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-bbb-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bbb.url' => 'https://bbb.test/bigbluebutton/api', 'services.bbb.secret' => self::SECRET]);
    }

    public function test_create_meeting_asks_bbb_to_send_the_report(): void
    {
        Http::fake(['*' => Http::response('<response><returncode>SUCCESS</returncode><running>false</running></response>')]);

        app(BigBlueButtonService::class)->createMeeting('m-1', 'Room', 'ap', 'mp');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/create?')
            && str_contains(urldecode($request->url()), 'meta_analytics-callback-url='.route('bbb.analytics-callback')));
    }

    public function test_a_report_without_a_valid_signature_is_rejected(): void
    {
        $payload = $this->payload($this->createSession());

        $this->postJson('/api/webhooks/bbb/analytics', $payload)->assertStatus(401);
        $this->postJson('/api/webhooks/bbb/analytics', $payload, ['Authorization' => 'Bearer '.$this->token(secret: 'wrong')])->assertStatus(401);
        $this->postJson('/api/webhooks/bbb/analytics', $payload, ['Authorization' => 'Bearer '.$this->token(expiresIn: -60)])->assertStatus(401);

        $this->assertDatabaseCount('session_attendance_reports', 0);
    }

    public function test_a_signed_report_is_stored_for_its_session(): void
    {
        $session = $this->createSession();
        $payload = $this->payload($session);

        $this->postJson('/api/webhooks/bbb/analytics', $payload, ['Authorization' => 'Bearer '.$this->token()])->assertOk();
        // إعادة إرسال نفس الاجتماع تُحدّث صفه لا تكرره
        $this->postJson('/api/webhooks/bbb/analytics', $payload, ['Authorization' => 'Bearer '.$this->token()])->assertOk();

        $this->assertDatabaseCount('session_attendance_reports', 1);
        $report = $session->attendanceReports()->first();
        $this->assertSame("internal-{$session->id}", $report->internal_meeting_id);
        $this->assertSame($payload['data']['attendees'], $report->payload['data']['attendees']);
    }

    public function test_a_report_of_an_unknown_meeting_is_ignored(): void
    {
        $payload = ['meeting_id' => 'unknown'] + $this->payload($this->createSession());

        $this->postJson('/api/webhooks/bbb/analytics', $payload, ['Authorization' => 'Bearer '.$this->token()])->assertOk();

        $this->assertDatabaseCount('session_attendance_reports', 0);
    }

    /** نفس شكل تقرير BBB 2.6 الحقيقي */
    private function payload(ClassSession $session): array
    {
        $at = fn (int $minutes) => $session->scheduled_at->clone()->addMinutes($minutes)->toIso8601String();

        return [
            'version' => '1.0',
            'meeting_id' => $session->bbb_meeting_id,
            'internal_meeting_id' => "internal-{$session->id}",
            'data' => [
                'metadata' => ['meeting_name' => "TAALAM Session #{$session->id}"],
                'start' => $at(-5),
                'finish' => $at(60),
                'attendees' => [[
                    'ext_user_id' => 'w_1',
                    'name' => 'Teacher',
                    'moderator' => true,
                    'sessions' => [[
                        'joins' => [['timestamp' => $at(0), 'ext_userid' => 'w_1', 'event' => 'join']],
                        'lefts' => [['timestamp' => $at(60), 'ext_userid' => 'w_1', 'event' => 'left']],
                    ]],
                ]],
            ],
        ];
    }

    private function token(string $secret = self::SECRET, int $expiresIn = 86400): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $header = $encode(json_encode(['typ' => 'JWT', 'alg' => 'HS512']));
        $payload = $encode(json_encode(['exp' => now()->timestamp + $expiresIn]));

        return "{$header}.{$payload}.".$encode(hash_hmac('sha512', "{$header}.{$payload}", $secret, true));
    }

    private function createSession(): ClassSession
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

        return $booking->sessions()->create([
            'teacher_id' => $teacher->id,
            'sequence_no' => 1,
            'scheduled_at' => now()->subHours(2),
            'duration_min' => 60,
            'status' => 'scheduled',
            'bbb_meeting_id' => (string) Str::uuid(),
        ]);
    }
}
