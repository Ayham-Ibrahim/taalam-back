<?php

namespace App\Http\Requests\Package;

use Illuminate\Foundation\Http\FormRequest;

/**
 * تعديل باقة معتمدة (نشطة/ممتلئة/معطّلة) — الحقول المرسلة فقط تُعدَّل. القواعد التي
 * تعتمد على حالة الباقة (سعر بانتظار الموافقة، عدد جلسات الجماعية) في
 * PackageService::updateApproved.
 */
class UpdateApprovedPackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('updateApproved', $this->route('package'));
    }

    protected function prepareForValidation(): void
    {
        foreach (['title', 'description'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'description' => ['sometimes', 'required', 'string', 'max:2000'],
            'teacher_price' => ['sometimes', 'required', 'numeric', 'min:0.01', 'max:100000'],
            'sessions_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:200'],
            // الباقة الحرة فقط (PackageService::updateApproved)
            'max_sessions' => ['sometimes', 'required', 'integer', 'min:1', 'max:200'],
            // التصنيف فوراً — نفس قواعد المسودة (UpdatePackageRequest)، والمجانية بلا تصنيف
            'subject_id' => ['sometimes', 'required', 'integer', 'exists:subjects,id'],
            'curriculum_ids' => ['sometimes', 'array', 'max:20'],
            'curriculum_ids.*' => ['integer', 'exists:curricula,id'],
            'stage_ids' => ['sometimes', 'array', 'max:20'],
            'stage_ids.*' => ['integer', 'exists:stages,id'],
            'grades' => ['sometimes', 'nullable', 'array', 'max:12'],
            'grades.*' => ['integer', 'distinct', 'min:1', 'max:12'],
            // الجماعية فقط عند تغيير عدد جلساتها: تاريخ لكل جلسة (PackageService::syncSchedules)
            'schedules' => ['nullable', 'array', 'min:1', 'max:200'],
            'schedules.*.date' => ['required_with:schedules', 'date', 'after_or_equal:today'],
            'schedules.*.start_time' => ['required_with:schedules', 'date_format:H:i'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'عنوان الباقة مطلوب',
            'title.max' => 'عنوان الباقة يجب ألا يتجاوز 180 حرفاً',
            'description.required' => 'الوصف حقل إلزامي ولا يمكن أن يكون فارغاً',
            'description.max' => 'الوصف يجب ألا يتجاوز 2000 حرف',
            'teacher_price.required' => 'يرجى تحديد سعر الساعة',
            'teacher_price.numeric' => 'سعر الساعة يجب أن يكون رقماً',
            'teacher_price.min' => 'سعر الساعة يجب ألا يقل عن 0.01',
            'teacher_price.max' => 'سعر الساعة يجب ألا يتجاوز 100000',
            'sessions_count.required' => 'يرجى تحديد عدد الجلسات',
            'sessions_count.integer' => 'عدد الجلسات يجب أن يكون رقماً صحيحاً',
            'sessions_count.min' => 'عدد الجلسات يجب ألا يقل عن 1',
            'sessions_count.max' => 'عدد الجلسات يجب ألا يتجاوز 200',
            'max_sessions.required' => 'يرجى تحديد الحد الأعلى لعدد الجلسات',
            'max_sessions.integer' => 'الحد الأعلى للجلسات يجب أن يكون رقماً صحيحاً',
            'max_sessions.min' => 'الحد الأعلى للجلسات يجب ألا يقل عن 1',
            'max_sessions.max' => 'الحد الأعلى للجلسات يجب ألا يتجاوز 200',
            'subject_id.required' => 'يرجى اختيار المادة',
            'subject_id.exists' => 'المادة المختارة غير موجودة',
            'curriculum_ids.max' => 'لا يمكن اختيار أكثر من 20 منهجاً',
            'curriculum_ids.*.exists' => 'أحد المناهج المختارة غير موجود',
            'stage_ids.max' => 'لا يمكن اختيار أكثر من 20 مرحلة',
            'stage_ids.*.exists' => 'إحدى المراحل المختارة غير موجودة',
            'grades.max' => 'لا يمكن اختيار أكثر من 12 صفاً',
            'grades.*.distinct' => 'لا يمكن اختيار نفس الصف أكثر من مرة',
            'grades.*.min' => 'الصف يجب أن يكون بين 1 و12',
            'grades.*.max' => 'الصف يجب أن يكون بين 1 و12',
            'schedules.min' =>'يرجى إضافة موعد واحد على الأقل',
            'schedules.max' => 'لا يمكن إضافة أكثر من 200 موعد',
            'schedules.*.date.required_with' => 'يرجى تحديد تاريخ كل جلسة',
            'schedules.*.date.date' => 'تاريخ الجلسة غير صالح',
            'schedules.*.date.after_or_equal' => 'لا يمكن اختيار تاريخ جلسة في الماضي',
            'schedules.*.start_time.required_with' => 'يرجى تحديد وقت بدء كل جلسة',
            'schedules.*.start_time.date_format' => 'صيغة وقت الجلسة غير صحيحة',
        ];
    }
}
