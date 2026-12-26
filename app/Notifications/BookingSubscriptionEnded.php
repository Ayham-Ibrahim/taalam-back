<?php

namespace App\Notifications;

use App\Models\Booking;
// use App\Notifications\Concerns\SendsWhatsApp; // معطّل مؤقتاً — راجع ملاحظة واتساب أسفله
use App\Notifications\Concerns\TracksNotificationLog;
// use App\Notifications\Messages\WhatsAppMessage; // معطّل مؤقتاً — راجع ملاحظة واتساب أسفله
// use App\Services\SettingsService; // معطّل مؤقتاً — راجع ملاحظة واتساب أسفله
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * بريد وإشعار انتهاء اشتراك الطالب بباقة (استُهلكت كل جلساتها) — يدعوه للتجديد برابط
 * SubscriptionRenewalService::linkFor (صفحة التمديد، أو الباقة نفسها بصفحة المعلم). يُرسَل لحساب
 * الطالب (لا بريد منفصل لولي الأمر في المنصة)، ولحساب الأخ الأساسي إن كان الطالب حساب أخ بلا بريد.
 *
 * ملاحظة واتساب: دعم قناة واتساب (subscription_ended_ar) جاهز بالكود أسفله لكنه معلَّق عمداً
 * بطلب من الليد (Ayham) لحد ما ميتا توافق على القالب — لا تفعّله قبل تأكيد الموافقة.
 */
class BookingSubscriptionEnded extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog; // , SendsWhatsApp — أعد إضافتها عند تفعيل واتساب

    public function __construct(
        private readonly Booking $booking,
        private readonly string $link,
        private readonly int $heldSessions,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];

        // الكود أسفله جاهز لتفعيل واتساب لاحقاً — معلَّق لحد ما ميتا توافق على قالب subscription_ended_ar:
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
    //     [$studentName, $packageTitle, $teacherName] = $this->names();
    //
    //     return (new WhatsAppMessage((string) config('services.whatsapp.subscription_ended_template')))
    //         ->body($packageTitle, $teacherName, (string) $this->heldSessions)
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
        [$studentName, $packageTitle, $teacherName] = $this->names();

        return (new MailMessage)
            ->subject('Your package subscription has ended — renew to keep learning')
            ->greeting("Hello {$notifiable->name},")
            ->line("{$studentName}'s subscription to the package \"{$packageTitle}\" with {$teacherName} has ended — {$studentName} attended {$this->heldSessions} ".($this->heldSessions === 1 ? 'session' : 'sessions').'.')
            ->line('To keep the progress going, you can continue with the same teacher who already knows their level.')
            ->action('Renew with '.($teacherName ?? 'the teacher'), $this->link)
            ->line('Thank you for learning with Taalam.');
    }

    public function toArray($notifiable): array
    {
        [$studentName, $packageTitle, $teacherName] = $this->names();

        return [
            'bookingId' => $this->booking->id,
            'studentName' => $studentName,
            'teacherName' => $teacherName,
            'packageTitle' => $packageTitle,
            'link' => $this->link,
        ];
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} */
    private function names(): array
    {
        $this->booking->loadMissing(['package:id,title', 'teacher.user:id,name', 'student.user:id,name']);

        return [$this->booking->student?->user?->name, $this->booking->package?->title, $this->booking->teacher?->user?->name];
    }
}
