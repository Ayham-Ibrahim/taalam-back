<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * بريد وإشعار انتهاء اشتراك الطالب بباقة (استُهلكت كل جلساتها) — يدعوه للتجديد برابط
 * SubscriptionRenewalService::linkFor (صفحة التمديد، أو الباقة نفسها بصفحة المعلم). يُرسَل لحساب
 * الطالب (لا بريد منفصل لولي الأمر في المنصة)، ولحساب الأخ الأساسي إن كان الطالب حساب أخ بلا بريد.
 */
class BookingSubscriptionEnded extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly Booking $booking,
        private readonly string $link,
        private readonly int $heldSessions,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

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
