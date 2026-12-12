<?php

namespace App\Rules;

use App\Models\User;
use App\Services\PhoneOtpService;
use App\Support\PhoneNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * رقم الطالب والمعلم هو وسيلة دخوله متى فُعّل الدخول بالهاتف — يتغير فقط بإثبات ملكية الرقم الجديد
 * (PhoneOtpService::confirmPhoneChange)، وإلا يستولي على الحساب كل من وصل لجلسة مفتوحة.
 * إرسال الرقم الحالي نفسه (ولو بصيغة مكافئة) مقبول، فلا يُرفض حفظ بقية النموذج.
 */
class PhoneUnchangedWhenLoginByPhone implements ValidationRule
{
    public function __construct(private readonly User $user) {}

    public static function locks(User $user): bool
    {
        $phoneOtp = app(PhoneOtpService::class);

        return $phoneOtp->logsInByPhone($user) && $phoneOtp->enabled();
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::locks($this->user)) {
            return;
        }

        $unchanged = blank($value)
            ? blank($this->user->phone)
            : $value === $this->user->phone
                || ($this->user->normalized_phone !== null && PhoneNormalizer::toInternational((string) $value) === $this->user->normalized_phone);

        if (! $unchanged) {
            $fail('لتغيير رقم الهاتف استخدم زر "تغيير الرقم" وأكّده بالرمز الذي يصلك على واتساب.');
        }
    }
}
