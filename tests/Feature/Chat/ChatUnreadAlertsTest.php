<?php

namespace Tests\Feature\Chat;

use App\Models\ChatUnreadAlert;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\ChatUnreadOverdue;
use App\Notifications\ChatUnreadReminder;
use App\Services\ChatUnreadMonitorService;
use App\Services\ConversationService;
use App\Services\MessageService;
use App\Support\ChatAcknowledgement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * رسالة طالب لم يقرأها المعلم: تذكير له بعد chat_unread_reminder_hours (2)، وتنبيه للأدمن بعد
 * chat_unread_admin_alert_hours (6) — مرة واحدة لكل دفعة رسائل، وتصفّرها قراءة المعلم أو رده.
 */
class ChatUnreadAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        // بلا ساعات هدوء — كي لا تتوقف النتيجة على ساعة تشغيل الاختبار؛ اختباراتها أدناه تضبطها
        $this->setSetting('chat_quiet_hours_start', 0);
        $this->setSetting('chat_quiet_hours_end', 0);
    }

    public function test_student_message_starts_tracking_and_provider_reply_resets_it(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        $messages = app(MessageService::class);

        $first = $messages->send($conversation, $studentUser, 'سؤال أول؟');
        $this->travel(10)->minutes();
        $messages->send($conversation->fresh(), $studentUser, 'سؤال ثانٍ؟');

        $this->assertEquals($first->created_at, $conversation->fresh()->unread_since);

        $messages->send($conversation->fresh(), $teacherUser, 'أهلاً');

        $this->assertNull($conversation->fresh()->unread_since);
    }

    public function test_provider_reading_without_reply_prevents_alerts(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        User::factory()->admin()->create();
        $messages = app(MessageService::class);

        $messages->send($conversation, $studentUser, 'متى الجلسة؟');
        $this->travel(1)->hours();
        $messages->markRead($conversation->fresh(), $teacherUser);

        $this->assertNull($conversation->fresh()->unread_since);

        $this->travel(7)->hours();
        $this->assertSame(['reminders' => 0, 'alerts' => 0], app(ChatUnreadMonitorService::class)->sendPending());
    }

    public function test_student_reading_does_not_reset_tracking(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        $messages = app(MessageService::class);

        $messages->send($conversation, $teacherUser, 'مرحباً');
        $messages->send($conversation->fresh(), $studentUser, 'سؤال؟');
        $messages->markRead($conversation->fresh(), $studentUser);

        $this->assertNotNull($conversation->fresh()->unread_since);
    }

    public function test_messages_after_provider_reads_start_a_new_batch(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        $messages = app(MessageService::class);

        $messages->send($conversation, $studentUser, 'سؤال؟');
        $messages->markRead($conversation->fresh(), $teacherUser);
        $this->travel(30)->minutes();
        $second = $messages->send($conversation->fresh(), $studentUser, 'سؤال آخر؟');

        $this->assertEquals($second->created_at, $conversation->fresh()->unread_since);
    }

    public function test_provider_is_reminded_then_admins_alerted_once_each(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        $admin = User::factory()->admin()->create();
        app(MessageService::class)->send($conversation, $studentUser, 'متى الجلسة؟');
        $monitor = app(ChatUnreadMonitorService::class);

        $this->travel(1)->hours();
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());

        $this->travel(2)->hours();
        $this->assertSame(['reminders' => 1, 'alerts' => 0], $monitor->sendPending());
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());
        Notification::assertSentTo($teacherUser, ChatUnreadReminder::class);

        $this->travel(4)->hours();
        $this->assertSame(['reminders' => 0, 'alerts' => 1], $monitor->sendPending());
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());
        Notification::assertSentTo($admin, ChatUnreadOverdue::class, function ($notification) use ($conversation, $teacherUser) {
            $data = $notification->toArray(null);

            return $data['conversationId'] === $conversation->id
                && $data['providerRole'] === 'teacher'
                && $data['providerProfileId'] === $teacherUser->teacher->id;
        });
    }

    public function test_reply_before_deadline_prevents_alerts_and_a_new_batch_is_tracked_again(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        User::factory()->admin()->create();
        $messages = app(MessageService::class);
        $monitor = app(ChatUnreadMonitorService::class);

        $messages->send($conversation, $studentUser, 'سؤال؟');
        $this->travel(3)->hours();
        $monitor->sendPending();
        $messages->send($conversation->fresh(), $teacherUser, 'الجواب');

        $this->travel(5)->hours();
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());

        $messages->send($conversation->fresh(), $studentUser, 'سؤال جديد؟');
        $this->travel(7)->hours();
        $this->assertSame(['reminders' => 1, 'alerts' => 1], $monitor->sendPending());
    }

    public function test_deleted_or_blocked_conversations_are_not_alerted(): void
    {
        [$conversation, $studentUser] = $this->createConversation();
        $admin = User::factory()->admin()->create();
        $messages = app(MessageService::class);
        $monitor = app(ChatUnreadMonitorService::class);

        $message = $messages->send($conversation, $studentUser, 'رسالة ستُحذف؟');
        $messages->delete($message);
        $this->travel(7)->hours();
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());
        $this->assertNull($conversation->fresh()->unread_since);

        $messages->send($conversation->fresh(), $studentUser, 'رسالة قبل الحظر؟');
        app(ConversationService::class)->block($conversation->fresh(), $admin);
        $this->travel(7)->hours();
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());

        Notification::assertNotSentTo($conversation->providerUser, ChatUnreadReminder::class);
        Notification::assertNotSentTo($admin, ChatUnreadOverdue::class);
    }

    public function test_zero_setting_disables_its_stage(): void
    {
        [$conversation, $studentUser] = $this->createConversation();
        User::factory()->admin()->create();
        $this->setSetting('chat_unread_reminder_hours', 0);

        app(MessageService::class)->send($conversation, $studentUser, 'سؤال؟');
        $this->travel(7)->hours();

        $this->assertSame(['reminders' => 0, 'alerts' => 1], app(ChatUnreadMonitorService::class)->sendPending());
    }

    public function test_acknowledgement_messages_do_not_start_tracking(): void
    {
        [$conversation, $studentUser] = $this->createConversation();
        $messages = app(MessageService::class);

        foreach (['شكراً', 'تماااام!!', '👍🙏', 'جزاك اللهُ خيراً يا أستاذ', 'thank you so much teacher', 'ok'] as $body) {
            $messages->send($conversation->fresh(), $studentUser, $body);
        }

        $this->assertNull($conversation->fresh()->unread_since);

        $question = $messages->send($conversation->fresh(), $studentUser, 'شكراً، متى الجلسة؟');
        $this->assertEquals($question->created_at, $conversation->fresh()->unread_since);
    }

    public function test_acknowledgement_classifier(): void
    {
        $classifier = app(ChatAcknowledgement::class);

        foreach (['شكرا', 'شكراً جزيلاً أستاذي', 'الله يعطيك العافية يا أستاذة', 'جزاك الله خير جزاك الله خير', '...', 'Thanks a lot sir', 'أين رابط الجلسة'] as $body) {
            $this->assertTrue($classifier->isAcknowledgement($body), $body);
        }

        foreach (['شكرا؟', 'متى؟', 'شكراً، أرسل لي الواجب لو سمحت', 'أريد تغيير موعد الجلسة القادمة', 'thanks, please send the homework'] as $body) {
            $this->assertFalse($classifier->isAcknowledgement($body), $body);
        }
    }

    public function test_editing_an_acknowledgement_into_a_question_starts_tracking(): void
    {
        [$conversation, $studentUser] = $this->createConversation();
        $messages = app(MessageService::class);

        $message = $messages->send($conversation, $studentUser, 'شكراً');
        $this->assertNull($conversation->fresh()->unread_since);

        $messages->update($message, 'شكراً، متى الجلسة القادمة؟');
        $this->assertEquals($message->created_at, $conversation->fresh()->unread_since);

        $messages->update($message->fresh(), 'شكراً');
        $this->assertNull($conversation->fresh()->unread_since);
    }

    public function test_admin_alert_is_recorded_and_closed_when_the_provider_reads(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        $admin = User::factory()->admin()->create();
        $messages = app(MessageService::class);

        $messages->send($conversation, $studentUser, 'متى الجلسة؟');
        $messages->send($conversation->fresh(), $studentUser, 'هل وصلك سؤالي؟');
        $this->travel(3)->hours();
        app(ChatUnreadMonitorService::class)->sendPending();
        $this->travel(4)->hours();
        app(ChatUnreadMonitorService::class)->sendPending();

        $alert = ChatUnreadAlert::sole();
        $this->assertSame(2, $alert->unread_count);
        $this->assertNotNull($alert->reminder_sent_at);
        $this->assertNull($alert->resolved_at);

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->getJson('/api/admin/chat-unread-alerts?status=open')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider.name', $teacherUser->name)
            ->assertJsonPath('data.0.provider.role', 'teacher')
            ->assertJsonPath('data.0.provider.profile_id', $teacherUser->teacher->id)
            ->assertJsonPath('data.0.student.phone', $studentUser->phone);

        $this->getJson("/api/admin/chat-unread-alerts/{$alert->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.body', 'متى الجلسة؟')
            ->assertJsonPath('data.messages.1.read_at', null);
        $this->assertDatabaseHas('audit_logs', ['action' => 'conversation.viewed_by_admin', 'user_id' => $admin->id]);

        $messages->markRead($conversation->fresh(), $teacherUser);

        $alert->refresh();
        $this->assertNotNull($alert->resolved_at);
        $this->assertSame(ChatUnreadAlert::RESOLUTION_READ, $alert->resolution);

        $this->app['auth']->forgetGuards();
        $this->withToken($teacherUser->createToken('t')->plainTextToken)
            ->getJson('/api/admin/chat-unread-alerts')
            ->assertForbidden();
    }

    public function test_blocking_closes_the_alert_as_blocked(): void
    {
        [$conversation, $studentUser] = $this->createConversation();
        $admin = User::factory()->admin()->create();

        app(MessageService::class)->send($conversation, $studentUser, 'متى الجلسة؟');
        $this->travel(7)->hours();
        app(ChatUnreadMonitorService::class)->sendPending();
        app(ConversationService::class)->block($conversation->fresh(), $admin);

        $this->assertSame(ChatUnreadAlert::RESOLUTION_BLOCKED, ChatUnreadAlert::sole()->resolution);
    }

    public function test_one_broken_conversation_does_not_stop_the_others(): void
    {
        [$broken, $brokenStudent, $brokenTeacher] = $this->createConversation();
        [$healthy, $healthyStudent, $healthyTeacher] = $this->createConversation();
        $brokenTeacher->update(['timezone' => 'Not/AZone']);
        $this->setSetting('chat_quiet_hours_start', 22);
        $this->setSetting('chat_quiet_hours_end', 8);
        $messages = app(MessageService::class);

        $this->travelTo(Carbon::parse('2026-12-16 09:00', 'UTC'));
        $messages->send($broken, $brokenStudent, 'متى الجلسة؟');
        $messages->send($healthy, $healthyStudent, 'متى الجلسة؟');
        $this->travel(3)->hours();

        $this->assertSame(['reminders' => 1, 'alerts' => 0], app(ChatUnreadMonitorService::class)->sendPending());
        Notification::assertSentTo($healthyTeacher, ChatUnreadReminder::class);
    }

    public function test_student_messages_before_tracking_started_are_ignored(): void
    {
        [$conversation, $studentUser] = $this->createConversation();
        User::factory()->admin()->create();

        // رسالة غير مقروءة من قبل إطلاق المتابعة (مُدرجة مباشرة كما في البيانات القديمة)
        $old = $conversation->messages()->create(['sender_id' => $studentUser->id, 'type' => 'text', 'body' => 'سؤال قديم؟']);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();

        $new = app(MessageService::class)->send($conversation->fresh(), $studentUser, 'سؤال جديد؟');
        $this->travel(3)->hours();

        $this->assertSame(['reminders' => 1, 'alerts' => 0], app(ChatUnreadMonitorService::class)->sendPending());
        $this->assertEquals($new->created_at, $conversation->fresh()->unread_since);
    }

    public function test_quiet_hours_in_provider_timezone_pause_the_countdown(): void
    {
        [$conversation, $studentUser, $teacherUser] = $this->createConversation();
        $teacherUser->update(['timezone' => 'Asia/Riyadh']);
        User::factory()->admin()->create();
        $this->setSetting('chat_quiet_hours_start', 22);
        $this->setSetting('chat_quiet_hours_end', 8);
        $monitor = app(ChatUnreadMonitorService::class);

        // 11 ليلاً بتوقيت الرياض (UTC+3): العدّ يبدأ من 8 صباحاً
        $this->travelTo(Carbon::parse('2026-12-15 23:00', 'Asia/Riyadh'));
        app(MessageService::class)->send($conversation, $studentUser, 'سؤال ليلي؟');

        $this->travelTo(Carbon::parse('2026-12-16 09:55', 'Asia/Riyadh'));
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());

        $this->travelTo(Carbon::parse('2026-12-16 10:00', 'Asia/Riyadh'));
        $this->assertSame(['reminders' => 1, 'alerts' => 0], $monitor->sendPending());

        $this->travelTo(Carbon::parse('2026-12-16 13:55', 'Asia/Riyadh'));
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $monitor->sendPending());

        $this->travelTo(Carbon::parse('2026-12-16 14:00', 'Asia/Riyadh'));
        $this->assertSame(['reminders' => 0, 'alerts' => 1], $monitor->sendPending());
    }

    public function test_countdown_spanning_the_night_skips_quiet_hours(): void
    {
        $monitor = app(ChatUnreadMonitorService::class);
        $this->setSetting('chat_quiet_hours_start', 22);
        $this->setSetting('chat_quiet_hours_end', 8);

        // 9 مساءً + 6 ساعات: ساعة قبل الهدوء ثم 5 بعد 8 صباحاً = 1 ظهراً
        $this->assertEquals(
            Carbon::parse('2026-12-16 13:00', 'Asia/Riyadh'),
            $monitor->dueAt(Carbon::parse('2026-12-15 21:00', 'Asia/Riyadh'), 6, 'Asia/Riyadh'),
        );

        // نفس اللحظة لمعلم بتوقيت UTC (6 مساءً عنده): 4 ساعات قبل هدوئه ثم ساعتان بعد 8 صباحاً
        $this->assertEquals(
            Carbon::parse('2026-12-16 10:00', 'UTC'),
            $monitor->dueAt(Carbon::parse('2026-12-15 18:00', 'UTC'), 6, 'UTC'),
        );

        // هدوء نهاري لا يعبر منتصف الليل (13 → 15)
        $this->setSetting('chat_quiet_hours_start', 13);
        $this->setSetting('chat_quiet_hours_end', 15);
        $this->assertEquals(
            Carbon::parse('2026-12-15 17:00', 'UTC'),
            $monitor->dueAt(Carbon::parse('2026-12-15 12:00', 'UTC'), 3, 'UTC'),
        );
    }

    private function setSetting(string $key, int $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $value, 'type' => 'integer', 'group' => 'chat', 'label_ar' => $key]);
        cache()->flush();
    }

    private function createConversation(): array
    {
        $studentUser = User::factory()->student()->create();
        Student::create(['user_id' => $studentUser->id, 'education_type' => 'school']);
        $teacherUser = User::factory()->teacher()->create();
        Teacher::create(['user_id' => $teacherUser->id, 'teacher_type' => 'school', 'status' => 'verified']);

        $conversation = app(ConversationService::class)->openFor($studentUser, $teacherUser);

        return [$conversation, $studentUser, $teacherUser];
    }
}
