<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * التصدير الشامل لصفحة المستحقات المالية: ملف واحد بثلاث أوراق — المعلمون والمراكز، والداعمون،
 * ورواتب الموظفين — بنفس فلاتر الصفحة المشتركة (status، month). الشهر للمعلمين والداعمين: كشوف
 * تتقاطع فترتها معه، وللرواتب: كشوف ذلك الشهر.
 */
class FinancePayoutsExport implements WithMultipleSheets
{
    public function __construct(private readonly array $filters = []) {}

    public function sheets(): array
    {
        return [
            new PayoutsExport($this->filters),
            new SupporterPayoutsExport($this->filters),
            new EmployeePayrollExport($this->filters),
        ];
    }
}
