<?php

namespace Tests\Concerns;

use App\Models\Booking;
use App\Models\Package;
use App\Models\Student;
use Illuminate\Support\Str;

/**
 * طلب حجز فردي بانتظار موافقة المعلم (pending_teacher_confirmation) — لم يعد الحجز الفوري
 * يُنشئه، لكن طلبات قديمة منه باقية في الإنتاج وتمر عبر approve/reject حتى تنتهي.
 */
trait CreatesLegacyBookingRequests
{
    /** @param  array<int, array{date: string, start_time: string}>  $slots */
    protected function createLegacyBookingRequest(Student $student, Package $package, array $slots, string $timezone = 'UTC'): Booking
    {
        return Booking::create([
            'reference' => 'BK-'.strtoupper(Str::random(10)),
            'student_id' => $student->id,
            'teacher_id' => $package->teacher_id,
            'package_id' => $package->id,
            'amount_paid' => $package->student_price,
            'teacher_amount' => round($package->student_price - $package->platform_revenue, 2),
            'platform_amount' => $package->platform_revenue,
            'margin_percent_snapshot' => $package->platform_margin_percent,
            'currency' => $package->currency,
            'sessions_total' => $package->sessions_count,
            'sessions_used' => 0,
            'sessions_remaining' => $package->sessions_count,
            'status' => 'pending_teacher_confirmation',
            'requested_date' => $slots[0]['date'],
            'requested_start_time' => $slots[0]['start_time'],
            'requested_slots' => $slots,
            'requested_timezone' => $timezone,
            'hold_expires_at' => null,
        ]);
    }
}
