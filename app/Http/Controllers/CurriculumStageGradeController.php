<?php

namespace App\Http\Controllers;

use App\Models\Stage;
use App\Support\CurriculumStageGrades;
use Illuminate\Http\Request;

/**
 * القراءة العامة لتجاوزات حدود المرحلة الخاصة بمنهج معيّن (راجع
 * CurriculumStageGrades) — يستخدمها فورم إنشاء الباقة وفلاتر البحث سوا
 * لتضييق قائمة "الصف" حسب "المرحلة" بدقة تراعي منهج الباقة/الفلتر، بدل
 * الاعتماد على grade_from/grade_to الموحَّد وحده. منهج بلا تجاوز (الوزاري
 * وغيره) يرجع مصفوفة فاضية — المستدعي يرجع تلقائياً لاستخدام grade_from/
 * grade_to الأصلي لكل مرحلة (fallback، بلا أي تغيير بسلوكه الحالي).
 */
class CurriculumStageGradeController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'curriculum_id' => ['nullable', 'integer', 'exists:curricula,id'],
        ]);

        $curriculumId = $validated['curriculum_id'] ?? null;

        if (! $curriculumId || ! CurriculumStageGrades::hasOverrides($curriculumId)) {
            return $this->success([]);
        }

        $result = Stage::where('is_active', true)
            ->get(['id', 'name_ar'])
            ->map(function (Stage $stage) use ($curriculumId) {
                $range = CurriculumStageGrades::rangeFor($curriculumId, $stage->name_ar);
                if ($range === null) {
                    return null;
                }

                [$from, $to] = $range;

                return [
                    'stage_id' => $stage->id,
                    'grades' => $from <= $to ? array_map('strval', range($from, $to)) : [],
                ];
            })
            ->filter()
            ->values();

        return $this->success($result);
    }
}
