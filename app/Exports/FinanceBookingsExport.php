<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** ملف صفحة "الحجوزات والمدفوعات": ورقة الحصص (الحجوزات) وورقة الدعم الأكاديمي، بنفس الفلتر */
class FinanceBookingsExport implements WithMultipleSheets
{
    public function __construct(private readonly array $filters = []) {}

    public function sheets(): array
    {
        return [
            new BookingsExport($this->filters),
            new SupportPackagePurchasesExport($this->filters),
        ];
    }
}
