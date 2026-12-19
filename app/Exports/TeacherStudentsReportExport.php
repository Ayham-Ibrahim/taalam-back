<?php

namespace App\Exports;

use App\Services\TeacherStudentsReportService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * تقرير طلاب المعلمين — نفس TeacherStudentsReportService كجدول واحد: صف لكل طالب مع معلمه،
 * وخلية المعلم مدموجة عمودياً على صفوف طلابه (تجميع حسب المعلم)، وباقات الطالب في خلية واحدة
 * (سطر لكل اشتراك) فلا يتكرر اسمه. صف إجمالي واحد بآخره بمعادلات SUM.
 * الهاتف يُكتب نصاً صريحاً (bindValue) — وإلا يحوّله الـ binder الافتراضي لرقم ويحذف + أو الصفر البادئ.
 */
class TeacherStudentsReportExport extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    private const LAST_COLUMN = 'I';

    /** نطاق صفوف كل معلم في الورقة [أول، آخر] — لدمج خلية اسمه */
    private array $teacherRanges = [];

    private int $lastDataRow = 1;

    public function __construct(
        private readonly TeacherStudentsReportService $reportService,
        private readonly array $filters,
    ) {}

    public function array(): array
    {
        $report = $this->reportService->getReport(
            $this->filters['from'] ?? null,
            $this->filters['to'] ?? null,
            isset($this->filters['teacher_id']) ? (int) $this->filters['teacher_id'] : null,
        );

        $rows = [];
        foreach ($report['groups'] as $group) {
            // الصف 1 للعناوين، فأول صف بيانات = 2
            $first = count($rows) + 2;
            foreach ($group['rows'] as $row) {
                $rows[] = [
                    $group['teacherName'],
                    $row['studentName'],
                    $row['email'],
                    $row['phone'],
                    implode("\n", array_map(
                        fn (array $s) => "{$s['package']} ({$s['sessionsUsed']}/{$s['sessionsTotal']})",
                        $row['subscriptions'],
                    )),
                    implode('، ', $row['subjects']),
                    $row['sessionsUsed'],
                    $row['sessionsTotal'],
                    $row['amountPaid'],
                ];
            }
            $this->teacherRanges[] = [$first, count($rows) + 1];
        }
        $this->lastDataRow = count($rows) + 1;

        return $rows;
    }

    public function bindValue(Cell $cell, $value)
    {
        if ($cell->getColumn() === 'D' && $cell->getRow() > 1 && $value !== null) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function headings(): array
    {
        return ['المعلم', 'الطالب', 'البريد', 'الهاتف', 'الباقات (المأخوذة/الكلية)', 'المواد', 'الجلسات المأخوذة', 'الجلسات الكلية', 'المبلغ المدفوع (AED)'];
    }

    public function title(): string
    {
        return 'طلاب المعلمين';
    }

    public function columnWidths(): array
    {
        return ['A' => 26, 'B' => 26, 'C' => 30, 'D' => 17, 'E' => 55, 'F' => 24, 'G' => 15, 'H' => 14, 'I' => 18];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $last = self::LAST_COLUMN;
                $lastRow = $this->lastDataRow;

                $sheet->setRightToLeft(true);
                $sheet->freezePane('A2');
                $sheet->getStyle("A1:{$last}1")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4B6898']],
                ]);

                if ($lastRow < 2) {
                    return;
                }

                $sheet->getStyle("A2:{$last}{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
                foreach ($this->teacherRanges as [$first, $end]) {
                    if ($end > $first) {
                        $sheet->mergeCells("A{$first}:A{$end}");
                    }
                    $sheet->getStyle("A{$first}")->applyFromArray([
                        'font' => ['bold' => true],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    // خط فاصل تحت آخر طالب لكل معلم
                    $sheet->getStyle("A{$end}:{$last}{$end}")->getBorders()->getBottom()->setBorderStyle('medium');
                }

                $totalsRow = $lastRow + 1;
                $sheet->setCellValue("A{$totalsRow}", 'الإجمالي');
                foreach (['G', 'H', 'I'] as $column) {
                    $sheet->setCellValue("{$column}{$totalsRow}", "=SUM({$column}2:{$column}{$lastRow})");
                }
                $sheet->getStyle("I2:I{$totalsRow}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("A{$totalsRow}:{$last}{$totalsRow}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EDF0F5']],
                ]);
            },
        ];
    }
}
