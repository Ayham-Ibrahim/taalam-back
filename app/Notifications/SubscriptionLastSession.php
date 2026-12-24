<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للطالب: بقيت جلسة واحدة في اشتراكه — دعوة للتجديد قبل أن تتوقف الجلسات. راجع
 * SubscriptionEndingSoonNotificationService و SubscriptionRenewalService::linkFor.
 */
class SubscriptionLastSession extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly int $bookingId,
        private readonly string $studentName,
        private readonly string $teacherName,
        private readonly string $packageTitle,
        private readonly int $heldSessions,
        private readonly Carbon $lastSessionAt,
        private readonly string $link,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        // مخزّنة UTC دوماً — تُحوَّل لتوقيت المستلم نفسه قبل العرض
        $lastSession = $this->lastSessionAt->clone()->setTimezone($notifiable->timezone ?? config('app.timezone'));

        return (new MailMessage)
            ->subject("One session left with {$this->teacherName}")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->studentName} has attended {$this->heldSessions} ".($this->heldSessions === 1 ? 'session' : 'sessions')." of \"{$this->packageTitle}\" with {$this->teacherName}.")
            ->line("The last session in this package is at {$lastSession->format('H:i')} on {$lastSession->format('Y-m-d')} ({$lastSession->format('e')} time).")
            ->line('Booking the next package now keeps the same rhythm, with no break between sessions.')
            ->action("Continue with {$this->teacherName}", $this->link)
            ->line('Thank you for learning with Taalam.');
    }

    public function toArray($notifiable): array
    {
        return [
            'bookingId' => $this->bookingId,
            'studentName' => $this->studentName,
            'teacherName' => $this->teacherName,
            'packageTitle' => $this->packageTitle,
            'heldSessions' => $this->heldSessions,
            'lastSessionAt' => $this->lastSessionAt->toIso8601String(),
            'link' => $this->link,
        ];
    }
}
