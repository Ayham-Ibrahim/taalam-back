<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** الحساب المختار بعد رمز الدخول حين يكون الرقم مكرراً بين حسابات مستقلة — راجع PhoneOtpService::login */
class ChoosePhoneLoginAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ticket' => ['required', 'string', 'size:64'],
            'user_id' => ['required', 'integer'],
        ];
    }

    public function attributes(): array
    {
        return [
            'ticket' => 'تذكرة الاختيار',
            'user_id' => 'الحساب',
        ];
    }
}
