<?php

namespace App\Services;

use App\Models\AcademicSupporter;
use App\Models\SupporterPayout;
use App\Models\SupporterPayoutItem;
use App\Models\SupportPackagePurchase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * مستحقات الداعمين الأكاديميين — نظير PayoutService للمعلمين. يُستحق للداعم مبلغه من الاشتراك
 * بمجرد تأكيد دفع الطالب (confirmed_at): teacher_price للباقة، ثابت لا يتأثر بالكوبون (نفس حساب
 * AcademicSupportFinanceReportService). الاشتراك يُصرف مرة واحدة — unique على
 * supporter_payout_items.support_package_purchase_id.
 */
class SupporterPayoutService
{
    /**
     * زر توليد المستحقات: كشف لكل داعم بكل اشتراكاته المؤكَّدة غير المصروفة حتى لحظة الضغط. داعم بلا
     * مستحق موجب يُتخطى. آمن التكرار، ومعاملة وقفل مستقلان لكل داعم كـ PayoutService::generateAll.
     * $from: اشتراكات الفترة [$from، $until] وحدها (توليد شهر محدد).
     *
     * @return int عدد الكشوف المُنشأة
     */
    public function generateAll(?Carbon $until = null, ?Carbon $from = null): int
    {
        $until ??= now();

        $supporterIds = $this->unpaidPurchases($until, $from)
            ->distinct()
            ->pluck('academic_supporter_id');

        $created = 0;

        foreach ($supporterIds as $supporterId) {
            $payout = DB::transaction(function () use ($supporterId, $until, $from) {
                // القفل قبل أي قراءة — توليدان متزامنان لنفس الداعم يُنفَّذان بالتتابع (راجع PayoutService)
                AcademicSupporter::withTrashed()->whereKey($supporterId)->lockForUpdate()->first();

                return $this->createPayout($supporterId, $until, $from);
            });

            if ($payout) {
                $created++;
            }
        }

        return $created;
    }

    /** null: لا مستحق موجب لهذا الداعم */
    private function createPayout(int $supporterId, Carbon $until, ?Carbon $from): ?SupporterPayout
    {
        $purchases = $this->unpaidPurchases($until, $from)
            ->where('academic_supporter_id', $supporterId)
            ->with(['supportPackage' => fn ($q) => $q->withTrashed()])
            ->orderBy('confirmed_at')
            ->get();

        $items = $purchases
            ->map(fn (SupportPackagePurchase $purchase) => [
                'support_package_purchase_id' => $purchase->id,
                'amount' => round($purchase->supporterAmount(), 2),
            ])
            ->filter(fn (array $item) => $item['amount'] > 0)
            ->values();

        if ($items->isEmpty()) {
            return null;
        }

        $gross = round((float) $items->sum('amount'), 2);

        $payout = SupporterPayout::create([
            'academic_supporter_id' => $supporterId,
            'period_start' => ($from ?? $purchases->first()->confirmed_at)->toDateString(),
            'period_end' => $until->toDateString(),
            'purchases_count' => $items->count(),
            'gross_amount' => $gross,
            'net_amount' => $gross,
        ]);

        $now = now();

        SupporterPayoutItem::insert($items->map(fn (array $item) => $item + [
            'supporter_payout_id' => $payout->id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());

        return $payout;
    }

    /** اشتراكات مؤكَّدة حتى $until (ومن $from إن وُجد) لم تدخل أي كشف */
    private function unpaidPurchases(Carbon $until, ?Carbon $from = null)
    {
        return SupportPackagePurchase::query()
            ->where('status', 'confirmed')
            ->where('confirmed_at', '<=', $until)
            ->when($from, fn ($q) => $q->where('confirmed_at', '>=', $from))
            ->whereDoesntHave('supporterPayoutItem');
    }

    /** غير مدفوع → مدفوع مرة واحدة، مرجع التحويل اختياري (نفس PayoutService::markPaid) */
    public function markPaid(SupporterPayout $payout, ?string $transferReference = null): SupporterPayout
    {
        return DB::transaction(function () use ($payout, $transferReference) {
            $payout = SupporterPayout::lockForUpdate()->findOrFail($payout->id);

            if ($payout->isPaid()) {
                throw ValidationException::withMessages([
                    'status' => ['هذا الكشف مدفوع بالفعل'],
                ]);
            }

            $payout->update([
                'status' => SupporterPayout::STATUS_PAID,
                'paid_at' => now(),
                'transfer_reference' => $transferReference,
            ]);

            return $payout;
        });
    }
}
