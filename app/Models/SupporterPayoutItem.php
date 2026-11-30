<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** بند كشف مستحقات داعم: اشتراك باقة دعم واحد ومستحق الداعم منه (teacher_price للباقة وقت التوليد) */
class SupporterPayoutItem extends Model
{
    protected $fillable = [
        'supporter_payout_id',
        'support_package_purchase_id',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function payout()
    {
        return $this->belongsTo(SupporterPayout::class, 'supporter_payout_id');
    }

    public function purchase()
    {
        return $this->belongsTo(SupportPackagePurchase::class, 'support_package_purchase_id');
    }
}
