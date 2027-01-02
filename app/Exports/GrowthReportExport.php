<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * نمو المنصة — من GrowthReportService كما هو. نوعان:
 * - period: ورقة المؤشرات (الفترة مقابل السابقة) + ورقة اتجاه 12 شهراً.
 * - months: ورقة واحدة بالشهرين جنباً إلى جنب (الأول = previous، الثاني = current).
 * الأسماء العربية للمؤشرات منسوخة من growthReport.metrics في الفرونت.
 */
class GrowthReportExport implements WithMultipleSheets
{
    private const GROUPS = [
        'finance' => 'المالية',
        'students' => 'الطلاب',
        'teachers' => 'المعلمون',
        'activity' => 'النشاط',
    ];

    private const METRICS = [
        'grossRevenue' => 'إجمالي المدفوعات',
        'platformRevenue' => 'حصة المنصة من المدفوعات',
        'paymentsCount' => 'عدد المدفوعات',
        'averageOrderValue' => 'متوسط قيمة الطلب',
        'heldSessionsProfit' => 'أرباح حصص منعقدة',
        'studentNoShowProfit' => 'أرباح حصص غاب عنها الطلاب',
        'supportProfit' => 'أرباح الدعم الأكاديمي',
        'teacherAbsentHeldValue' => 'قيمة محتجزة لغياب المعلمين',
        'totalProfit' => 'إجمالي أرباح المنصة',
        'salaries' => 'رواتب الموظفين',
        'expenses' => 'مصاريف المنصة',
        'netProfit' => 'صافي أرباح المنصة',
        'operatingNetProfit' => 'صافي الربح بدون المحتجز',
        'newStudents' => 'الطلاب الجدد',
        'newSelfRegistered' => 'سجّلوا بأنفسهم',
        'newImported' => 'مستوردون',
        'newByAdmin' => 'أنشأهم الأدمن',
        'newSiblings' => 'حسابات إخوة',
        'newGuests' => 'زوار حجزوا تجربة بلا تسجيل',
        'activeStudents' => 'الطلاب النشطون',
        'firstTimePayers' => 'دفعوا لأول مرة',
        'newTeachers' => 'المعلمون الجدد',
        'newlyVerified' => 'وُثّقوا في الفترة',
        'activeTeachers' => 'المعلمون النشطون',
        'completedSessions' => 'الحصص المنعقدة',
        'newBookings' => 'حجوزات الباقات المدفوعة',
        'newEnrollments' => 'التسجيل في الدورات المدفوع',
        'manualSubscriptions' => 'اشتراكات يدوية من الأدمن',
        'trialBookings' => 'الحصص التجريبية',
        'trialConversionRate' => 'تحويل التجربة إلى دفع (%)',
    ];

    private const SALARY_METRICS = ['salaries', 'netProfit', 'operatingNetProfit'];

    private const PERCENT_METRICS = ['trialConversionRate'];

    private const TREND_COLUMNS = ['platformRevenue', 'netProfit', 'operatingNetProfit', 'teacherAbsentHeldValue', 'newStudents', 'newTeachers', 'completedSessions'];

    /** @param 'period'|'months' $mode */
    public function __construct(private readonly array $report, private readonly string $mode) {}

    public function sheets(): array
    {
        return $this->mode === 'months' ? [$this->monthsSheet()] : [$this->periodSheet(), $this->trendSheet()];
    }

    private function periodSheet(): ReportSheet
    {
        $period = $this->report['period'];
        $estimated = $this->report['estimatedSalaryMonths'];

        return new ReportSheet('المؤشرات', [
            'المجموعة',
            'المؤشر',
            "الفترة ({$period['from']} ← {$period['to']})",
            "السابقة ({$period['compareFrom']} ← {$period['compareTo']})",
            'الفرق',
            'نسبة التغير %',
            'ملاحظة',
        ], $this->kpiRows(
            fn (array $kpi) => [$kpi['current'], $kpi['previous']],
            [...$estimated['current'], ...$estimated['previous']],
        ));
    }

    private function monthsSheet(): ReportSheet
    {
        $months = $this->report['months'];
        $estimated = $this->report['estimatedSalaryMonths'];
        $header = fn (array $m) => $m['partial'] ? "{$m['month']} (حتى {$m['to']})" : $m['month'];

        return new ReportSheet('مقارنة شهرين', [
            'المجموعة',
            'المؤشر',
            $header($months['first']),
            $header($months['second']),
            'الفرق (الثاني عن الأول)',
            'نسبة التغير %',
            'ملاحظة',
        ], $this->kpiRows(
            fn (array $kpi) => [$kpi['previous'], $kpi['current']],
            [...($estimated['first'] ?? []), ...($estimated['second'] ?? [])],
        ));
    }

    /**
     * صف لكل مؤشر بترتيب المجموعات في الصفحة. القيم أرقام خام (null ← "—") كي تبقى قابلة للحساب في Excel.
     *
     * @param  callable(array): array{0: mixed, 1: mixed}  $columns  قيمتا العمودين بالترتيب المعروض
     * @param  string[]  $estimatedMonths  أشهر رواتبها تقديرية — تُذكر بجانب مؤشرات صافي الربح
     */
    private function kpiRows(callable $columns, array $estimatedMonths): array
    {
        $estimatedNote = $estimatedMonths === []
            ? ''
            : 'رواتب تقديرية (لم يُولَّد كشف): '.implode('، ', array_unique($estimatedMonths));

        $rows = [];
        foreach (self::GROUPS as $group => $groupLabel) {
            foreach ($this->report['kpis'][$group] ?? [] as $name => $kpi) {
                $rows[] = [
                    $groupLabel,
                    self::METRICS[$name] ?? $name,
                    ...array_map(fn ($v) => $v ?? '—', $columns($kpi)),
                    $kpi['change'] ?? '—',
                    // نسبة مئوية: الفرق بالنقاط يكفي (كالصفحة) — نسبة تغيّر النسبة مضلِّلة
                    in_array($name, self::PERCENT_METRICS, true) ? '—' : ($kpi['changePct'] ?? '—'),
                    in_array($name, self::SALARY_METRICS, true) ? $estimatedNote : '',
                ];
            }
        }

        $rows[] = [];
        // في عمود المؤشر (العريض أصلاً) لا عمود المجموعة — وإلا يوسّعه العرض التلقائي بلا داعٍ
        $rows[] = ['', "المبالغ بـ {$this->report['currency']} — تاريخ إصدار التقرير", now()->format('Y-m-d H:i')];

        return $rows;
    }

    private function trendSheet(): ReportSheet
    {
        $trend = $this->report['trend'] ?? [];
        $columns = $trend === [] ? [] : array_values(array_filter(self::TREND_COLUMNS, fn (string $c) => array_key_exists($c, $trend[0])));

        return new ReportSheet(
            'اتجاه 12 شهراً',
            ['الشهر', ...array_map(fn (string $c) => self::METRICS[$c], $columns), 'رواتب تقديرية'],
            array_map(fn (array $row) => [
                $row['month'],
                ...array_map(fn (string $c) => $row[$c], $columns),
                $row['salariesEstimated'] ? 'نعم' : 'لا',
            ], $trend),
        );
    }
}
