<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePageContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'array'],
            // كل حقل عادي نص بسيط — ما عدا "faqs" (قائمة ديناميكية، راجع
            // FaqListEditor.jsx) التي تُفحَص بقواعدها الخاصة أدناه فتُستثنى هنا
            'content.*' => [
                'nullable',
                function ($attribute, $value, $fail) {
                    if (is_array($value)) {
                        return;
                    }
                    if (! is_null($value) && (! is_string($value) || mb_strlen($value) > 1000)) {
                        $fail('القيمة طويلة جداً أو غير صالحة.');
                    }
                },
            ],
            'content.faqs' => ['nullable', 'array', 'max:50'],
            'content.faqs.*.question' => ['required', 'string', 'max:300'],
            'content.faqs.*.answer' => ['required', 'string', 'max:2000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'content' => 'محتوى الصفحة',
        ];
    }
}
