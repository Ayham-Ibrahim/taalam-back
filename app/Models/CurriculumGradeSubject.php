<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CurriculumGradeSubject extends Model
{
    private const CACHE_TTL = 3600;

    protected $fillable = [
        'curriculum_id',
        'grade',
        'subject_id',
        'role',
        'slot_key',
        'slot_label_ar',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'grade' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function curriculum()
    {
        return $this->belongsTo(Curriculum::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    /**
     * خانات منهج+صف مجمَّعة (مجموعات بدائل بـslot_key + خانات مستقلة). يستخدمها
     * CurriculumSubjectController::index (القراءة العامة لفورم الباقة) وlabelFor()
     * تحت (لعرض تسمية الخانة بكروت/تفاصيل الباقات المحفوظة أصلاً).
     */
    public static function slotsFor(int $curriculumId, int $grade): Collection
    {
        return self::slotsByGrade($curriculumId)->get($grade, fn () => collect());
    }

    /** يُستدعى بعد أي تعديل على خانات المنهج، أو على أسماء المواد المخزَّنة ضمنها */
    public static function forgetSlots(int ...$curriculumIds): void
    {
        foreach ($curriculumIds as $id) {
            Cache::memo()->forget(self::cacheKey($id));
        }
    }

    /**
     * المنهج كله بمفتاح واحد، ومحفوظ بالذاكرة طوال الطلب (memo) — صفحة باقات
     * تقرأ عشرات المرات (باقة × منهج × صف)، وكل قراءة استعلام مع كاش قاعدة البيانات.
     */
    private static function slotsByGrade(int $curriculumId): Collection
    {
        return Cache::memo()->remember(self::cacheKey($curriculumId), self::CACHE_TTL, fn () => self::query()
            ->where('curriculum_id', $curriculumId)
            ->where('is_active', true)
            ->with('subject:id,name_ar')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->toBase()
            ->groupBy('grade')
            ->map(fn ($rows) => $rows
                ->groupBy(fn ($row) => $row->slot_key ?? "single-{$row->id}")
                ->map(function ($group) {
                    $first = $group->first();

                    return [
                        'slot_key' => $first->slot_key,
                        'slot_label_ar' => $first->slot_label_ar,
                        'role' => $first->role,
                        'options' => $group->map(fn ($row) => [
                            'subject_id' => $row->subject_id,
                            'name_ar' => $row->subject->name_ar,
                        ])->values(),
                    ];
                })
                ->values()));
    }

    private static function cacheKey(int $curriculumId): string
    {
        return "curriculum-slots:{$curriculumId}";
    }

    /**
     * اسم خانة المادة (slot_label_ar) لمنهج+مادة معيّنين، أول تطابق عبر صفوف
     * الباقة (grades[])، مرتّبة تصاعدياً — null لو المادة "مستقلة" بلا خانة
     * بديلة (الحالة الشائعة)، أو لو المزيج غير مصنَّف بعد بجدول التصنيف.
     */
    public static function labelFor(int $curriculumId, int $subjectId, array $grades): ?string
    {
        $sortedGrades = collect($grades)->filter()->unique()->sort()->values();

        foreach ($sortedGrades as $grade) {
            $slot = self::slotsFor($curriculumId, (int) $grade)
                ->first(fn ($s) => collect($s['options'])->contains('subject_id', $subjectId));

            if ($slot && $slot['slot_label_ar']) {
                return $slot['slot_label_ar'];
            }
        }

        return null;
    }
}
