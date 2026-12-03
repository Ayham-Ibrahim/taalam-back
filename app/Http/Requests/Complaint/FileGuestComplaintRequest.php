<?php

namespace App\Http\Requests\Complaint;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FileGuestComplaintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:25', 'regex:/^\+?\d{7,24}$/'],
            'category' => ['required', Rule::in([
                'general_inquiry', 'login_issue', 'registration_issue', 'partnership', 'other',
            ])],
            'description' => ['required', 'string', 'max:2000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'phone' => 'رقم الهاتف',
            'category' => 'نوع الطلب',
            'description' => 'الرسالة',
        ];
    }
}
