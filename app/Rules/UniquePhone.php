<?php

namespace App\Rules;

use App\Support\PhoneNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * بديل unique:users,phone يقارن الصيغة الموحّدة (normalized_phone) لا النص الخام — فلا يُقبل
 * 0501234567 لحساب و+971501234567 لآخر. رقم لا تفهمه PhoneNormalizer يُقارَن خاماً كما كان.
 * يشمل الحسابات المحذوفة ناعماً كـ unique:users,phone تماماً.
 */
class UniquePhone implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value)) {
            return;
        }

        $normalized = PhoneNormalizer::toInternational((string) $value);

        // الرقم الحالي نفسه ليس تغييراً — لا يُرفض حفظ اسم حساب لمجرد أن رقمه القديم مكرر بصيغة
        // أخرى في حساب آخر من قبل توحيد الأرقام (تُحل الازدواجية يدوياً لا بقفل الحساب)
        if ($this->ignoreUserId !== null && $normalized !== null
            && DB::table('users')->where('id', $this->ignoreUserId)->value('normalized_phone') === $normalized) {
            return;
        }

        $taken = DB::table('users')
            ->when($normalized !== null,
                fn ($q) => $q->where('normalized_phone', $normalized),
                fn ($q) => $q->where('phone', $value))
            ->when($this->ignoreUserId !== null, fn ($q) => $q->where('id', '!=', $this->ignoreUserId))
            ->exists();

        if ($taken) {
            $fail(':attribute مستخدم في حساب آخر.');
        }
    }
}
