<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * خطأ تحقق يحمل سبباً ثابتاً (reason) بجانب الرسائل — الفرونت يبني عليه تصرفاً لا نصاً فقط
 * (رقم غير مسجل ← رابط إنشاء حساب، رقم مسجل ← رابط دخول) دون مطابقة نص رسالة قد يتغير.
 */
class ReasonedValidationException extends ValidationException
{
    public string $reason = '';

    /** @param  array<string, string|array<int, string>>  $messages */
    public static function because(string $reason, array $messages): static
    {
        $exception = static::withMessages($messages);
        $exception->reason = $reason;

        return $exception;
    }
}
