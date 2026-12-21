<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCurriculumSlotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // صفوف الخانة كما يراها الأدمن الآن — تُطابَق مع القاعدة قبل أي تعديل
            'row_ids' => ['required', 'array', 'min:1'],
            'row_ids.*' => ['integer', 'distinct'],
            'subject_ids' => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['integer', 'distinct', 'exists:subjects,id'],
            'role' => ['required', Rule::in(['core', 'elective', 'advanced', 'specialized'])],
            'slot_label_ar' => ['nullable', 'string', 'max:120', 'required_with:subject_ids.1'],
        ];
    }

    public function messages(): array
    {
        return [
            'subject_ids.required' => 'اختر مادة واحدة على الأقل',
            'subject_ids.*.exists' => 'إحدى المواد المختارة غير موجودة',
            'subject_ids.*.distinct' => 'لا يمكن اختيار نفس المادة مرتين',
            'role.required' => 'اختر نوع الخانة',
            'slot_label_ar.required_with' => 'مجموعة البدائل (أكثر من مادة) تحتاج اسماً',
            'slot_label_ar.max' => 'اسم المجموعة يجب ألا يتجاوز 120 حرفاً',
        ];
    }
}
