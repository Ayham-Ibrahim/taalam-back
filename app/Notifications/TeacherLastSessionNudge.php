<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للمعلم: جلسته القادمة مع الطالب هي الأخيرة في باقته — كلمته في آخر الجلسة عن تقدّم الطالب
 * أقوى من أي تذكير آلي. راجع SubscriptionEndingSoonNotificationService.
 */
class TeacherLastSessionNudge extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly int $bookingId,
        private readonly int $studentId,
        private readonly string $studentName,
        private readonly string $packageTitle,
        private readonly Carbon $lastSessionAt,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $lastSession = $this->lastSessionAt->clone()->setTimezone($notifiable->timezone ?? config('app.timezone'));

        return (new MailMessage)
            ->subject("Last session with {$this->studentName} in \"{$this->packageTitle}\"")
            ->greeting("Hello {$notifiable->name},")
            ->line("Your session with {$this->studentName} at {$lastSession->format('H:i')} on {$lastSession->format('Y-m-d')} ({$lastSession->format('e')} time) is the last one in their package.")
            ->line('A short word at the end of the session about their progress and what to work on next makes a real difference in whether they continue with you.')
            ->action('View your sessions', frontend_url('/dashboard/teacher/sessions'));
    }

    public function toArray($notifiable): array
    {
        return [
            'bookingId' => $this->bookingId,
            'studentId' => $this->studentId,
            'studentName' => $this->studentName,
            'packageTitle' => $this->packageTitle,
            'lastSessionAt' => $this->lastSessionAt->toIso8601String(),
        ];
    }
}
