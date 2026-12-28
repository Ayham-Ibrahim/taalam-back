<?php

namespace App\Http\Requests\Auth\Concerns;

use App\Rules\UniquePhone;
use App\Services\PhoneOtpService;

/**
 * تسجيل الطالب برقمه متى فُعّل الدخول بالهاتف (PhoneOtpService::enabled): الرقم + رمز واتساب
 * بدل البريد وكلمة المرور — الطالب لا يدخل إلا برقمه أصلاً (AuthService::login)، فكلمة المرور
 * لا تُستعمل، والبريد لا يُطلب. الرمز نفسه يُستهلك في AuthService قبل إنشاء الحساب.
 */
trait RegistersStudentByPhone
{
    public function registersByPhone(): bool
    {
        return app(PhoneOtpService::class)->enabled();
    }

    /** @param  array<string, mixed>  $rules  قواعد التسجيل بالبريد وكلمة المرور */
    protected function withPhoneRegistration(array $rules): array
    {
        if (! $this->registersByPhone()) {
            return $rules;
        }

        unset($rules['password']);

        return [
            ...$rules,
            'email' => ['exclude'],
            'phone' => ['required', 'string', 'max:25', 'regex:/^\+?[0-9\s\-()]{7,24}$/', new UniquePhone(excludeGuestAccounts: true)],
            'code' => ['required', 'string', 'digits:6'],
        ];
    }
}
