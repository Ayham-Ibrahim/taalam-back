<?php

namespace App\Http\Requests\Auth;

/** ربط رقم بحساب قديم: البريد وكلمة المرور + الرقم الجديد — راجع PhoneOtpService::sendLinkCode */
class SendLinkPhoneCodeRequest extends SendPhoneCodeRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            ...parent::rules(),
        ];
    }

    public function attributes(): array
    {
        return [
            'email' => 'البريد الإلكتروني',
            'password' => 'كلمة المرور',
            ...parent::attributes(),
        ];
    }
}
