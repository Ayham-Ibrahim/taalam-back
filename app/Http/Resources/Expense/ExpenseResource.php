<?php

namespace App\Http\Resources\Expense;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExpenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'spentOn' => $this->spent_on->toDateString(),
            'category' => $this->category,
            'amount' => (float) $this->amount,
            'note' => $this->note,
            'createdBy' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'createdAt' => optional($this->created_at)->toDateTimeString(),
        ];
    }
}
