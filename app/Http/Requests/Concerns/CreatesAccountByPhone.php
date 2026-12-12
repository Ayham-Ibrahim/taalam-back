<?php

namespace App\Http\Requests\Concerns;

use App\Rules\UniquePhone;
use App\Services\PhoneOtpService;
use App\Support\PhoneNormalizer;
use Closure;

/**
 * إنشاء الأدمن لحساب طالب أو معلم متى فُعّل الدخول بالهاتف (PhoneOtpService::enabled): الرقم وحده
 * بلا بريد ولا كلمة مرور — صاحب الحساب يدخل برقمه ورمز واتساب، فلا معنى لكلمة مرور يضعها الأدمن.
 * الرقم يجب أن يكون صالحاً بدولته (PhoneNormalizer) وإلا لا يصل الرمز ولا يدخل صاحبه أبداً.
 */
trait CreatesAccountByPhone
{
    public function createsByPhone(): bool
    {
        return app(PhoneOtpService::class)->enabled();
    }

    /** @param  array<string, mixed>  $rules  قواعد الإنشاء بالبريد وكلمة المرور */
    protected function withPhoneAccount(array $rules): array
    {
        if (! $this->createsByPhone()) {
            return $rules;
        }

        unset($rules['password']);

        return [
            ...$rules,
            'email' => ['exclude'],
            'phone' => ['required', 'string', 'max:25', $this->loginablePhone(), new UniquePhone],
        ];
    }

    private function loginablePhone(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (PhoneNormalizer::toInternational((string) $value) === null) {
                $fail('رقم الهاتف غير صالح — اكتبه مع رمز الدولة، فصاحب الحساب يدخل به عبر رمز واتساب.');
            }
        };
    }
}
