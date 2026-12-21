<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use App\Notifications\PackageRejected;
use App\Traits\LogsAuditEvents;
use Illuminate\Validation\ValidationException;

class PackageApprovalService
{
    use LogsAuditEvents;

    public function __construct(
        private readonly PricingService $pricing,
        private readonly SettingsService $settings,
        private readonly NotificationService $notifications,
    ) {}

    public function approve(Package $package, User $admin, float $marginPercent): Package
    {
        if ($package->status !== 'pending_approval') {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن الموافقة إلا على باقة بانتظار المراجعة'],
            ]);
        }

        $this->assertMarginInRange($marginPercent);

        // teacher_price دائماً سعر الساعة الواحدة (كل جلسة = ساعة واحدة) — السعر الكلي × sessions_count
        // (الحرة: سعر حدها الأدنى، والطالب يدفع سعر الجلسة × العدد الذي يختاره)
        $computed = $this->pricing->calculatePackagePrice($package, (float) $package->teacher_price, $marginPercent);

        $old = $package->only(['status', 'platform_margin_percent', 'student_price', 'platform_revenue']);

        $package->update([
            'platform_margin_percent' => $marginPercent,
            'student_price' => $computed['student_price'],
            'platform_revenue' => $computed['platform_revenue'],
            'status' => 'active',
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'rejection_reason' => null,
        ]);

        $this->audit('package.approved', $package, $old, [
            'status' => 'active',
            'platform_margin_percent' => $marginPercent,
            'student_price' => $computed['student_price'],
            'platform_revenue' => $computed['platform_revenue'],
        ]);

        return $package;
    }

    public function reject(Package $package, User $admin, string $reason): Package
    {
        if ($package->status !== 'pending_approval') {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن الرفض إلا لباقة بانتظار المراجعة'],
            ]);
        }

        $old = $package->only(['status']);

        $package->update([
            'status' => 'rejected',
            'rejection_reason' => $reason,
        ]);

        $this->audit('package.rejected', $package, $old, ['status' => 'rejected'], $reason);

        $teacherUser = $package->teacher?->user;
        if ($teacherUser) {
            $this->notifications->send($teacherUser, new PackageRejected($package), 'package.rejected');
        }

        return $package;
    }

    /**
     * اعتماد سعر ساعة جديد طلبه المعلم لباقة معتمدة (PackageService::updateApproved) — يسري على
     * الحجوزات الجديدة فقط، والقائمة تبقى بمبالغها وقت الحجز. بلا نسبة تبقى نسبة الباقة الحالية.
     */
    public function approvePriceChange(Package $package, User $admin, ?float $marginPercent): Package
    {
        if (! $package->hasPendingPriceChange()) {
            throw ValidationException::withMessages([
                'package' => ['لا يوجد طلب تغيير سعر معلّق لهذه الباقة'],
            ]);
        }

        $marginPercent ??= (float) $package->platform_margin_percent;
        $this->assertMarginInRange($marginPercent);

        $computed = $this->pricing->calculatePackagePrice($package, (float) $package->pending_teacher_price, $marginPercent);

        $old = $package->only(['teacher_price', 'platform_margin_percent', 'student_price', 'platform_revenue']);

        $package->update([
            'teacher_price' => $package->pending_teacher_price,
            'platform_margin_percent' => $marginPercent,
            'student_price' => $computed['student_price'],
            'platform_revenue' => $computed['platform_revenue'],
            'pending_teacher_price' => null,
            'price_change_requested_at' => null,
            'price_change_rejection_reason' => null,
        ]);

        $this->audit('package.price_change_approved', $package, $old, $package->only(array_keys($old)), null, $admin->id);

        return $package;
    }

    /** السعر المعتمد الحالي يبقى كما هو، والسبب يظهر للمعلم */
    public function rejectPriceChange(Package $package, User $admin, string $reason): Package
    {
        if (! $package->hasPendingPriceChange()) {
            throw ValidationException::withMessages([
                'package' => ['لا يوجد طلب تغيير سعر معلّق لهذه الباقة'],
            ]);
        }

        $old = $package->only(['pending_teacher_price']);

        $package->update([
            'pending_teacher_price' => null,
            'price_change_requested_at' => null,
            'price_change_rejection_reason' => $reason,
        ]);

        $this->audit('package.price_change_rejected', $package, $old, ['pending_teacher_price' => null], $reason, $admin->id);

        return $package;
    }

    private function assertMarginInRange(float $marginPercent): void
    {
        $min = (float) $this->settings->get('min_platform_margin_percent', 0);
        $max = (float) $this->settings->get('max_platform_margin_percent', 1000);

        if ($marginPercent < $min || $marginPercent > $max) {
            throw ValidationException::withMessages([
                'platform_margin_percent' => ["نسبة المنصة يجب أن تكون بين {$min}% و {$max}%"],
            ]);
        }
    }
}
