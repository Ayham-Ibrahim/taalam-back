<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/** غلاف رفيع فقط — نفس نمط CurriculumGradeSubjectsImport بالضبط. المنطق الفعلي في SubjectImportService. */
class SubjectsImport implements ToCollection, WithHeadingRow
{
    public function collection(Collection $rows): void
    {
        //
    }
}
