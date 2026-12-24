<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للأدمن: اشتراك انتهى منذ renewal_admin_alert_days ولم يجدد الطالب ولم يُتابَع بعد — للتواصل
 * معه هاتفياً. راجع SubscriptionRenewalService.
 */
class RenewalFollowUpDue extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly int $renewalId,
        private readonly int $studentId,
        private readonly string $studentName,
        private readonly ?string $studentPhone,
        private readonly string $packageTitle,
        private readonly string $teacherName,
        private readonly Carbon $endedAt,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $days = (int) $this->endedAt->diffInDays(now());

        $mail = (new MailMessage)
            ->subject("Not renewed — {$this->studentName}")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->studentName}'s subscription to \"{$this->packageTitle}\" with {$this->teacherName} ended {$days} days ago and hasn't been renewed.");

        if ($this->studentPhone) {
            $mail->line("Phone: {$this->studentPhone}");
        }

        return $mail->action('Open the renewals list', frontend_url('/dashboard/admin/renewals'));
    }

    public function toArray($notifiable): array
    {
        return [
            'renewalId' => $this->renewalId,
            'studentId' => $this->studentId,
            'studentName' => $this->studentName,
            'studentPhone' => $this->studentPhone,
            'packageTitle' => $this->packageTitle,
            'teacherName' => $this->teacherName,
            'endedAt' => $this->endedAt->toIso8601String(),
        ];
    }
}
