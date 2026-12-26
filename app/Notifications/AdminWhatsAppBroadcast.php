<?php

namespace App\Notifications;

use App\Notifications\Concerns\SendsWhatsApp;
use App\Notifications\Concerns\TracksNotificationLog;
use App\Notifications\Messages\WhatsAppMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * رسالة واتساب يرسلها الأدمن من صفحة "رسائل واتساب" (WhatsAppBroadcastService) — واتساب وحده بلا
 * بريد ولا إشعار داخلي. {name} في قيم المتغيرات يُستبدل باسم المستلم.
 */
class AdminWhatsAppBroadcast extends Notification implements ShouldQueue
{
    use Queueable, SendsWhatsApp, TracksNotificationLog;

    public const NAME_PLACEHOLDER = '{name}';

    /**
     * @param  array<int|string, string>  $parameters  قائمة لمتغيرات {{1}}... أو اسم => قيمة لمتغيرات بأسماء
     */
    public function __construct(
        private readonly string $template,
        private readonly string $language,
        private readonly array $parameters,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->withWhatsApp([], $notifiable);
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        $values = array_map(
            fn (string $value) => str_replace(self::NAME_PLACEHOLDER, (string) $notifiable->name, $value),
            $this->parameters,
        );
        $message = new WhatsAppMessage($this->template, $this->language);

        return array_is_list($values) ? $message->body(...$values) : $message->namedBody($values);
    }
}
