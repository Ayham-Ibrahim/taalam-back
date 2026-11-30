<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * كشف مستحقات داعم أكاديمي — نظير Payout للمعلمين: بند لكل اشتراك باقة دعم مؤكَّد لم يُصرف
 * (SupporterPayoutService). حالتان: pending عند التوليد، وpaid بزر التحويل.
 */
class SupporterPayout extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    protected $attributes = [
        'currency' => 'AED',
        'status' => self::STATUS_PENDING,
    ];

    protected $fillable = [
        'academic_supporter_id',
        'period_start',
        'period_end',
        'purchases_count',
        'gross_amount',
        'net_amount',
        'currency',
        'status',
        'paid_at',
        'transfer_reference',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'gross_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    /** نفس Payout::scopeOverlappingMonth — كشف تتقاطع فترته مع الشهر (YYYY-MM) */
    public function scopeOverlappingMonth(Builder $query, string $month): Builder
    {
        $start = Carbon::createFromFormat('!Y-m', $month);

        return $query
            ->whereDate('period_start', '<=', $start->copy()->endOfMonth()->toDateString())
            ->whereDate('period_end', '>=', $start->toDateString());
    }

    /** فلاتر القائمة والتصدير المشتركة: status، month، academic_supporter_id */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['month']), fn ($q) => $q->overlappingMonth($filters['month']))
            ->when(! empty($filters['academic_supporter_id']), fn ($q) => $q->where('academic_supporter_id', $filters['academic_supporter_id']));
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    /** مع المحذوفين ناعماً — حذف الداعم لا يُسقط اسمه من كشوفه */
    public function supporter()
    {
        return $this->belongsTo(AcademicSupporter::class, 'academic_supporter_id')->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(SupporterPayoutItem::class);
    }
}
