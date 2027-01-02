<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\Payment;
use Illuminate\Support\Carbon;

/**
 * صافي أرباح المنصة لفترة = أرباحها من حصص المعلمين (باقات ودورات) + أرباحها من الدعم
 * الأكاديمي − رواتب الموظفين − مصاريف المنصة. لا حساب جديد: كل رقم من تقريره المعتمد نفسه، فيطابق ما يظهر فيه:
 * - حصص المعلمين: TeacherSessionsReportService (platformRevenue، حسب تاريخ الجلسة المنعقدة).
 * - الدعم الأكاديمي: AcademicSupportFinanceReportService (platformAmount، حسب تاريخ الدفع).
 * - الرواتب: EmployeePayrollService::report (netTotal بالدرهم) — كشوف شهرية، فيُحتسب راتب كل
 *   شهر تلمسه الفترة كاملاً.
 * - مصاريف المنصة: بنود Expense بالدرهم (إعلانات، سيرفرات، رسوم...)، حسب تاريخ الصرف ضمن الفترة،
 *   مع توزيعها على الفئات (expensesByCategory).
 * مستحقات المعلمين والداعمين لا تُطرح: التقريران يعطيان حصة المنصة بعد فصلها أصلاً.
 * إجمالي الدخل (قبل حصص المعلمين والداعمين، حسب تاريخ الدفع) للعرض فقط ولا يدخل في الصافي:
 * - مدفوعات الحصص: المدفوعات الناجحة للباقات والدورات.
 * - الدعم الأكاديمي: studentsPaid من AcademicSupportFinanceReportService.
 * - الدخل الكامل: مجموعهما.
 */
class PlatformNetProfitService
{
    /** حد معقول لعدد الأشهر في تقرير واحد (التفصيل الشهري يحسب كل شهر على حدة) */
    public const MAX_MONTHS = 24;

    public function __construct(
        private readonly TeacherSessionsReportService $sessionsReport,
        private readonly AcademicSupportFinanceReportService $supportReport,
        private readonly EmployeePayrollService $payroll,
    ) {}

    public function getReport(Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();

        $months = [];
        $cursor = $from->copy()->startOfMonth();

        while ($cursor->lte($to)) {
            $segmentStart = $cursor->copy()->max($from);
            $segmentEnd = $cursor->copy()->endOfMonth()->min($to);
            $months[] = $this->monthRow($cursor->format('Y-m'), $segmentStart, $segmentEnd);
            $cursor->addMonth();
        }

        $sum = fn (string $key) => round(array_sum(array_column($months, $key)), 2);

        return [
            'currency' => Employee::BASE_CURRENCY,
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => [
                'paymentsIncome' => $sum('paymentsIncome'),
                'supportIncome' => $sum('supportIncome'),
                'totalIncome' => $sum('totalIncome'),
                'sessionsProfit' => $sum('sessionsProfit'),
                'teacherAbsentProfit' => $sum('teacherAbsentProfit'),
                'studentNoShowProfit' => $sum('studentNoShowProfit'),
                'supportProfit' => $sum('supportProfit'),
                'totalProfit' => $sum('totalProfit'),
                'salaries' => $sum('salaries'),
                'expenses' => $sum('expenses'),
                'expensesByCategory' => $this->sumCategories(array_column($months, 'expensesByCategory')),
                'netProfit' => $sum('netProfit'),
                'sessionsCount' => (int) array_sum(array_column($months, 'sessionsCount')),
                'supportPurchasesCount' => (int) array_sum(array_column($months, 'supportPurchasesCount')),
            ],
            'months' => $months,
        ];
    }

    private function monthRow(string $month, Carbon $from, Carbon $to): array
    {
        $sessions = $this->sessionsReport->getReport($from, $to)['totals'];
        $support = $this->supportReport->getReport($from, $to)['totals'];
        $salaries = $this->payroll->report($month, $month, null)['summary']['netTotal'];

        $sessionsProfit = round((float) $sessions['platformRevenue'], 2);
        // أجزاء من أرباح الحصص: صافي قيمة جلسات فائتة بلا تعويضية — غياب المعلم (تنتقل للمعلم إن
        // أُنشئت تعويضية) وغياب الطلاب (بعد تعويض المعلم عنها)
        $teacherAbsentProfit = round((float) $sessions['teacherAbsentRevenue'], 2);
        $studentNoShowProfit = round((float) $sessions['studentNoShowRevenue'], 2);
        $supportProfit = round((float) $support['platformAmount'], 2);
        $paymentsIncome = (float) Payment::where('status', 'paid')
            ->whereNull('support_package_purchase_id')
            ->whereBetween('paid_at', [$from, $to])
            ->sum('amount');
        $totalProfit = round($sessionsProfit + $supportProfit, 2);
        $expensesByCategory = $this->sumCategories([
            Expense::whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
                ->groupBy('category')
                ->selectRaw('category, SUM(amount) AS total')
                ->pluck('total', 'category')
                ->all(),
        ]);
        $expenses = round(array_sum($expensesByCategory), 2);

        return [
            'month' => $month,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'sessionsCount' => (int) $sessions['sessionsCount'],
            'supportPurchasesCount' => (int) $support['purchasesCount'],
            'paymentsIncome' => round($paymentsIncome, 2),
            'supportIncome' => round((float) $support['studentsPaid'], 2),
            'totalIncome' => round($paymentsIncome + (float) $support['studentsPaid'], 2),
            'sessionsProfit' => $sessionsProfit,
            'teacherAbsentProfit' => $teacherAbsentProfit,
            'studentNoShowProfit' => $studentNoShowProfit,
            'supportProfit' => $supportProfit,
            'totalProfit' => $totalProfit,
            'salaries' => round((float) $salaries, 2),
            'expenses' => $expenses,
            'expensesByCategory' => $expensesByCategory,
            'netProfit' => round($totalProfit - (float) $salaries - $expenses, 2),
        ];
    }

    /**
     * مجموع المصاريف لكل فئة — كل الفئات دائماً بالترتيب نفسه (صفر لما لا بنود له)
     *
     * @param  list<array<string, float|string>>  $groups
     * @return array<string, float>
     */
    private function sumCategories(array $groups): array
    {
        return array_map(
            fn (string $category) => round(array_sum(array_map(fn ($g) => (float) ($g[$category] ?? 0), $groups)), 2),
            array_combine(array_keys(Expense::CATEGORIES), array_keys(Expense::CATEGORIES)),
        );
    }
}
