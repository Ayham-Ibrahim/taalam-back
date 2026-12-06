<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * شراء طالب جامعي لباقة دعم — نظير Booking/Enrollment المبسّط (لا جلسات/BBB).
 * amount/currency ثابتان وقت الشراء (snapshot من SupportPackage::student_price وقتها).
 */
class SupportPackagePurchase extends Model
{
    protected $attributes = [
        'currency' => 'AED',
    ];

    protected $fillable = [
        'student_id',
        'academic_supporter_id',
        'support_package_id',
        'coupon_id',
        'amount',
        'discount_amount',
        'currency',
        'status',
        'hold_expires_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'hold_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function academicSupporter()
    {
        return $this->belongsTo(AcademicSupporter::class);
    }

    public function supportPackage()
    {
        return $this->belongsTo(SupportPackage::class);
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    /** بند كشف مستحقات الداعم الذي صُرف فيه هذا الاشتراك — null: لم يُصرف بعد */
    public function supporterPayoutItem()
    {
        return $this->hasOne(SupporterPayoutItem::class);
    }

    /** نظير Booking::scopeCreatedBetween — تاريخ إنشاء الاشتراك (الحجز)، والحدّان شاملان */
    public function scopeCreatedBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when(filled($from), fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when(filled($to), fn ($q) => $q->whereDate('created_at', '<=', $to));
    }

    /** نظير Booking::scopeActivityBetween — تاريخ الدفع إن وُجد وإلا تاريخ الإنشاء */
    public function scopeActivityBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when(filled($from), fn ($q) => $q->whereRaw('DATE('.Booking::ACTIVITY_DATE_SQL.') >= ?', [$from]))
            ->when(filled($to), fn ($q) => $q->whereRaw('DATE('.Booking::ACTIVITY_DATE_SQL.') <= ?', [$to]));
    }

    /**
     * مستحق الداعم = teacher_price للباقة، ثابت لا يتأثر بالكوبون (نفس حساب
     * AcademicSupportFinanceReportService) — يتطلب تحميل supportPackage مع المحذوفين ناعماً.
     */
    public function supporterAmount(): float
    {
        return (float) ($this->supportPackage?->teacher_price ?? 0);
    }
}
