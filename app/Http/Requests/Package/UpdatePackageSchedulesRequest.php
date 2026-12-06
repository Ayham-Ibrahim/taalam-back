<?php

namespace App\Http\Requests\Package;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * أوقات باقة فردية معتمدة فقط — بلا أي حقل آخر (العنوان والسعر وعدد الجلسات تمر بمراجعة
 * الأدمن). كل صف بوقت صريح: نطاق (start–end) أو ساعة محددة — لا صفوف "يوم فقط" هنا.
 */
class UpdatePackageSchedulesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('updateSchedules', $this->route('package'));
    }

    public function rules(): array
    {
        return [
            'schedules' => ['required', 'array', 'min:1', 'max:200'],
            'schedules.*.day_of_week' => ['required', 'integer', 'min:0', 'max:6'],
            'schedules.*.type' => ['required', Rule::in(['range', 'fixed'])],
            'schedules.*.start_time' => ['required', 'date_format:H:i'],
            'schedules.*.end_time' => ['nullable', 'required_if:schedules.*.type,range', 'date_format:H:i', 'after:schedules.*.start_time'],
        ];
    }

    public function messages(): array
    {
        return [
            'schedules.required' => 'يرجى اختيار وقت واحد على الأقل',
            'schedules.min' => 'يرجى اختيار وقت واحد على الأقل',
            'schedules.max' => 'لا يمكن إضافة أكثر من 200 وقت',
            'schedules.*.day_of_week.*' => 'اليوم المختار غير صالح',
            'schedules.*.type.*' => 'نوع الوقت المتاح غير صالح',
            'schedules.*.start_time.required' => 'يرجى تحديد وقت البدء',
            'schedules.*.start_time.date_format' => 'صيغة وقت البدء غير صحيحة',
            'schedules.*.end_time.required_if' => 'يرجى تحديد نهاية النطاق',
            'schedules.*.end_time.date_format' => 'صيغة نهاية النطاق غير صحيحة',
            'schedules.*.end_time.after' => 'نهاية النطاق يجب أن تكون بعد بدايته',
        ];
    }
}
