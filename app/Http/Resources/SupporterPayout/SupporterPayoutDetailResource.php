<?php

namespace App\Http\Resources\SupporterPayout;

use App\Models\SupporterPayoutItem;
use Illuminate\Http\Request;

/** تفاصيل كشف داعم (GET supporter-payouts/{id}): حقول القائمة + بند لكل اشتراك بطالبه وباقته وتاريخ تأكيد دفعه */
class SupporterPayoutDetailResource extends SupporterPayoutResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'grossAmount' => (float) $this->gross_amount,
            'notes' => $this->notes,
            'createdAt' => optional($this->created_at)->toDateString(),
            'items' => $this->items
                ->sortBy(fn (SupporterPayoutItem $item) => [$item->purchase?->confirmed_at?->getTimestamp() ?? 0, $item->id])
                ->values()
                ->map(fn (SupporterPayoutItem $item) => [
                    'id' => $item->id,
                    'purchaseId' => $item->support_package_purchase_id,
                    'studentName' => $item->purchase?->student?->user?->name,
                    'packageTitle' => $item->purchase?->supportPackage?->title,
                    'confirmedAt' => $item->purchase?->confirmed_at?->toIso8601String(),
                    'amountPaid' => (float) ($item->purchase?->amount ?? 0),
                    'amount' => (float) $item->amount,
                ])
                ->all(),
        ];
    }
}
