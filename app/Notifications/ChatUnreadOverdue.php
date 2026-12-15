<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للأدمن: معلم/داعم لم يقرأ رسالة طالب منذ chat_unread_admin_alert_hours. لا يحمل نص
 * المحادثة — اطلاع الأدمن عليها من شكوى فقط (AdminConversationController)، والرابط لملف
 * مقدّم الخدمة للتواصل معه. راجع ChatUnreadMonitorService.
 */
class ChatUnreadOverdue extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    /**
     * @param  string  $providerRole  teacher | academic_supporter — لرابط ملفه في لوحة الأدمن
     */
    public function __construct(
        private readonly int $conversationId,
        private readonly string $providerName,
        private readonly ?string $providerPhone,
        private readonly string $providerRole,
        private readonly ?int $providerProfileId,
        private readonly string $studentName,
        private readonly ?int $studentId,
        private readonly Carbon $unreadSince,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $since = $this->unreadSince->clone()->setTimezone($notifiable->timezone ?? config('app.timezone'));

        $mail = (new MailMessage)
            ->subject("Unread student message — {$this->providerName}")
            ->greeting("Hello {$notifiable->name},")
            // بلا "منذ X ساعة": المدة الفعلية تشمل ساعات الهدوء الليلية التي لا تُحتسب من المهلة،
            // فتبدو أطول من تأخر المعلم الذي يحاسَب عليه
            ->line("{$this->providerName} has not read {$this->studentName}'s message yet.")
            ->line("The message has been unread since {$since->format('H:i')} on {$since->format('Y-m-d')} ({$since->format('e')} time).")
            ->line("Night quiet hours in the teacher's timezone are not counted toward the alert deadline.");

        if ($this->providerPhone) {
            $mail->line("Provider phone: {$this->providerPhone}");
        }

        $profilePath = $this->providerProfilePath();

        return $profilePath
            ? $mail->action('Open the provider profile', frontend_url($profilePath))
            : $mail;
    }

    public function toArray($notifiable): array
    {
        return [
            'conversationId' => $this->conversationId,
            'providerName' => $this->providerName,
            'providerPhone' => $this->providerPhone,
            'providerRole' => $this->providerRole,
            'providerProfileId' => $this->providerProfileId,
            'studentName' => $this->studentName,
            'studentId' => $this->studentId,
            'unreadSince' => $this->unreadSince->toIso8601String(),
        ];
    }

    private function providerProfilePath(): ?string
    {
        if (! $this->providerProfileId) {
            return null;
        }

        return $this->providerRole === 'teacher'
            ? "/dashboard/admin/teachers/{$this->providerProfileId}"
            : "/dashboard/admin/academic-supporters/{$this->providerProfileId}";
    }
}
