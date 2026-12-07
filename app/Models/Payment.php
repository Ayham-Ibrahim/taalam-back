<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Payment extends Model
{
    protected $fillable = [
        'booking_id',
        'enrollment_id',
        'support_package_purchase_id',
        'student_id',
        'stripe_session_id',
        'stripe_payment_intent',
        'stripe_charge_id',
        'amount',
        'provider_amount',
        'platform_amount',
        'currency',
        'method',
        'status',
        'paid_at',
        'failure_reason',
        'gateway_payload',
        'meta_context',
        'invoice_number',
        'invoice_path',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'provider_amount' => 'decimal:2',
            'platform_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'gateway_payload' => 'array',
            'meta_context' => 'array',
        ];
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function enrollment()
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function supportPackagePurchase()
    {
        return $this->belongsTo(SupportPackagePurchase::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * أول دفعة مدفوعة لكل طالب (حصة/دورة/دعم أكاديمي) بنفس تعريف "دفعوا لأول مرة" في
     * GrowthReportService — student_id => Payment (booking_id, enrollment_id, support_package_purchase_id).
     * null = كل الطلاب (للتصدير).
     */
    public static function firstPaidByStudent(?iterable $studentIds = null): Collection
    {
        $ids = $studentIds === null ? null : collect($studentIds)->filter()->unique()->values();
        if ($ids !== null && $ids->isEmpty()) {
            return collect();
        }

        $paid = fn () => static::query()
            ->where('payments.status', 'paid')
            ->where('payments.amount', '>', 0)
            ->whereNotNull('payments.student_id')
            ->when($ids, fn ($q) => $q->whereIn('payments.student_id', $ids));

        $firsts = $paid()->selectRaw('student_id, MIN(paid_at) as first_paid_at')->groupBy('student_id');

        return $paid()
            ->joinSub($firsts, 'firsts', fn ($j) => $j
                ->on('firsts.student_id', '=', 'payments.student_id')
                ->on('firsts.first_paid_at', '=', 'payments.paid_at'))
            ->orderBy('payments.id')
            ->get(['payments.student_id', 'payments.booking_id', 'payments.enrollment_id', 'payments.support_package_purchase_id'])
            ->unique('student_id')
            ->keyBy('student_id');
    }
}
