<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للمعلم/الداعم: رسالة من طالب لم يقرأها منذ chat_unread_reminder_hours — قبل تصعيدها للإدارة.
 * راجع ChatUnreadMonitorService.
 */
class ChatUnreadReminder extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly int $conversationId,
        private readonly string $studentName,
        private readonly Carbon $unreadSince,
    ) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Unread message from {$this->studentName}")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->studentName} sent you a message {$this->unreadSince->diffForHumans()} that you haven't read yet.")
            ->line('Responding promptly keeps your students engaged.')
            ->action('Open the conversation', frontend_url("/dashboard/messages/{$this->conversationId}"));
    }

    public function toArray($notifiable): array
    {
        return [
            'conversationId' => $this->conversationId,
            'studentName' => $this->studentName,
            'unreadSince' => $this->unreadSince->toIso8601String(),
        ];
    }
}
