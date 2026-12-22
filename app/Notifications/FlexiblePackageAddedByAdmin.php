<?php

namespace App\Notifications;

use App\Models\Package;
use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** إبلاغ المعلم بأن الأدمن أضاف باسمه باقة حرة معتمدة — يعدّلها لاحقاً كأي باقة معتمدة */
class FlexiblePackageAddedByAdmin extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(private readonly Package $package) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('A Flexible Package Was Added to Your Profile')
            ->greeting("Hello {$notifiable->name},")
            ->line("The administration added a flexible package to your profile: \"{$this->package->title}\".")
            ->line("Students choose between {$this->package->sessions_count} and {$this->package->max_sessions} sessions, at {$this->package->teacher_price} per session for you.")
            ->line('The package is active and bookable now. You can edit it from your packages like any approved package.')
            ->action('View Your Packages', frontend_url('/dashboard/teacher/packages'));
    }

    public function toArray($notifiable): array
    {
        return [
            'packageId' => $this->package->id,
            'title' => $this->package->title,
        ];
    }
}
