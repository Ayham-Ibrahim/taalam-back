<?php

namespace App\Http\Resources\SupporterPayout;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupporterPayoutResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'supporterId' => $this->academic_supporter_id,
            'supporterName' => $this->supporter?->user?->name,
            'periodStart' => optional($this->period_start)->toDateString(),
            'periodEnd' => optional($this->period_end)->toDateString(),
            'purchasesCount' => $this->purchases_count,
            'totalAmount' => (float) $this->net_amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'paidAt' => optional($this->paid_at)->toDateString(),
            'transferReference' => $this->transfer_reference,
        ];
    }
}
