<?php

namespace App\Http\Requests\Auth;

/** الرقم + الرمز المرسل عليه — للدخول وتأكيد تغيير الرقم معاً */
class VerifyPhoneCodeRequest extends SendPhoneCodeRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'code' => ['required', 'string', 'digits:6'],
        ];
    }

    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'code' => 'رمز التحقق',
        ];
    }
}
