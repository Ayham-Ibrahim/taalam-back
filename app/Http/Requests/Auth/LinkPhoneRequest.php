<?php

namespace App\Http\Requests\Auth;

/** الخطوة الثانية في ربط الرقم: نفس البيانات + الرمز المرسل على الرقم */
class LinkPhoneRequest extends SendLinkPhoneCodeRequest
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
