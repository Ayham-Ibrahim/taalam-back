<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/** غلاف رفيع فقط — نفس نمط ReviewsImport بالضبط. المنطق الفعلي في SeoKeywordImportService. */
class SeoKeywordsImport implements ToCollection, WithHeadingRow
{
    public function collection(Collection $rows): void
    {
        //
    }
}
