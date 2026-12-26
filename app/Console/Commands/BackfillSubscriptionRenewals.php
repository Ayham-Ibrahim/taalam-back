<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\SubscriptionRenewal;
use App\Services\SubscriptionRenewalService;
use Illuminate\Console\Command;
use Throwable;

/**
 * يضيف لصفحة "لم يجدّدوا" الاشتراكات التي انتهت قبل إطلاق متابعة التجديد — بلا أي بريد أو إشعار
 * (SubscriptionRenewalService::pastEndedWithoutRecord). من حجز بعد انتهاء اشتراكه يُسجَّل مجدَّداً.
 * آمن التكرار (يتجاهل ما له صف)، ويدوي فقط.
 */
class BackfillSubscriptionRenewals extends Command
{
    protected $signature = 'renewals:backfill
        {--days=90 : الاشتراكات التي انتهت خلال هذا العدد من الأيام}
        {--dry-run : عرض العدد بلا تنفيذ فعلي}';

    protected $description = 'يضيف الاشتراكات المنتهية قبل إطلاق متابعة التجديد لصفحة "لم يجدّدوا" بلا إرسال أي رسالة';

    public function handle(SubscriptionRenewalService $renewals): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')))->startOfDay();
        $total = $renewals->pastEndedWithoutRecord($since)->count();

        $this->info("اشتراكات منتهية بلا متابعة منذ {$since->toDateString()}: {$total}");

        if ($total === 0 || $this->option('dry-run')) {
            return self::SUCCESS;
        }

        $recorded = 0;
        $renewed = 0;
        $failed = 0;

        $renewals->pastEndedWithoutRecord($since)->chunkById(100, function ($bookings) use ($renewals, &$recorded, &$renewed, &$failed) {
            foreach ($bookings as $booking) {
                /** @var Booking $booking */
                try {
                    $record = $renewals->recordPast($booking);
                    $recorded++;
                    $renewed += $record->follow_up_status === SubscriptionRenewal::STATUS_RENEWED ? 1 : 0;
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("الحجز {$booking->id}: {$e->getMessage()}");
                }
            }
        });

        $this->info("أُضيف: {$recorded} (منهم جدّدوا: {$renewed})، فشل: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
