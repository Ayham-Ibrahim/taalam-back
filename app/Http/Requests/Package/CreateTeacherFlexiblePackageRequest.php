<?php

namespace App\Http\Requests\Package;

use Illuminate\Foundation\Http\FormRequest;

/**
 * باقة حرة يضيفها الأدمن باسم معلم — فردية دائماً، وأيامها أيام توفّر المعلم الحالية
 * (لا مدخل لها هنا). تُعتمد فوراً بنسبة المنصة المُرسلة (PackageService::createFlexibleForTeacher).
 */
class CreateTeacherFlexiblePackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'sessions_count' => ['required', 'integer', 'min:1', 'max:200'],
            'max_sessions' => ['required', 'integer', 'min:1', 'max:200'],
            'teacher_price' => ['required', 'numeric', 'min:0.01', 'max:100000'],
            'platform_margin_percent' => ['required', 'numeric', 'min:0'],
            'curriculum_ids' => ['nullable', 'array', 'max:20'],
            'curriculum_ids.*' => ['integer', 'exists:curricula,id'],
        ];
    }

    public function attributes(): array
    {
        return [
            'title' => 'عنوان الباقة',
            'description' => 'الوصف',
            'subject_id' => 'المادة',
            'sessions_count' => 'الحد الأدنى للجلسات',
            'max_sessions' => 'الحد الأعلى للجلسات',
            'teacher_price' => 'سعر الساعة للمعلم',
            'platform_margin_percent' => 'نسبة المنصة',
        ];
    }
}
