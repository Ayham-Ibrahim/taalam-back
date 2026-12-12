<?php

namespace App\Notifications\Concerns;

use App\Notifications\Messages\WhatsAppMessage;
use App\Services\WhatsAppClient;

/**
 * لإضافة واتساب لإشعار بعينه فوق قنواته الحالية:
 *
 *     public function via(object $notifiable): array
 *     {
 *         return $this->withWhatsApp(['mail', 'database'], $notifiable);
 *     }
 *
 * القرار هنا في via() لا داخل القناة: قناة تتجاهل الإرسال بصمت يطلق Laravel بعدها
 * NotificationSent رغم ذلك، فيُسجَّل السطر sent كذباً. واتساب دائماً آخر القنوات — في
 * sendNow تُرسَل بالترتيب، فلا يمنع فشلُه البريدَ أو الإشعار الداخلي.
 */
trait SendsWhatsApp
{
    abstract public function toWhatsApp(object $notifiable): WhatsAppMessage;

    /**
     * @param  list<string>  $channels
     * @return list<string>
     */
    protected function withWhatsApp(array $channels, object $notifiable): array
    {
        if (app(WhatsAppClient::class)->enabled() && filled($notifiable->routeNotificationFor('whatsapp', $this))) {
            $channels[] = 'whatsapp';
        }

        return $channels;
    }
}
