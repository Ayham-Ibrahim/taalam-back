<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use App\Services\TeachersLocationReportService;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * تقرير التسويق للمعلمين ضمن نفس الفلاتر: حسب الدولة، المنهج، المادة، النوع، الحالة، مصفوفتا
 * الدولة × المنهج/المادة، وقائمة المعلمين أنفسهم.
 */
class TeachersLocationReportExport implements WithMultipleSheets
{
    private const TYPE_LABELS = ['school' => 'مدرسي', 'university' => 'جامعي', 'training_center' => 'مركز تدريب'];

    private const STATUS_LABELS = [
        'created' => 'منشأ',
        'invited' => 'مدعو',
        'active_unverified' => 'نشط غير موثق',
        'pending_verification' => 'بانتظار التوثيق',
        'verified' => 'موثق',
        'suspended' => 'معلّق',
        'rejected' => 'مرفوض',
    ];

    private const METRIC_HEADINGS = ['عدد المعلمين', 'عدد من باع', 'نسبة من باع %', 'يدرّسون حالياً', 'طلاب دافعون', 'إجمالي ما دفعه الطلاب (AED)'];

    public function __construct(
        private readonly TeachersLocationReportService $reportService,
        private readonly array $filters,
    ) {}

    public function sheets(): array
    {
        $report = $this->reportService->getReport($this->filters);

        return [
            $this->groupSheet('حسب الدولة', 'الدولة', $report['byLocation'], fn (array $r) => $r['country'] ?? 'غير محدد', $report['totals']),
            // المعلم يُعد في كل منهج/مادة له — فلا صف إجمالي
            $this->groupSheet('حسب المنهج', 'المنهج', $report['byCurriculum'], fn (array $r) => $r['curriculum'] ?? 'بدون منهج'),
            $this->groupSheet('حسب المادة', 'المادة', $report['bySubject'], fn (array $r) => $r['subject'] ?? 'بدون مادة'),
            $this->groupSheet('حسب النوع', 'النوع', $report['byType'], fn (array $r) => self::TYPE_LABELS[$r['teacherType']] ?? $r['teacherType'], $report['totals']),
            $this->groupSheet('حسب الحالة', 'الحالة', $report['byStatus'], fn (array $r) => self::STATUS_LABELS[$r['status']] ?? $r['status'], $report['totals']),
            $this->matrixSheet('الدولة × المنهج', $report['matrix'], fn (array $c) => $c['curriculum'] ?? 'بدون منهج'),
            $this->matrixSheet('الدولة × المادة', $report['subjectMatrix'], fn (array $c) => $c['subject'] ?? 'بدون مادة'),
            $this->teachersSheet($this->reportService->allTeachers($this->filters)),
        ];
    }

    private function groupSheet(string $title, string $heading, array $rows, callable $label, ?array $totals = null): ReportSheet
    {
        return new ReportSheet($title, [$heading, ...self::METRIC_HEADINGS], array_map(fn (array $row) => [
            $label($row),
            ...$this->metrics($row),
        ], $rows), $totals ? ['الإجمالي', ...$this->metrics($totals)] : null);
    }

    private function matrixSheet(string $title, array $matrix, callable $columnLabel): ReportSheet
    {
        $columns = array_map($columnLabel, $matrix['columns']);

        $rows = array_map(fn (array $row) => [
            $row['country'] ?? 'غير محدد',
            ...$row['counts'],
            $row['total'],
        ], $matrix['rows']);

        $totals = array_map(fn (int $i) => array_sum(array_map(fn (array $row) => $row['counts'][$i], $matrix['rows'])), array_keys($matrix['columns']));

        return new ReportSheet($title, ['الدولة', ...$columns, 'الإجمالي'], $rows, [
            'الإجمالي', ...$totals, array_sum(array_column($matrix['rows'], 'total')),
        ]);
    }

    private function teachersSheet(array $teachers): ReportSheet
    {
        return new ReportSheet('المعلمون', [
            'المعلم', 'البريد', 'الهاتف', 'الدولة', 'المدينة', 'النوع', 'الحالة', 'المناهج', 'المواد',
            'تاريخ التسجيل', 'هل باع؟', 'يدرّس حالياً؟', 'طلاب دافعون', 'إجمالي ما دفعه الطلاب (AED)',
        ], array_map(fn (array $t) => [
            $t['name'],
            $t['email'],
            $t['phone'],
            $t['country'] ?? 'غير محدد',
            $t['city'] ?? '—',
            self::TYPE_LABELS[$t['teacherType']] ?? $t['teacherType'],
            self::STATUS_LABELS[$t['status']] ?? $t['status'],
            $t['curricula'] ? implode('، ', $t['curricula']) : '—',
            $t['subjects'] ? implode('، ', $t['subjects']) : '—',
            $t['registeredAt'],
            $t['isSelling'] ? 'نعم' : 'لا',
            $t['isTeaching'] ? 'نعم' : 'لا',
            $t['students'],
            $t['revenue'],
        ], $teachers), ['الإجمالي', count($teachers), '', '', '', '', '', '', '', '', '', '', '', array_sum(array_column($teachers, 'revenue'))]);
    }

    private function metrics(array $row): array
    {
        return [$row['teachers'], $row['selling'], $row['conversionRate'], $row['running'], $row['students'], $row['revenue']];
    }
}
