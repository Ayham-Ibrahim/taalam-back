<?php

namespace App\Channels;

use App\Models\NotificationLog;
use App\Services\WhatsAppClient;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * قناة 'whatsapp' (مسجّلة في AppServiceProvider) — تُضاف لإشعار بعينه عبر SendsWhatsApp لا
 * لكل الإشعارات. الاسم القصير لا اسم الكلاس: NotificationService يبني سطر notification_logs
 * من اسم القناة، وUpdateNotificationLogStatus يطابقه به عند النجاح.
 */
class WhatsAppChannel
{
    public function __construct(private readonly WhatsAppClient $client) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $to = $notifiable->routeNotificationFor('whatsapp', $notification);

        // SendsWhatsApp لا يضيف القناة أصلاً في هذه الحالات — هذا احتياط فقط لو تغيّر
        // الرقم أو الإعداد بين دفع الإشعار للطابور ومعالجته
        if (! $to || ! $this->client->enabled()) {
            return;
        }

        try {
            $this->client->send($to, $notification->toWhatsApp($notifiable));
        } catch (Throwable $e) {
            $this->markLogFailed($notification, $e);

            throw $e;
        }
    }

    /**
     * sendNow (تذكير الجلسة مثلاً) لا يمر بـ failed() الخاصة بالطابور، فبلا هذا يبقى السطر
     * عالقاً على queued. إن نجحت إعادة محاولة لاحقة يعيده UpdateNotificationLogStatus إلى sent.
     */
    private function markLogFailed(Notification $notification, Throwable $e): void
    {
        $logId = $notification->notificationLogIds['whatsapp'] ?? null;

        if ($logId) {
            NotificationLog::whereKey($logId)->update(['status' => 'failed', 'error' => $e->getMessage()]);
        }
    }
}
