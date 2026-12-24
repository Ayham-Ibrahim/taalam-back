<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreWhatsAppBroadcastRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            // اسم القالب كما اعتُمد في WhatsApp Manager — Meta ترفض الاسم الخاطئ ويظهر الخطأ في سجل الحملة
            'template' => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => ['required', 'string', 'max:16'],
            // قيم {{1}}، {{2}}... بالترتيب — Meta ترفض متغيراً فارغاً
            'parameters' => ['nullable', 'array', 'max:20'],
            'parameters.*' => ['required', 'string', 'max:1000'],
            'filters' => ['required', 'array'],
            ...WhatsAppBroadcastFiltersRequest::filterRules('filters.'),
        ];
    }

    public function messages(): array
    {
        return [
            'parameters.*.required' => 'كل متغيرات القالب مطلوبة',
            'filters.user_ids.required_if' => 'اختر مستخدماً واحداً على الأقل',
        ];
    }
}
