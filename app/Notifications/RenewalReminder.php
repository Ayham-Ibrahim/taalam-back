<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * للطالب: التذكير الوحيد بعد انتهاء اشتراكه (renewal_reminder_days) إن لم يحجز أي باقة.
 * راجع SubscriptionRenewalService.
 */
class RenewalReminder extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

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
    }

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
