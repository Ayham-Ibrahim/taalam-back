<?php

namespace Tests\Feature\Admin;

use App\Models\Booking;
use App\Models\Package;
use App\Models\SessionAttendee;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WhatsAppBroadcast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGES_URL = 'https://graph.facebook.com/v21.0/123456789/messages';

    private const TEMPLATES_URL = 'https://graph.facebook.com/v21.0/waba-1/message_templates*';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.enabled' => true,
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => '123456789',
            'services.whatsapp.business_account_id' => 'waba-1',
            'services.whatsapp.graph_version' => 'v21.0',
        ]);

        $this->admin = User::factory()->admin()->create();
    }

    public function test_sends_the_template_to_each_matching_student_and_links_the_logs(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $teacher = $this->teacher();
        $paid = $this->student('سارة', '971501111111');
        $this->book($paid, $teacher, 'active');
        $pending = $this->student('خالد', '971502222222');
        $this->book($pending, $teacher, 'pending_payment');
        $this->student('ليلى', '971503333333');

        $this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts', [
            'template' => 'general_notice',
            'language' => 'ar',
            'parameters' => ['مرحباً {name}', 'لديك جلسة غداً'],
            'filters' => ['audience' => 'students', 'teacher_id' => $teacher->id],
        ])->assertCreated();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === '971501111111'
            && $request['template']['name'] === 'general_notice'
            && $request['template']['components'][0]['parameters'][0]['text'] === 'مرحباً سارة');

        $broadcast = WhatsAppBroadcast::sole();
        $this->assertSame('dispatched', $broadcast->status);
        $this->assertSame(1, $broadcast->recipients_count);
        $this->assertDatabaseHas('notification_logs', [
            'user_id' => $paid->user_id,
            'whatsapp_broadcast_id' => $broadcast->id,
            'channel' => 'whatsapp',
            'status' => 'sent',
        ]);
    }

    public function test_named_template_variables_are_sent_with_their_names(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $student = $this->student('سارة', '971501111111');

        $this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts', [
            'template' => 'taalam_marketing_discount',
            'language' => 'ar_AE',
            'parameter_format' => 'NAMED',
            'parameters' => ['customer_name' => '{name}'],
            'filters' => ['audience' => 'specific', 'user_ids' => [$student->user_id]],
        ])->assertCreated();

        Http::assertSent(fn (Request $request) => $request['template']['language']['code'] === 'ar_AE'
            && $request['template']['components'][0]['parameters'] === [
                ['type' => 'text', 'parameter_name' => 'customer_name', 'text' => 'سارة'],
            ]);
    }

    public function test_preview_combines_filters_and_counts_users_without_a_number(): void
    {
        $teacher = $this->teacher();
        $this->book($this->student('سارة', '971501111111'), $teacher, 'pending_payment');
        $this->book($this->student('خالد', null), $teacher, 'pending_payment');
        $this->book($this->student('ليلى', '971503333333'), $teacher, 'active');

        $response = $this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts/preview', [
            'audience' => 'students',
            'teacher_id' => $teacher->id,
            'subscription' => 'pending_payment',
        ])->assertOk();

        $response->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.reachable', 1)
            ->assertJsonPath('data.unreachable', 1);
    }

    public function test_students_without_a_paid_subscription(): void
    {
        $teacher = $this->teacher();
        $this->book($this->student('سارة', '971501111111'), $teacher, 'confirmed');
        $this->book($this->student('خالد', '971502222222'), $teacher, 'pending_payment');
        $this->student('ليلى', '971503333333');

        $names = collect($this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts/preview', [
            'audience' => 'students',
            'subscription' => 'none',
        ])->assertOk()->json('data.sample'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['خالد', 'ليلى'], $names);
    }

    public function test_running_and_ended_subscriptions_follow_the_sessions_not_the_booking_status(): void
    {
        $teacher = $this->teacher();
        // كلاهما confirmed — الفرق في الجلسات فقط
        $running = $this->student('سارة', '971501111111');
        $this->addSession($this->book($running, $teacher, 'confirmed'), now()->addDay());
        $ended = $this->student('خالد', '971502222222');
        $this->addSession($this->book($ended, $teacher, 'confirmed'), now()->subDays(3));
        // انتهى اشتراكه الأول ثم جدّد — مشترك حالياً، لا "انتهى اشتراكه"
        $renewed = $this->student('ليلى', '971503333333');
        $this->addSession($this->book($renewed, $teacher, 'confirmed'), now()->subDays(10));
        $this->addSession($this->book($renewed, $teacher, 'confirmed'), now()->addDays(2));

        $names = fn (string $subscription) => collect($this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts/preview', [
            'audience' => 'students',
            'teacher_id' => $teacher->id,
            'subscription' => $subscription,
        ])->assertOk()->json('data.sample'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['سارة', 'ليلى'], $names('active'));
        $this->assertSame(['خالد'], $names('ended'));
    }

    public function test_options_list_all_packages_without_a_teacher(): void
    {
        $this->book($this->student('سارة', '971501111111'), $this->teacher(), 'confirmed');

        $this->actingAs($this->admin)->getJson('/api/admin/whatsapp-broadcasts/options')
            ->assertOk()
            ->assertJsonCount(1, 'data.packages')
            ->assertJsonPath('data.packages.0.title', 'باقة');
    }

    public function test_specific_users_and_teachers_audience(): void
    {
        $teacher = $this->teacher();
        $student = $this->student('سارة', '971501111111');
        $this->student('خالد', '971502222222');

        $this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts/preview', [
            'audience' => 'specific',
            'user_ids' => [$student->user_id, $teacher->user_id],
        ])->assertOk()->assertJsonPath('data.total', 2);

        $this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts/preview', [
            'audience' => 'teachers',
            'teacher_statuses' => ['verified'],
        ])->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_refuses_to_send_while_whatsapp_is_disabled(): void
    {
        config(['services.whatsapp.enabled' => false]);
        Http::fake();

        $this->actingAs($this->admin)->postJson('/api/admin/whatsapp-broadcasts', [
            'template' => 'general_notice',
            'language' => 'ar',
            'filters' => ['audience' => 'students'],
        ])->assertUnprocessable()->assertJsonValidationErrors('whatsapp');

        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_broadcasts', 0);
    }

    public function test_non_admins_cannot_send(): void
    {
        $this->actingAs(User::factory()->teacher()->create())->postJson('/api/admin/whatsapp-broadcasts', [
            'template' => 'general_notice',
            'language' => 'ar',
            'filters' => ['audience' => 'students'],
        ])->assertForbidden();
    }

    public function test_lists_approved_templates_with_their_variables(): void
    {
        Http::fake([self::TEMPLATES_URL => Http::response(['data' => [
            [
                'name' => 'general_notice',
                'language' => 'ar',
                'category' => 'UTILITY',
                'components' => [['type' => 'BODY', 'text' => '{{1}}، {{2}}']],
            ],
            [
                'name' => 'taalam_marketing_discount',
                'language' => 'ar_AE',
                'category' => 'MARKETING',
                'parameter_format' => 'NAMED',
                'components' => [['type' => 'BODY', 'text' => 'أهلاً {{customer_name}}، خصم لك يا {{customer_name}}']],
            ],
            [
                'name' => 'promo_image',
                'language' => 'ar',
                'category' => 'MARKETING',
                'components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'عرض']],
            ],
        ]])]);

        $this->actingAs($this->admin)->getJson('/api/admin/whatsapp-broadcasts/templates')
            ->assertOk()
            ->assertJsonPath('data.0.variables_count', 2)
            ->assertJsonPath('data.0.unsupported_reason', null)
            ->assertJsonPath('data.1.variables', ['customer_name'])
            ->assertJsonPath('data.1.unsupported_reason', null)
            ->assertJsonPath('data.2.unsupported_reason', 'ترويسة بصورة/ملف');
    }

    private function teacher(): Teacher
    {
        return Teacher::create([
            'user_id' => User::factory()->teacher()->create(['phone' => '971509999999'])->id,
            'teacher_type' => 'school',
            'status' => 'verified',
        ]);
    }

    private function addSession(Booking $booking, $scheduledAt): void
    {
        $session = $booking->sessions()->create([
            'teacher_id' => $booking->teacher_id,
            'sequence_no' => 1,
            'scheduled_at' => $scheduledAt,
            'duration_min' => 60,
            'status' => $scheduledAt->isPast() ? 'completed' : 'scheduled',
        ]);

        SessionAttendee::create([
            'class_session_id' => $session->id,
            'student_id' => $booking->student_id,
            'booking_id' => $booking->id,
            'attendance' => 'registered',
        ]);
    }

    private function student(string $name, ?string $phone): Student
    {
        $user = User::factory()->student()->create(['name' => $name, 'phone' => $phone, 'whatsapp' => null]);

        return Student::create(['user_id' => $user->id, 'education_type' => 'school']);
    }

    private function book(Student $student, Teacher $teacher, string $status): Booking
    {
        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => Subject::create(['code' => 'wa-'.uniqid(), 'name_ar' => 'مادة'])->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 4,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 160,
            'platform_revenue' => 60,
            'status' => 'active',
            'approved_at' => now(),
        ]);

        return Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'package_id' => $package->id,
            'amount_paid' => 160,
            'teacher_amount' => 100,
            'platform_amount' => 60,
            'margin_percent_snapshot' => 60,
            'sessions_total' => 4,
            'sessions_remaining' => 4,
            'status' => $status,
        ]);
    }
}
