<?php

namespace Tests\Feature\Notifications;

use App\Models\NotificationLog;
use App\Models\User;
use App\Notifications\Concerns\SendsWhatsApp;
use App\Notifications\Concerns\TracksNotificationLog;
use App\Notifications\Messages\WhatsAppMessage;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Throwable;

/**
 * قناة واتساب منفصلة تُضاف لإشعار بعينه فقط — ولا يجوز أن يُفسد فشلها أو غيابها البريد
 * أو سجل الإشعارات (لا sent كاذبة لرسالة لم تُرسل، ولا سطر عالق على queued).
 */
class WhatsAppChannelTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGES_URL = 'https://graph.facebook.com/v21.0/123456789/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.enabled' => true,
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => '123456789',
            'services.whatsapp.graph_version' => 'v21.0',
            'services.whatsapp.default_language' => 'ar',
        ]);
    }

    public function test_sends_the_template_to_meta_and_marks_the_log_sent(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $user = User::factory()->create(['whatsapp' => '+971 50 123 4567']);

        app(NotificationService::class)->sendNow($user, new WhatsAppTestNotification, 'test.event');

        Http::assertSent(function (Request $request) {
            return $request->url() === self::MESSAGES_URL
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->data() === [
                    'messaging_product' => 'whatsapp',
                    'to' => '971501234567',
                    'type' => 'template',
                    'template' => [
                        'name' => 'session_reminder',
                        'language' => ['code' => 'ar'],
                        'components' => [
                            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'رياضيات'], ['type' => 'text', 'text' => '5']]],
                            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'sessions/12']]],
                        ],
                    ],
                ];
        });

        $this->assertDatabaseHas('notification_logs', ['user_id' => $user->id, 'channel' => 'whatsapp', 'status' => 'sent']);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $user->id, 'channel' => 'email', 'status' => 'sent']);
    }

    public function test_the_channel_is_not_added_while_disabled(): void
    {
        config(['services.whatsapp.enabled' => false]);
        Http::fake();
        $user = User::factory()->create(['whatsapp' => '971501234567']);

        app(NotificationService::class)->sendNow($user, new WhatsAppTestNotification, 'test.event');

        Http::assertNothingSent();
        $this->assertDatabaseMissing('notification_logs', ['channel' => 'whatsapp']);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $user->id, 'channel' => 'email', 'status' => 'sent']);
    }

    public function test_the_channel_is_not_added_for_a_user_without_a_number(): void
    {
        Http::fake();
        $user = User::factory()->create(['whatsapp' => null, 'phone' => null]);

        app(NotificationService::class)->sendNow($user, new WhatsAppTestNotification, 'test.event');

        Http::assertNothingSent();
        $this->assertDatabaseMissing('notification_logs', ['channel' => 'whatsapp']);
    }

    public function test_a_meta_rejection_marks_only_the_whatsapp_log_failed_with_the_real_error(): void
    {
        Http::fake([self::MESSAGES_URL => Http::response([
            'error' => ['message' => '(#132001) Template name does not exist in the translation', 'code' => 132001],
        ], 404)]);
        $user = User::factory()->create(['whatsapp' => '971501234567']);

        try {
            app(NotificationService::class)->sendNow($user, new WhatsAppTestNotification, 'test.event');
            $this->fail('Expected the Meta rejection to be rethrown.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('132001', $e->getMessage());
        }

        $log = NotificationLog::where('channel', 'whatsapp')->sole();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('Template name does not exist', $log->error);
        // واتساب آخر القنوات: البريد خرج قبله ولم يتأثر بفشله
        $this->assertDatabaseHas('notification_logs', ['user_id' => $user->id, 'channel' => 'email', 'status' => 'sent']);
    }

    public function test_routing_prefers_whatsapp_then_phone_in_international_format(): void
    {
        $this->assertSame('971501234567', User::factory()->make(['whatsapp' => '0501234567', 'phone' => '0559999999'])->routeNotificationForWhatsApp());
        $this->assertSame('966559999999', User::factory()->make(['whatsapp' => null, 'phone' => '00966 55 999 9999'])->routeNotificationForWhatsApp());
        $this->assertSame('966559999999', User::factory()->make(['whatsapp' => '123', 'phone' => '+966559999999'])->routeNotificationForWhatsApp());
        $this->assertNull(User::factory()->make(['whatsapp' => '12345', 'phone' => null])->routeNotificationForWhatsApp());
    }

    public function test_a_sibling_account_without_a_number_falls_back_to_its_primary_account(): void
    {
        $primary = User::factory()->create(['whatsapp' => '+201001234567']);
        $sibling = User::factory()->create(['email' => null, 'whatsapp' => null, 'phone' => null, 'primary_user_id' => $primary->id]);

        $this->assertSame('201001234567', $sibling->routeNotificationForWhatsApp());
    }
}

class WhatsAppTestNotification extends Notification
{
    use SendsWhatsApp, TracksNotificationLog;

    public function via(object $notifiable): array
    {
        return $this->withWhatsApp(['mail'], $notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Test')->line('Test');
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return (new WhatsAppMessage('session_reminder'))->body('رياضيات', 5)->urlButton(0, 'sessions/12');
    }
}
