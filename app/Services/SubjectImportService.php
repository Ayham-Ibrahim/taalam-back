<?php

namespace App\Services;

use App\Imports\SubjectsImport;
use App\Models\Subject;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * استيراد دفعي لمواد جديدة لجدول subjects من ملف Excel/CSV — بديل سريع
 * لإضافتها واحدة واحدة من تاب "المواد" لما يكون عدد المواد الجديدة كبير.
 *
 * idempotent بالاسم: مادة موجودة أصلاً بنفس name_ar (بالملف أو بالداتابيز)
 * تُتجاهل بهدوء (skipped_existing)، فإعادة استيراد نفس الملف مرتين لا تُنتج
 * تكراراً. عمود code اختياري — لو غاب يتولّد تلقائياً (Subject::generateUniqueCode)
 * لأنه عمود مطلوب وفريد بالجدول لكن بلا معنى فعلي لمواد مستوردة بالاسم فقط.
 */
class SubjectImportService
{
    private const MAX_ROWS = 2000;

    private const ALLOWED_EDUCATION_TYPES = ['school', 'university', 'training'];

    /** @return array{imported: int, skipped_existing: int, failed: int, errors: array<int, array{row: int, errors: array}>} */
    public function import(UploadedFile $file): array
    {
        $sheets = Excel::toCollection(new SubjectsImport, $file);
        $rows = $sheets->first() ?? collect();

        if ($rows->count() > self::MAX_ROWS) {
            return [
                'imported' => 0,
                'skipped_existing' => 0,
                'failed' => 0,
                'errors' => [['row' => 0, 'errors' => ['file' => ['الملف يتجاوز الحد الأقصى ('.self::MAX_ROWS.' صف)']]]],
            ];
        }

        // كاش بالاسم والرمز — نحدّثه أول ما نضيف مادة جديدة كي سطر تاني بنفس
        // الاسم (تكرار داخل الملف نفسه) يُعامَل كـ"موجود مسبقاً" لا يُنشأ مرتين
        $namesSeen = Subject::pluck('id', 'name_ar')->mapWithKeys(fn ($id, $name) => [trim($name) => $id]);
        $codesSeen = Subject::pluck('id', 'code')->keys()->flip();

        $imported = 0;
        $skippedExisting = 0;
        $errors = [];

        DB::transaction(function () use ($rows, &$namesSeen, &$codesSeen, &$imported, &$skippedExisting, &$errors) {
            foreach ($rows as $index => $row) {
                $rowNumber = $index + 2;
                $data = $row->toArray();

                $nameAr = $this->normalize($data['name_ar'] ?? null);
                $code = $this->normalize($data['code'] ?? null);
                $nameEn = $this->normalize($data['name_en'] ?? null);
                $educationType = $this->normalize($data['education_type'] ?? null);
                $sortOrder = $this->normalize($data['sort_order'] ?? null);

                // سطر فاضي بالكامل (صف فاصل بالإكسل) — يُتجاهل بصمت، مو خطأ
                if ($nameAr === null && $code === null) {
                    continue;
                }

                if ($nameAr === null) {
                    $errors[] = ['row' => $rowNumber, 'errors' => ['name_ar' => ['عمود name_ar مطلوب']]];

                    continue;
                }

                if (isset($namesSeen[$nameAr])) {
                    $skippedExisting++;

                    continue;
                }

                $rowErrors = [];

                if ($code !== null && isset($codesSeen[$code])) {
                    $rowErrors['code'] = ["الرمز \"{$code}\" مستخدَم بالفعل من مادة أخرى"];
                }

                if ($educationType !== null && ! in_array($educationType, self::ALLOWED_EDUCATION_TYPES, true)) {
                    $rowErrors['education_type'] = ['education_type يجب أن يكون واحداً من: '.implode(', ', self::ALLOWED_EDUCATION_TYPES)];
                }

                if ($sortOrder !== null && ! ctype_digit((string) $sortOrder)) {
                    $rowErrors['sort_order'] = ['sort_order يجب أن يكون رقماً صحيحاً'];
                }

                if (! empty($rowErrors)) {
                    $errors[] = ['row' => $rowNumber, 'errors' => $rowErrors];

                    continue;
                }

                $finalCode = $code ?? Subject::generateUniqueCode();

                $subject = Subject::create([
                    'code' => $finalCode,
                    'name_ar' => $nameAr,
                    'name_en' => $nameEn,
                    'education_type' => $educationType ?? 'school',
                    'sort_order' => $sortOrder !== null ? (int) $sortOrder : 0,
                ]);

                $namesSeen[$nameAr] = $subject->id;
                $codesSeen[$finalCode] = true;
                $imported++;
            }
        });

        return [
            'imported' => $imported,
            'skipped_existing' => $skippedExisting,
            'failed' => count($errors),
            'errors' => $errors,
        ];
    }

    private function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
