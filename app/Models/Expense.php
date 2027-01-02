<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** بند مصروف للمنصة بالدرهم — يُطرح من صافي أرباح المنصة في شهر spent_on */
class Expense extends Model
{
    public const CATEGORY_MARKETING = 'marketing';

    public const CATEGORY_TECH = 'tech';

    public const CATEGORY_PAYMENT_FEES = 'payment_fees';

    public const CATEGORY_GOVERNMENT = 'government';

    public const CATEGORY_OTHER = 'other';

    /** الفئة => اسمها (للتصدير) */
    public const CATEGORIES = [
        self::CATEGORY_MARKETING => 'إعلانات وتسويق',
        self::CATEGORY_TECH => 'سيرفرات واشتراكات تقنية',
        self::CATEGORY_PAYMENT_FEES => 'رسوم بوابات الدفع',
        self::CATEGORY_GOVERNMENT => 'رسوم حكومية وقانونية',
        self::CATEGORY_OTHER => 'مصاريف أخرى',
    ];

    protected $fillable = [
        'spent_on',
        'category',
        'amount',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'spent_on' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
