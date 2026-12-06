<?php

namespace App\Notifications;

use App\Notifications\Concerns\TracksNotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * للمعلم: طالب حجز باقة فردية وتأكّد الحجز (دفع أو باقة مجانية) — الحجز فوري بلا موافقته،
 * راجع BookingService::confirmBooking. بلا هذا الإشعار لا يعلم بالجلسات الجديدة إلا من لوحته.
 */
class IndividualBookingConfirmed extends Notification implements ShouldQueue
{
    use Queueable, TracksNotificationLog;

    public function __construct(
        private readonly int $bookingId,
        private readonly string $studentName,
        private readonly string $packageTitle,
        private readonly int $sessionsCount,
        private readonly ?Carbon $firstSessionAt,
    ) {
        // يُستدعى داخل معاملة الحجز (الباقة المجانية) أو webhook الدفع — لا يُرسل لما تراجع
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('New Booking Confirmed')
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->studentName} has booked your package \"{$this->packageTitle}\" ({$this->sessionsCount} sessions).");

        if ($this->firstSessionAt) {
            // مخزّنة UTC دوماً — تُحوَّل لتوقيت المستلم نفسه قبل العرض
            $first = $this->firstSessionAt->clone()->setTimezone($notifiable->timezone ?? config('app.timezone'));
            $mail->line("The first session is at {$first->format('H:i')} on {$first->format('Y-m-d')} ({$first->format('e')} time).");
        }

        return $mail
            ->line('If you need to discuss the sessions, the student can be reached through the chat.')
            ->action('View your sessions', frontend_url('/dashboard/teacher'));
    }

    public function toArray($notifiable): array
    {
        return [
            'bookingId' => $this->bookingId,
            'studentName' => $this->studentName,
            'packageTitle' => $this->packageTitle,
            'sessionsCount' => $this->sessionsCount,
            'firstSessionAt' => $this->firstSessionAt?->toIso8601String(),
        ];
    }
}
