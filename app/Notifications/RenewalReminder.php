<?php

namespace App\Notifications;

// use App\Notifications\Concerns\SendsWhatsApp; // معطّل مؤقتاً — راجع ملاحظة واتساب أسفله
use App\Notifications\Concerns\TracksNotificationLog;
// use App\Notifications\Messages\WhatsAppMessage; // معطّل مؤقتاً — راجع ملاحظة واتساب أسفله
// use App\Services\SettingsService; // معطّل مؤقتاً — راجع ملاحظة واتساب أسفله
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * للطالب: التذكير الوحيد بعد انتهاء اشتراكه (renewal_reminder_days) إن لم يحجز أي باقة.
 * راجع SubscriptionRenewalService.
 *
 * ملاحظة واتساب: دعم قناة واتساب (renewal_reminder_ar) جاهز بالكود أسفله لكنه معلَّق عمداً
 * بطلب من الليد (Ayham) لحد ما ميتا توافق على القالب — لا تفعّله قبل تأكيد الموافقة.
 */
class RenewalReminder extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog; // , SendsWhatsApp — أعد إضافتها عند تفعيل واتساب

    public function __construct(
        private readonly int $bookingId,
        private readonly string $studentName,
        private readonly string $teacherName,
        private readonly string $packageTitle,
        private readonly int $heldSessions,
        private readonly string $link,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];

        // الكود أسفله جاهز لتفعيل واتساب لاحقاً — معلَّق لحد ما ميتا توافق على قالب renewal_reminder_ar:
        //
        // $channels = ['mail', 'database'];
        //
        // if (! app(SettingsService::class)->get('renewal_whatsapp_enabled', false)) {
        //     return $channels;
        // }
        //
        // return $this->withWhatsApp($channels, $notifiable);
    }

    // public function toWhatsApp(object $notifiable): WhatsAppMessage
    // {
    //     return (new WhatsAppMessage((string) config('services.whatsapp.renewal_reminder_template')))
    //         ->body($this->packageTitle, $this->teacherName)
    //         ->urlButton(0, $this->linkSuffix());
    // }
    //
    // /** يحوّل $this->link (رابط مطلق) إلى الجزء بعد اسم النطاق فقط — زر القالب مسجَّل لدى ميتا كـ https://t3allem.com/{{1}} */
    // private function linkSuffix(): string
    // {
    //     $parts = parse_url($this->link);
    //     $suffix = ($parts['path'] ?? '/')
    //         .(isset($parts['query']) ? '?'.$parts['query'] : '')
    //         .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    //
    //     return ltrim($suffix, '/');
    // }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Don't let {$this->studentName}'s progress slow down")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->studentName} attended {$this->heldSessions} ".($this->heldSessions === 1 ? 'session' : 'sessions')." of \"{$this->packageTitle}\" with {$this->teacherName}, and hasn't had a session for a few days now.")
            ->line("Long breaks make it harder to pick up where you left off. A new package keeps {$this->studentName} on track with the same teacher who already knows their level.")
            ->action("Continue with {$this->teacherName}", $this->link)
            ->line('Have a question or want help choosing a package? Contact us — our team is happy to help.');
    }

    public function toArray($notifiable): array
    {
        return [
            'bookingId' => $this->bookingId,
            'studentName' => $this->studentName,
            'teacherName' => $this->teacherName,
            'packageTitle' => $this->packageTitle,
            'link' => $this->link,
        ];
    }
}
