<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للطالب: معلمه مدّد اشتراكه بجلسات إضافية (BookingService::createExtensionByTeacher) — المواعيد
 * محجوزة له حتى $holdExpiresAt فقط، فبلا هذا الإشعار يضيع التمديد قبل أن يعلم به.
 */
class BookingExtensionPaymentRequested extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly int $bookingId,
        private readonly string $teacherName,
        private readonly string $packageTitle,
        private readonly int $sessionsCount,
        private readonly float $amount,
        private readonly string $currency,
        private readonly ?Carbon $holdExpiresAt,
    ) {
        $this->afterCommit();
    }

    /** حساب الأخ بلا بريد — يكفيه إشعار المنصة */
    public function via($notifiable): array
    {
        return $notifiable->email ? ['mail', 'database'] : ['database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your Teacher Extended Your Subscription — Payment Needed')
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->teacherName} added {$this->sessionsCount} session(s) to your subscription \"{$this->packageTitle}\", at the same per-session price you paid.")
            ->line('Amount due: '.number_format($this->amount, 2)." {$this->currency}.");

        if ($this->holdExpiresAt) {
            // مخزّنة UTC دوماً — تُحوَّل لتوقيت المستلم نفسه قبل العرض
            $deadline = $this->holdExpiresAt->clone()->setTimezone($notifiable->timezone ?? config('app.timezone'));
            $mail->line("The sessions are reserved for you until {$deadline->format('H:i')} on {$deadline->format('Y-m-d')} ({$deadline->format('e')} time).");
        }

        return $mail->action('Complete payment', frontend_url("/dashboard/student/packages/booking-{$this->bookingId}"));
    }

    public function toArray($notifiable): array
    {
        return [
            'bookingId' => $this->bookingId,
            'teacherName' => $this->teacherName,
            'packageTitle' => $this->packageTitle,
            'sessionsCount' => $this->sessionsCount,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'holdExpiresAt' => $this->holdExpiresAt?->toIso8601String(),
        ];
    }
}
