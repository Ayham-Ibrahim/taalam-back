<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\User;
use App\Notifications\SubscriptionEndingSoon;
use App\Notifications\SubscriptionLastSession;
use App\Notifications\TeacherLastSessionNudge;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * إشعار الأدمن بقرب انتهاء اشتراك طالب: حجز مدفوع عُقدت جلسة واحدة منه على الأقل وبقيت له
 * جلسة واحدة لم تنتهِ — نفس تعريف الجلسات في SubscriptionEndedNotificationService (عبر أسطر
 * الحضور، والملغاة لا تُحسب)، فيصل قبل بريد انتهاء الاشتراك للطالب بجلسة. مرة واحدة لكل حجز
 * (bookings.ending_soon_notified_at)؛ باقة بجلسة واحدة لا تمرّ بهذه المرحلة فلا إشعار لها.
 * مع renewal_reminders_enabled يصل في نفس اللحظة الطالب (دعوة للتجديد قبل أن تتوقف الجلسات)
 * والمعلم في الباقات الفردية (تنبيه بأنها آخر جلسة) — عدا باقات التجربة. راجع SubscriptionRenewalService.
 */
class SubscriptionEndingSoonNotificationService
{
    private const PAID_STATUSES = ['confirmed', 'active', 'completed'];

    private const VOID_SESSION_STATUSES = ['cancelled'];

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SubscriptionRenewalService $renewals,
    ) {}

    public function sendPending(): int
    {
        $now = now();
        $endExpression = 'DATE_ADD(class_sessions.scheduled_at, INTERVAL class_sessions.duration_min MINUTE)';
        $notVoid = fn ($s) => $s->whereNotIn('class_sessions.status', self::VOID_SESSION_STATUSES);
        $sent = 0;

        $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();
        $remindParties = $this->renewals->enabled();

        if ($admins->isEmpty() && ! $remindParties) {
            return 0;
        }

        Booking::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->whereNull('ending_soon_notified_at')
            // حجز تلاه تمديد مدفوع ليس نهاية الاشتراك — الإشعار يخص آخر حلقة في السلسلة
            ->lastPaidInChain(self::PAID_STATUSES)
            ->whereNull('subscription_ended_notified_at')
            // الجلسات على سلسلة الاشتراك كلها (الأصلي + تمديداته): تمديد بجلسة واحدة يُحسب مع جلسات أصله
            // عُقدت (انتهت) جلسة واحدة على الأقل
            ->whereExists($notVoid(Booking::chainSessionsQuery(self::PAID_STATUSES))->whereRaw("{$endExpression} <= ?", [$now]))
            // وبقيت جلسة واحدة بالضبط لم تنتهِ (قادمة أو جارية، بما فيها التعويضية والمؤجَّلة)
            ->where($notVoid(Booking::chainSessionsQuery(self::PAID_STATUSES))->selectRaw('COUNT(*)')->whereRaw("{$endExpression} > ?", [$now]), 1)
            ->with(['student.user.primaryAccount', 'package', 'teacher.user'])
            ->chunkById(100, function ($bookings) use ($admins, $remindParties, $notVoid, $endExpression, $now, &$sent) {
                foreach ($bookings as $booking) {
                    // يُعلَّم أولاً — فشل إرسال لا يعيده كل دورة
                    $claimed = Booking::whereKey($booking->id)
                        ->whereNull('ending_soon_notified_at')
                        ->update(['ending_soon_notified_at' => now()]);

                    if (! $claimed) {
                        continue;
                    }

                    $lastSession = ClassSession::query()
                        ->whereHas('attendees', fn ($a) => $a->whereIn('booking_id', $booking->paidChainIds(self::PAID_STATUSES)))
                        ->where($notVoid)
                        ->whereRaw("{$endExpression} > ?", [$now])
                        ->orderBy('scheduled_at')
                        ->first();

                    if (! $lastSession) {
                        continue;
                    }

                    $delivered = $this->notifyAdmins($admins, $booking, $lastSession);

                    // باقة التجربة خارج متابعة التجديد — الأدمن وحده كما كان
                    if ($remindParties && ! $booking->package?->is_trial) {
                        $studentNotified = $this->notifyStudent($booking, $lastSession);
                        // الفردية فقط: طلاب الجماعية ينتهون معاً في نفس الجلسة — رسالة للمعلم عن كل طالب منهم سيل
                        $teacherNotified = $booking->package?->isIndividual() && $this->notifyTeacher($booking, $lastSession);
                        $delivered = $delivered || $studentNotified || $teacherNotified;
                    }

                    if ($delivered) {
                        $sent++;
                    }
                }
            });

        return $sent;
    }

    private function notifyStudent(Booking $booking, ClassSession $lastSession): bool
    {
        $recipient = $this->renewals->recipientFor($booking);

        if (! $recipient) {
            return false;
        }

        try {
            $this->notifications->send($recipient, new SubscriptionLastSession(
                $booking->id,
                $booking->student?->user?->name ?? '',
                $booking->teacher?->user?->name ?? '',
                $booking->package?->title ?? '',
                $this->renewals->heldSessionsCount($booking),
                $lastSession->scheduled_at,
                $this->renewals->linkFor($booking, $recipient, beforeEnd: true),
            ), 'booking.subscription_last_session');

            return true;
        } catch (Throwable $e) {
            Log::error('فشل إرسال تذكير آخر جلسة للطالب', ['booking_id' => $booking->id, 'exception' => $e->getMessage()]);

            return false;
        }
    }

    private function notifyTeacher(Booking $booking, ClassSession $lastSession): bool
    {
        $teacherUser = $booking->teacher?->user;

        if (! $teacherUser) {
            return false;
        }

        try {
            $this->notifications->send($teacherUser, new TeacherLastSessionNudge(
                $booking->id,
                $booking->student_id,
                $booking->student?->user?->name ?? '',
                $booking->package?->title ?? '',
                $lastSession->scheduled_at,
            ), 'booking.teacher_last_session');

            return true;
        } catch (Throwable $e) {
            Log::error('فشل إرسال تنبيه آخر جلسة للمعلم', ['booking_id' => $booking->id, 'exception' => $e->getMessage()]);

            return false;
        }
    }

    private function notifyAdmins(Collection $admins, Booking $booking, ClassSession $lastSession): bool
    {
        $student = $booking->student;
        $delivered = false;

        foreach ($admins as $admin) {
            try {
                // نسخة لكل مستلم — TracksNotificationLog يحفظ أرقام سجلاته على الكائن نفسه
                $this->notifications->send($admin, new SubscriptionEndingSoon(
                    $booking->id,
                    $booking->student_id,
                    $student?->user?->name ?? '',
                    $student?->user?->phone ?: $student?->guardian_phone,
                    $booking->package?->title ?? '',
                    $booking->teacher?->user?->name ?? '',
                    $lastSession->scheduled_at,
                ), 'booking.subscription_ending_soon');

                $delivered = true;
            } catch (Throwable $e) {
                Log::error('فشل إرسال إشعار قرب انتهاء الاشتراك للأدمن', [
                    'booking_id' => $booking->id,
                    'admin_id' => $admin->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $delivered;
    }
}
