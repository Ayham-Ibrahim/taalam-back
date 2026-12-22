<?php

namespace App\Notifications;

use App\Models\Package;
use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** إبلاغ المعلم برفض الأدمن لباقته مع سبب الرفض (PackageApprovalService::reject) */
class PackageRejected extends Notification implements ShouldQueue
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
            ->subject('Your Package Was Declined')
            ->greeting("Hello {$notifiable->name},")
            ->line("Your package \"{$this->package->title}\" was declined during review.")
            ->line('Reason: '.$this->package->rejection_reason)
            ->action('View Your Packages', frontend_url('/dashboard/teacher/packages'));
    }

    public function toArray($notifiable): array
    {
        return [
            'packageId' => $this->package->id,
            'title' => $this->package->title,
            'reason' => $this->package->rejection_reason,
        ];
    }
}
