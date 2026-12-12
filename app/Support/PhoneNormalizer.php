<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * صيغة دولية موحّدة للأرقام (E.164 بلا +) كما تطلبها Meta (Conversions API وWhatsApp Cloud API)،
 * وهي أيضاً مفتاح users.normalized_phone الذي يُطابَق به دخول الطالب برقمه.
 *
 * الرقم الدولي (+963… أو 00963…) يُقرأ بدولته الفعلية؛ الرقم المحلي بلا رمز دولة (05xxxxxxxx)
 * يُقرأ بدولة services.phone.default_region (الإمارات افتراضياً) — لذلك الفرونت يرسل الرقم
 * دولياً دائماً، والدولة الافتراضية للبيانات القديمة فقط. رقم غير صالح لدولته = null.
 *
 * البيانات القديمة فيها أيضاً أرقام معلمين سوريين ومصريين محلية (09…، 9…، 01…، 1…) ورمز دولة بلا +
 * (963…، 20…) — تُقرأ بشكلها إن لم تصلح بالدولة الافتراضية، راجع legacyCandidates.
 */
class PhoneNormalizer
{
    public static function toInternational(?string $phone, ?string $defaultRegion = null): ?string
    {
        $phone = trim((string) $phone);

        if ($phone === '' || preg_replace('/\D/', '', $phone) === '') {
            return null;
        }

        // 00 بادئة الاتصال الدولي — libphonenumber لا تعرفها إلا ضمن دولة بعينها
        $phone = preg_replace('/^\s*00/', '+', $phone);

        $number = self::parse($phone, $defaultRegion ?? config('services.phone.default_region', 'AE'));

        // دولة صريحة من المستدعي أو رقم دولي صريح (+) — لا تخمين
        if ($number === null && $defaultRegion === null && ! str_starts_with($phone, '+')) {
            foreach (self::legacyCandidates(preg_replace('/\D/', '', $phone)) as [$candidate, $region]) {
                if (($number = self::parse($candidate, $region)) !== null) {
                    break;
                }
            }
        }

        return $number;
    }

    /**
     * أشكال الأرقام القديمة المحفوظة بلا رمز دولة، بطولها وبادئتها لا بالمنطقة الزمنية (أغلبها افتراضية):
     * رمز دولة بلا + (11 رقماً فأكثر)، جوال سوري 09xxxxxxxx أو 9xxxxxxxx، جوال مصري 01xxxxxxxxx أو 1xxxxxxxxx.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    private static function legacyCandidates(string $digits): array
    {
        $candidates = [];

        if (strlen($digits) >= 11 && $digits[0] !== '0') {
            $candidates[] = ['+'.$digits, null];
        }

        if (preg_match('/^0?9\d{8}$/', $digits)) {
            $candidates[] = [$digits, 'SY'];
        }

        if (preg_match('/^0?1[0125]\d{8}$/', $digits)) {
            $candidates[] = [$digits, 'EG'];
        }

        return $candidates;
    }

    private static function parse(string $phone, ?string $region): ?string
    {
        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($phone, $region);
        } catch (NumberParseException) {
            return null;
        }

        if (! $util->isValidNumber($number)) {
            return null;
        }

        return ltrim($util->format($number, PhoneNumberFormat::E164), '+');
    }
}
