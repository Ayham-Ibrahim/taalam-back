<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateCurriculumGradeSubjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'curriculum_id' => ['required', 'integer', 'exists:curricula,id'],
            'grades' => ['required', 'array', 'min:1'],
            'grades.*' => ['integer', 'distinct', 'min:1', 'max:12'],
            'subject_ids' => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['integer', 'distinct', 'exists:subjects,id'],
            'role' => ['required', Rule::in(['core', 'elective', 'advanced', 'specialized'])],
            // أكتر من مادة بنفس الخانة (مجموعة بدائل) لازم اسم يميّزها —
            // required_with (لا required_if) لأنو الشرط هو "فيه عنصر ثاني أصلاً"
            // مش "قيمته تساوي كذا" (required_if بيقارن بقيمة حرفية، ما بتفحص الوجود)
            'slot_key' => ['nullable', 'string', 'max:60', 'required_with:subject_ids.1'],
            'slot_label_ar' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'curriculum_id.required' => 'اختر المنهج',
            'curriculum_id.exists' => 'المنهج المختار غير موجود',
            'grades.required' => 'اختر صفاً واحداً على الأقل',
            'grades.*.min' => 'الصف يجب أن يكون بين 1 و12',
            'grades.*.max' => 'الصف يجب أن يكون بين 1 و12',
            'grades.*.distinct' => 'لا يمكن اختيار نفس الصف مرتين',
            'subject_ids.required' => 'اختر مادة واحدة على الأقل',
            'subject_ids.*.exists' => 'إحدى المواد المختارة غير موجودة',
            'subject_ids.*.distinct' => 'لا يمكن اختيار نفس المادة مرتين',
            'role.required' => 'اختر نوع الخانة',
            'slot_key.required_with' => 'مجموعة البدائل (أكثر من مادة) تحتاج اسماً مميزاً للخانة',
        ];
    }
}
