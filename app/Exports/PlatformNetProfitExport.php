<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use App\Models\Expense;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * صافي أرباح المنصة لفترة — ورقتان: ملخص (للمدير مباشرة) وتفصيل شهري بصف إجمالي. الأرقام
 * من PlatformNetProfitService كما هي، بالدرهم.
 */
class PlatformNetProfitExport implements WithMultipleSheets
{
    public function __construct(private readonly array $report) {}

    public function sheets(): array
    {
        $totals = $this->report['totals'];
        $currency = $this->report['currency'];

        $summary = new ReportSheet('ملخص', ['البند', "القيمة ({$currency})"], [
            ['الفترة من', $this->report['filters']['from']],
            ['الفترة إلى', $this->report['filters']['to']],
            ['إجمالي الدخل الكامل (كل ما دفعه الطلاب)', $totals['totalIncome']],
            ['إجمالي دخل الحصص (الباقات والدورات)', $totals['paymentsIncome']],
            ['إجمالي دخل الدعم الأكاديمي', $totals['supportIncome']],
            ['أرباح المنصة من حصص المعلمين (الباقات والدورات)', $totals['sessionsProfit']],
            ['أرباح المنصة من الدعم الأكاديمي', $totals['supportProfit']],
            ['إجمالي أرباح المنصة', $totals['totalProfit']],
            ['رواتب الموظفين', $totals['salaries']],
            ['مصاريف المنصة', $totals['expenses']],
            ...array_map(
                fn (string $category, string $label) => ["— {$label}", $totals['expensesByCategory'][$category] ?? 0],
                array_keys(Expense::CATEGORIES),
                Expense::CATEGORIES,
            ),
            ['صافي أرباح المنصة', $totals['netProfit']],
            ['عدد الحصص المنعقدة', $totals['sessionsCount']],
            ['عدد اشتراكات الدعم الأكاديمي', $totals['supportPurchasesCount']],
            ['تاريخ إصدار التقرير', now()->format('Y-m-d H:i')],
        ]);

        $months = new ReportSheet('تفصيل شهري', [
            'الشهر',
            'من',
            'إلى',
            'الدخل الكامل',
            'دخل الحصص',
            'دخل الدعم الأكاديمي',
            'عدد الحصص',
            'أرباح الحصص',
            'اشتراكات الدعم',
            'أرباح الدعم الأكاديمي',
            'إجمالي الأرباح',
            'رواتب الموظفين',
            'مصاريف المنصة',
            'صافي الربح',
        ], array_map(fn (array $row) => [
            $row['month'],
            $row['from'],
            $row['to'],
            $row['totalIncome'],
            $row['paymentsIncome'],
            $row['supportIncome'],
            $row['sessionsCount'],
            $row['sessionsProfit'],
            $row['supportPurchasesCount'],
            $row['supportProfit'],
            $row['totalProfit'],
            $row['salaries'],
            $row['expenses'],
            $row['netProfit'],
        ], $this->report['months']), [
            'الإجمالي', '', '',
            $totals['totalIncome'],
            $totals['paymentsIncome'],
            $totals['supportIncome'],
            $totals['sessionsCount'],
            $totals['sessionsProfit'],
            $totals['supportPurchasesCount'],
            $totals['supportProfit'],
            $totals['totalProfit'],
            $totals['salaries'],
            $totals['expenses'],
            $totals['netProfit'],
        ]);

        return [$summary, $months];
    }
}
