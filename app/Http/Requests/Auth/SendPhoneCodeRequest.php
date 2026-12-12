<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** طلب رمز على رقم الهاتف — للدخول وتغيير الرقم معاً. صلاحية الرقم نفسه تفحصها PhoneOtpService */
class SendPhoneCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:25', 'regex:/^\+?[0-9\s\-()]{7,24}$/'],
        ];
    }

    public function attributes(): array
    {
        return [
            'phone' => 'رقم الهاتف',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الهاتف يجب أن يحتوي أرقامًا فقط، مع رمز الدولة.',
        ];
    }
}
