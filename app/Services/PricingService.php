<?php

namespace App\Services;

use App\Models\Package;

/**
 * منطق حساب السعر الوحيد في النظام — لا يُكتب هذا الحساب في أي مكان آخر
 * (PackageApprovalService و CourseApprovalService كلاهما يستدعيان هذه الخدمة).
 *
 * الصيغة محسومة معمارياً — سعر بالوحدة (بالساعة دائماً للباقات، أو للدورة
 * حسب pricing_mode) يُضرب بعدد الوحدات (units) قبل هامش المنصة، ثم تُضاف
 * نسبة المنصة فوق سعر المعلم (لا تُخصم منه) — المعلم يستلم سعره كاملاً دوماً:
 *   provider_total   = unit_price × units
 *   student_price    = provider_total × (1 + margin/100)
 *   platform_revenue = student_price - provider_total
 *   provider_net      = provider_total (المعلم يستلم كامل سعره، لا خصم عليه)
 */
class PricingService
{
    /**
     * @return array{student_price: float, platform_revenue: float, provider_total: float, provider_net: float}
     */
    public function calculateStudentPrice(float $unitPrice, float $marginPercent, float $units = 1): array
    {
        $providerTotal = round($unitPrice * $units, 2);
        $studentPrice = round($providerTotal * (1 + $marginPercent / 100), 2);
        $platformRevenue = round($studentPrice - $providerTotal, 2);

        return [
            'student_price' => $studentPrice,
            'platform_revenue' => $platformRevenue,
            'provider_total' => $providerTotal,
            'provider_net' => $providerTotal,
        ];
    }

    /**
     * سعر باقة بعدد جلسات معيّن ($sessions، افتراضياً sessions_count). الباقة الحرة سعر جلستها
     * ثابت والإجمالي مضاعفه بالضبط — ما يراه الطالب (سعر الجلسة × العدد) هو ما يدفعه بلا فرق
     * تقريب، ومنه student_price المخزَّن (سعر الحد الأدنى). الثابتة بالصيغة العامة أعلاه.
     *
     * @return array{student_price: float, platform_revenue: float, provider_total: float, provider_net: float}
     */
    public function calculatePackagePrice(Package $package, float $unitPrice, float $marginPercent, ?int $sessions = null): array
    {
        $sessions ??= $package->sessions_count;

        if (! $package->isFlexible()) {
            return $this->calculateStudentPrice($unitPrice, $marginPercent, $sessions);
        }

        $providerTotal = round($unitPrice * $sessions, 2);
        $studentPrice = round($this->calculateStudentPrice($unitPrice, $marginPercent)['student_price'] * $sessions, 2);

        return [
            'student_price' => $studentPrice,
            'platform_revenue' => round($studentPrice - $providerTotal, 2),
            'provider_total' => $providerTotal,
            'provider_net' => $providerTotal,
        ];
    }
}
