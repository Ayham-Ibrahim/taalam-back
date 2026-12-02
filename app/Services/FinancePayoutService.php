<?php

namespace App\Services;

use App\Models\EmployeeSalary;
use App\Models\Payout;
use App\Models\SupporterPayout;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * زر "توليد المستحقات" الموحّد في صفحة المستحقات المالية: كشوف المعلمين والمراكز، والداعمين
 * الأكاديميين، ورواتب الموظفين — كلها للشهر المختار، دفعة واحدة: للمعلمين والداعمين جلسات ذلك
 * الشهر واشتراكاته غير المصروفة فقط (حتى الآن إن كان الشهر الحالي). كل خدمة آمنة التكرار، فلا معاملة جامعة:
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

        $from = Carbon::createFromFormat('!Y-m', $month);
        $until = $from->copy()->endOfMonth()->min(now());

        return [
            'teachers' => $this->payouts->generateAll($until, $from),
            'supporters' => $this->supporterPayouts->generateAll($until, $from),
            'employees' => $employees,
            'month' => $month,
        ];
    }

    /**
     * زر "تحديد الكل كمدفوع": كل الكشوف غير المدفوعة بفلتر شهر الصفحة (للمعلمين والداعمين: كشوف
     * تتقاطع فترتها معه، وللرواتب: كشوف ذلك الشهر — نفس فلاتر القوائم والتصدير). scope تبويب واحد
     * أو all للثلاثة. كل كشف عبر markPaid الخاصة بنوعه (قفلها وسجلّها كما في التحديد الفردي)،
     * ومعاملة واحدة: فشلٌ في أي كشف لا يترك بعضها مدفوعاً.
     *
     * @return array{teachers: int, supporters: int, employees: int}
     */
    public function markAllPaid(string $scope, ?string $month, User $by): array
    {
        $includes = fn (string $tab) => $scope === 'all' || $scope === $tab;

        return DB::transaction(function () use ($includes, $month, $by) {
            $teachers = $includes('teachers')
                ? Payout::where('status', 'pending')
                    ->when($month, fn ($q) => $q->overlappingMonth($month))
                    ->get()
                    ->each(fn (Payout $payout) => $this->payouts->markPaid($payout))
                : collect();

            $supporters = $includes('supporters')
                ? SupporterPayout::filter(['status' => SupporterPayout::STATUS_PENDING, 'month' => $month])
                    ->get()
                    ->each(fn (SupporterPayout $payout) => $this->supporterPayouts->markPaid($payout))
                : collect();

            $employees = $includes('employees')
                ? EmployeeSalary::filter(['status' => EmployeeSalary::STATUS_PENDING, 'month' => $month])
                    ->get()
                    ->each(fn (EmployeeSalary $salary) => $this->payroll->markPaid($salary, $by))
                : collect();

            return [
                'teachers' => $teachers->count(),
                'supporters' => $supporters->count(),
                'employees' => $employees->count(),
            ];
        });
    }
}
