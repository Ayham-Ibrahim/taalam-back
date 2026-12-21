<?php

namespace App\Http\Controllers;

use App\Models\CurriculumGradeSubject;
use Illuminate\Http\Request;

/**
 * القراءة العامة لـ"الخانات المسموحة" (منهج+صف → مواد صحيحة، مع دعم مجموعات
 * بدائل OR) — يستخدمها فورم إنشاء الباقة لتضييق قائمة المواد المعروضة بس،
 * بلا أي تحقق إجباري بالباك اند (راجع CreatePackageRequest، لم يتغيّر). لو
 * المزيج مش موجود بعد (الأدمن لسا ما حدد خانات له)، يرجع مصفوفة فاضية
 * والفرونت يرجع تلقائياً لعرض كل المواد (fallback).
 */
class CurriculumSubjectController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'curriculum_id' => ['nullable', 'integer', 'exists:curricula,id'],
            'grade' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $curriculumId = $validated['curriculum_id'] ?? null;
        $grade = $validated['grade'] ?? null;

        if (! $curriculumId || ! $grade) {
            return $this->success([]);
        }

        return $this->success(CurriculumGradeSubject::slotsFor($curriculumId, $grade));
    }
}
