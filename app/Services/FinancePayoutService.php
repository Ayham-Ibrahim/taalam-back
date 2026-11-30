<?php

namespace App\Services;

use App\Models\User;

/**
 * زر "توليد المستحقات" الموحّد في صفحة المستحقات المالية: كشوف المعلمين والمراكز، والداعمين
 * الأكاديميين، ورواتب الموظفين لشهر واحد — دفعة واحدة. كل خدمة آمنة التكرار، فلا معاملة جامعة:
 * فشلٌ في جزء يُصلَح بإعادة الضغط دون صرف شيء مرتين.
 */
class FinancePayoutService
{
    public function __construct(
        private readonly PayoutService $payouts,
        private readonly SupporterPayoutService $supporterPayouts,
        private readonly EmployeePayrollService $payroll,
    ) {}

    /**
     * الرواتب أولاً عمداً: هي الوحيدة التي قد تُرفض (عملة بلا سعر صرف، أو تعديل سعر شهر مقفل)،
     * و generateMonth يتحقق من الأسعار قبل إنشاء أي كشف — فالرفض لا يترك المعلمين والداعمين
     * مولَّدين وحدهم.
     *
     * @return array{teachers: int, supporters: int, employees: int, month: string}
     */
    public function generateAll(string $month, array $rates = [], ?User $by = null): array
    {
        $employees = $this->payroll->generateMonth($month, $rates, $by);

        return [
            'teachers' => $this->payouts->generateAll(),
            'supporters' => $this->supporterPayouts->generateAll(),
            'employees' => $employees,
            'month' => $month,
        ];
    }
}
