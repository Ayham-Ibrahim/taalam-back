<?php

namespace App\Services;

use App\Models\Booking;
use App\Notifications\BookingSubscriptionEnded;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * بريد انتهاء اشتراك الطالب بباقة: الاشتراك "منتهٍ" حين تنتهي كل جلساته (نفس تعريف
 * BookingService::assertNoOpenBookingForPackage الذي يسمح عندها بالاشتراك من جديد) — لا حين
 * يصير الحجز completed، فذلك لا يحدث إلا بتسجيل الحضور اليدوي. يُرسَل مرة واحدة لكل حجز
 * (bookings.subscription_ended_notified_at)، ومعه صف متابعة التجديد (SubscriptionRenewalService). من
 * حجز باقة جديدة منذ "بقيت جلسة واحدة" لا يصله البريد — جدّد قبل الانتهاء.
 */
class SubscriptionEndedNotificationService
{
    /** حجوزات مدفوعة فقط — الملغى/المنتهي المهلة لم يكن اشتراكاً فعلياً */
    private const PAID_STATUSES = ['confirmed', 'active', 'completed'];

    /** جلسات لا تُحسب (لم تُعقد) — لا تجعل الاشتراك مفتوحاً */
    private const VOID_SESSION_STATUSES = ['cancelled'];

    /**
     * لا بريد لاشتراك انتهت آخر جلساته قبل هذه المدة — حتى لا يصل بريد عن كل الاشتراكات
     * القديمة عند أول تشغيل بعد النشر. الطبيعي أن يُرسَل خلال دقائق من انتهاء آخر جلسة.
     */
    private const MAX_DELAY_DAYS = 7;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SubscriptionRenewalService $renewals,
    ) {}

    public function sendPending(): int
    {
        $now = now();
        $endExpression = 'DATE_ADD(class_sessions.scheduled_at, INTERVAL class_sessions.duration_min MINUTE)';
        $sent = 0;

        Booking::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->whereNull('subscription_ended_notified_at')
            // حجز تلاه تمديد مدفوع ليس نهاية الاشتراك — الإشعار يخص آخر حلقة في السلسلة
            ->lastPaidInChain(self::PAID_STATUSES)
            // الجلسات على سلسلة الاشتراك كلها (الأصلي + تمديداته) — جلسة تمديد أبكر من آخر جلسات أصله لا تُنهيه
            // انتهت آخر جلسة له مؤخراً (ضمن MAX_DELAY_DAYS)
            ->whereExists(Booking::chainSessionsQuery(self::PAID_STATUSES)
                ->whereNotIn('class_sessions.status', self::VOID_SESSION_STATUSES)
                ->whereRaw("{$endExpression} >= ?", [$now->clone()->subDays(self::MAX_DELAY_DAYS)]))
            // ولا جلسة له لم تنتهِ بعد (قادمة أو جارية، بما فيها التعويضية والمؤجَّلة)
            ->whereNotExists(Booking::chainSessionsQuery(self::PAID_STATUSES)
                ->whereNotIn('class_sessions.status', self::VOID_SESSION_STATUSES)
                ->whereRaw("{$endExpression} > ?", [$now]))
            ->with(['student.user.primaryAccount', 'package', 'teacher.user:id,name'])
            ->chunkById(100, function ($bookings) use (&$sent) {
                foreach ($bookings as $booking) {
                    // يُعلَّم أولاً — فشل بريد واحد لا يعيد إرساله كل دورة
                    $claimed = Booking::whereKey($booking->id)
                        ->whereNull('subscription_ended_notified_at')
                        ->update(['subscription_ended_notified_at' => now()]);

                    if (! $claimed) {
                        continue;
                    }

                    // باقة التجربة خارج متابعة التجديد — بريد الانتهاء وحده كما كان
                    $isTrial = (bool) $booking->package?->is_trial;
                    // حجز بعد "بقيت جلسة واحدة" تجديدٌ سبق الانتهاء — لا دعوة للتجديد لمن جدّد
                    $watchFrom = $booking->ending_soon_notified_at ? Carbon::parse($booking->ending_soon_notified_at) : now();
                    $renewal = $isTrial ? null : $this->renewals->renewalBookingFor($booking, $watchFrom);

                    $recipient = $this->renewals->recipientFor($booking);

                    if (! $renewal && $recipient && $this->sendSafely($recipient, $booking)) {
                        $sent++;
                    }

                    if (! $isTrial) {
                        $this->recordSafely($booking, $watchFrom, $renewal);
                    }
                }
            });

        return $sent;
    }

    private function recordSafely(Booking $booking, Carbon $watchFrom, ?Booking $renewal): void
    {
        try {
            $this->renewals->recordEnded($booking, $watchFrom, $renewal);
        } catch (Throwable $e) {
            Log::error('فشل تسجيل متابعة تجديد الاشتراك', ['booking_id' => $booking->id, 'exception' => $e->getMessage()]);
        }
    }

    private function sendSafely($recipient, Booking $booking): bool
    {
        try {
            $this->notifications->send($recipient, new BookingSubscriptionEnded(
                $booking,
                $this->renewals->linkFor($booking, $recipient),
                $this->renewals->heldSessionsCount($booking),
            ), 'booking.subscription_ended');

            return true;
        } catch (Throwable $e) {
            Log::error('فشل إرسال بريد انتهاء الاشتراك', [
                'booking_id' => $booking->id,
                'recipient_id' => $recipient->getKey(),
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
