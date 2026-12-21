<?php

namespace App\Services;

use App\Imports\CurriculumGradeSubjectsImport;
use App\Models\Curriculum;
use App\Models\CurriculumGradeSubject;
use App\Models\Subject;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * استيراد دفعي لخانات "منهج+صف -> مواد صحيحة" (curriculum_grade_subjects) من
 * ملف Excel/CSV — بديل سريع لإدخال الخانات واحدة واحدة من CurriculumSubjectManager
 * لما يكون عدد الخانات كبير (مثلاً استيراد منهج كامل بكل صفوفه دفعة وحدة).
 *
 * المبدأ المتفَق عليه: استيراد إضافي بحت وidempotent — صف موجود أصلاً لنفس
 * (curriculum_id, grade, subject_id) يُتجاهل بهدوء (firstOrCreate)، تماماً
 * متل CurriculumSubjectAdminController::store()، فإعادة استيراد نفس الملف
 * مرتين لا تُنتج تكراراً ولا خطأ.
 *
 * تجميع "مجموعات البدائل" (OR) يصير تلقائياً بعمود group_label: كل الأسطر
 * يلي عندها نفس (curriculum + grade + group_label غير فاضي) بتتجمّع بنفس
 * slot_key (مُشتق حتمياً من الاسم، فإعادة الاستيراد بتعطي نفس slot_key).
 */
class CurriculumGradeSubjectImportService
{
    private const MAX_ROWS = 2000;

    /** عرض عمود slot_label_ar */
    private const MAX_LABEL_LENGTH = 120;

    private const ALLOWED_ROLES = ['core', 'elective', 'advanced', 'specialized'];

    /** @return array{imported: int, skipped_existing: int, failed: int, subjects_created: int, errors: array<int, array{row: int, errors: array}>} */
    public function import(UploadedFile $file): array
    {
        $sheets = Excel::toCollection(new CurriculumGradeSubjectsImport, $file);
        $rows = $sheets->first() ?? collect();

        if ($rows->count() > self::MAX_ROWS) {
            return [
                'imported' => 0,
                'skipped_existing' => 0,
                'failed' => 0,
                'subjects_created' => 0,
                'errors' => [['row' => 0, 'errors' => ['file' => ['الملف يتجاوز الحد الأقصى ('.self::MAX_ROWS.' صف)']]]],
            ];
        }

        // كاش أسماء المناهج/المواد — الملف ممكن يحتوي مئات الأسطر بنفس الأسماء المكررة
        $curriculaByName = Curriculum::pluck('id', 'name_ar')->mapWithKeys(fn ($id, $name) => [trim($name) => $id]);
        $subjectsByName = Subject::pluck('id', 'name_ar')->mapWithKeys(fn ($id, $name) => [trim($name) => $id]);
        $subjectsCreated = 0;

        $validRows = [];
        $errors = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // صف العناوين + فهرسة من صفر
            $data = $row->toArray();

            $curriculumName = $this->normalize($data['curriculum'] ?? null);
            $grade = $this->normalize($data['grade'] ?? null);
            $role = $this->normalize($data['role'] ?? null);
            $subjectName = $this->normalize($data['subject'] ?? null);
            $groupLabel = $this->normalize($data['group_label'] ?? null);

            // سطر فاضي بالكامل (صف فاصل بالإكسل) — يُتجاهل بصمت، مو خطأ
            if ($curriculumName === null && $grade === null && $subjectName === null) {
                continue;
            }

            $rowErrors = [];

            $curriculumId = $curriculumName !== null ? ($curriculaByName[$curriculumName] ?? null) : null;
            if ($curriculumName === null) {
                $rowErrors['curriculum'] = ['عمود curriculum مطلوب'];
            } elseif ($curriculumId === null) {
                $rowErrors['curriculum'] = ["لا يوجد منهج بالاسم \"{$curriculumName}\""];
            }

            if ($grade === null) {
                $rowErrors['grade'] = ['عمود grade مطلوب'];
            } elseif (! ctype_digit((string) $grade) || (int) $grade < 1 || (int) $grade > 12) {
                $rowErrors['grade'] = ['grade يجب أن يكون رقماً من 1 إلى 12'];
            }

            if ($role === null) {
                $rowErrors['role'] = ['عمود role مطلوب'];
            } elseif (! in_array($role, self::ALLOWED_ROLES, true)) {
                $rowErrors['role'] = ['role يجب أن يكون واحداً من: '.implode(', ', self::ALLOWED_ROLES)];
            }

            $subjectId = $subjectName !== null ? ($subjectsByName[$subjectName] ?? null) : null;
            if ($subjectName === null) {
                $rowErrors['subject'] = ['عمود subject مطلوب'];
            } elseif ($subjectId === null) {
                // مادة جديدة مش موجودة أصلاً — ننشئها تلقائياً بدل رفض السطر،
                // كي تصنيف منهج جديد كامل يصير بملف واحد بلا خطوة وسيطة
                // (إضافة المادة يدوياً من تاب "المواد" قبل الاستيراد)
                $newSubject = Subject::create([
                    'code' => Subject::generateUniqueCode(),
                    'name_ar' => $subjectName,
                    'education_type' => 'school',
                ]);
                $subjectId = $newSubject->id;
                $subjectsByName[$subjectName] = $subjectId;
                $subjectsCreated++;
            }

            if ($groupLabel !== null && mb_strlen($groupLabel) > self::MAX_LABEL_LENGTH) {
                $rowErrors['group_label'] = ['group_label يجب ألا يتجاوز '.self::MAX_LABEL_LENGTH.' حرفاً'];
            }

            if (! empty($rowErrors)) {
                $errors[] = ['row' => $rowNumber, 'errors' => $rowErrors];

                continue;
            }

            $validRows[] = [
                'row' => $rowNumber,
                'curriculum_id' => (int) $curriculumId,
                'grade' => (int) $grade,
                'role' => $role,
                'subject_id' => (int) $subjectId,
                'group_label' => $groupLabel,
            ];
        }

        // تجميع مجموعات البدائل: نفس (curriculum_id + grade + group_label غير فاضي) = نفس slot_key.
        // group_label فاضي = كل سطر خانة مستقلة لحاله (ما بينلحق بغيره حتى لو تشابه curriculum+grade).
        $groupKeyCounts = [];
        foreach ($validRows as $r) {
            if ($r['group_label'] === null) {
                continue;
            }
            $key = $r['curriculum_id'].'|'.$r['grade'].'|'.$r['group_label'];
            $groupKeyCounts[$key] = ($groupKeyCounts[$key] ?? 0) + 1;
        }

        $imported = 0;
        $skippedExisting = 0;
        $touchedCurricula = [];

        // الكل أو لا شيء: فشل أي صف يتراجع عن كل ما قبله بدل ترك الملف نصف مستورد
        DB::transaction(function () use ($validRows, $groupKeyCounts, &$imported, &$skippedExisting, &$touchedCurricula) {
            foreach ($validRows as $r) {
                $slotKey = null;
                $slotLabelAr = null;

                if ($r['group_label'] !== null) {
                    $key = $r['curriculum_id'].'|'.$r['grade'].'|'.$r['group_label'];
                    // أكتر من سطر فعلاً بنفس المجموعة = مجموعة بدائل حقيقية؛ سطر وحيد بس حمل
                    // اسم مجموعة بالغلط يُعامل كمادة مستقلة (نفس قاعدة CurriculumSubjectManager.jsx: isGroup = subjectIds.length > 1)
                    if (($groupKeyCounts[$key] ?? 0) > 1) {
                        $slotKey = $this->slotKeyFor($r);
                        $slotLabelAr = $r['group_label'];
                    }
                }

                $row = CurriculumGradeSubject::firstOrCreate(
                    [
                        'curriculum_id' => $r['curriculum_id'],
                        'grade' => $r['grade'],
                        'subject_id' => $r['subject_id'],
                    ],
                    [
                        'role' => $r['role'],
                        'slot_key' => $slotKey,
                        'slot_label_ar' => $slotLabelAr,
                    ]
                );

                if ($row->wasRecentlyCreated) {
                    $imported++;
                } else {
                    $skippedExisting++;
                }

                $touchedCurricula[$r['curriculum_id']] = true;
            }
        });

        CurriculumGradeSubject::forgetSlots(...array_keys($touchedCurricula));

        return [
            'imported' => $imported,
            'skipped_existing' => $skippedExisting,
            'failed' => count($errors),
            'subjects_created' => $subjectsCreated,
            'errors' => $errors,
        ];
    }

    /**
     * مفتاح المجموعة الموجودة أصلاً بنفس الاسم (كي ينضم الصف الجديد لها)، وإلا
     * مفتاح حتمي ثابت الطول — الاسم نفسه قد يتجاوز عمود slot_key (60 حرفاً).
     */
    private function slotKeyFor(array $row): string
    {
        $existing = CurriculumGradeSubject::query()
            ->where('curriculum_id', $row['curriculum_id'])
            ->where('grade', $row['grade'])
            ->where('slot_label_ar', $row['group_label'])
            ->whereNotNull('slot_key')
            ->value('slot_key');

        return $existing ?? 'imp_'.substr(sha1($row['group_label']), 0, 20).'_c'.$row['curriculum_id'].'_g'.$row['grade'];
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
