<?php

namespace App\Support;

use App\Models\Package;
use App\Models\Stage;
use App\Models\Teacher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * تجاوز حدود المرحلة (grade_from/grade_to الموحَّدة بجدول stages — مبنية على
 * تقسيم المنهج الوزاري: ابتدائي 1-6 / اعدادي 7-9 / ثانوي 10-12) لمناهج واقعها
 * التعليمي مختلف فعلياً:
 * - الأمريكي (id=5): Elementary 1-5 / Middle School 6-8 / High School 9-12 —
 *   الصف 9 هو أول سنة ثانوية (Freshman)، مش آخر سنة إعدادي.
 * - البريطاني (id=4): ما في "إعدادي" منفصل أصلاً بهاد النظام — من Year 7
 *   لـYear 13 (كانوني 6-12) كلها "Secondary" وحدة؛ نطاق "الاعدادية" هون فاضٍ
 *   عمداً (from > to) كي ما تُستخدم لهاد المنهج بدل ما تعرض نطاقاً وهمياً.
 * مصدر وحيد يستخدمه الباك اند (CurriculumStageGradeController) والفرونت
 * (فورم إنشاء الباقة وفلاتر البحث سوا، عبر نفس الـAPI) — منهج بلا تجاوز هون
 * (الوزاري وغيره) بيستخدم grade_from/grade_to الأصلي من جدول stages بلا تغيير.
 */
class CurriculumStageGrades
{
    /** يمسحه TaxonomyController عند أي تعديل على المراحل */
    public const STAGES_CACHE_KEY = 'stages:active:all';

    public const AMERICAN_CURRICULUM_ID = 5;

    public const BRITISH_CURRICULUM_ID = 4;

    private const OVERRIDES = [
        self::AMERICAN_CURRICULUM_ID => [
            'الابتدائية' => [1, 5],
            'الاعدادية' => [6, 8],
            'الثانوية' => [9, 12],
        ],
        self::BRITISH_CURRICULUM_ID => [
            'الابتدائية' => [1, 5],
            'الاعدادية' => [1, 0],
            'الثانوية' => [6, 12],
        ],
    ];

    public static function hasOverrides(int $curriculumId): bool
    {
        return isset(self::OVERRIDES[$curriculumId]);
    }

    /** [from, to] أو null لو ما في تجاوز لهاد المنهج+المرحلة (استخدم grade_from/grade_to الأصلي) */
    public static function rangeFor(int $curriculumId, string $stageNameAr): ?array
    {
        return self::OVERRIDES[$curriculumId][$stageNameAr] ?? null;
    }

    /**
     * أسماء المراحل الصحيحة لهاد المنهج تحديداً ضمن صفوف معيّنة (grades[]) —
     * تُحسب طازة من جدول المراحل العام + التجاوزات فوق. تُستخدم لعرض "المنهج:
     * مراحله الخاصة" (بروفايل المعلم العام وكارد الباقة سوا) بدل الاعتماد على
     * قائمة مراحل مجمَّعة عبر كل المناهج مع بعض (يلي بتخلط مراحل منهج بتاني).
     */
    public static function stageNamesFor(int $curriculumId, array $grades): array
    {
        return self::stagesFor($curriculumId, $grades)->pluck('name_ar')->all();
    }

    /**
     * مراحل باقة من صفوفها عبر كل مناهجها معاً — نفس الصف قد يكون "إعدادي" بمنهج
     * و"ثانوي" بآخر. بلا منهج: التقسيم الموحَّد. فارغة = لا صفوف، أو لا مرحلة تغطيها.
     *
     * @return Collection<int, Stage>
     */
    public static function stagesForSelection(array $curriculumIds, array $grades): Collection
    {
        return collect($curriculumIds ?: [0])
            ->flatMap(fn ($id) => self::stagesFor((int) $id, $grades))
            ->unique('id')
            ->values();
    }

    /**
     * للعرض فقط، بلا أي كتابة: باقات أقدم من قاعدة المناهج تحمل مراحل مخزَّنة
     * مخالفة، فنعرض المحسوبة من صفوفها ونعود للمخزَّنة إن تعذّر الحساب.
     *
     * @return Collection<int, Stage>
     */
    public static function displayStagesFor(Package $package): Collection
    {
        $derived = self::stagesForSelection($package->curricula->pluck('id')->all(), $package->grades ?? []);

        return $derived->isNotEmpty() ? $derived : $package->stages->toBase();
    }

    /** @return Collection<int, Stage> */
    private static function stagesFor(int $curriculumId, array $grades): Collection
    {
        $uniqueGrades = collect($grades)->map(fn ($g) => (int) $g)->filter()->unique()->values();
        if ($uniqueGrades->isEmpty()) {
            return collect();
        }

        return self::activeStages()
            ->toBase()
            ->filter(function (Stage $stage) use ($curriculumId, $uniqueGrades) {
                [$from, $to] = self::rangeFor($curriculumId, $stage->name_ar) ?? [$stage->grade_from, $stage->grade_to];
                if ($from === null || $to === null || $from > $to) {
                    return false;
                }

                return $uniqueGrades->contains(fn ($g) => $g >= $from && $g <= $to);
            })
            ->values();
    }

    private static function activeStages()
    {
        // memo: تُقرأ لكل باقة × منهج بنتائج البحث — قراءة كاش واحدة للطلب كله
        return Cache::memo()->remember(self::STAGES_CACHE_KEY, 3600, fn () => Stage::where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'name_ar', 'grade_from', 'grade_to']));
    }

    /**
     * كل منهج من مناهج ملف المعلم الشخصي (curricula) مع مراحله الخاصة فيه
     * تحديداً، محسوبة من صفوف باقاته (packages.grades) المرتبطة بهاد المنهج
     * بالذات — مصدر وحيد يستخدمه PublicTeacherResource (الزائر) وTeacherController::show
     * (الأدمن/صاحب الحساب) سوا، فما يختلف المعروض حسب مين عم يشوف الملف.
     * يتطلب 'curricula' و'packages' (مع 'packages.curricula') محمَّلة مسبقاً
     * — وإلا بيرجع [] بهدوء بدل استعلامات إضافية غير متوقَّعة هون.
     */
    public static function forTeacher(Teacher $teacher): array
    {
        if (! $teacher->relationLoaded('curricula') || ! $teacher->relationLoaded('packages')) {
            return [];
        }

        return $teacher->curricula->map(function ($c) use ($teacher) {
            $grades = $teacher->packages
                ->filter(fn ($p) => $p->relationLoaded('curricula') && $p->curricula->contains('id', $c->id))
                ->flatMap(fn ($p) => $p->grades ?? [])
                ->unique()
                ->values()
                ->all();

            return [
                'id' => $c->id,
                'name_ar' => $c->name_ar,
                'stages' => self::stageNamesFor($c->id, $grades),
            ];
        })->values()->all();
    }
}
