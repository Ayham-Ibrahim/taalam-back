<?php

namespace App\Support;

use App\Services\SettingsService;

/**
 * رسالة طالب لا تنتظر قراءة المعلم (شكر/تأكيد) — لا تبدأ متابعة غير المقروء
 * (ChatUnreadMonitorService). علامة استفهام = سؤال دائماً. غير ذلك تُتجاهل إن كانت:
 * عبارات من chat_acknowledgement_phrases وحدها (مع كلمات نداء/تأكيد مثل "يا أستاذ"، "جزيلاً")،
 * أو MAX_WORDS كلمات فأقل، أو بلا أحرف إطلاقاً (إيموجي/ترقيم). المقارنة بعد توحيد النص من
 * الطرفين: بلا تشكيل ولا ترقيم، أ/إ/آ = ا، ة = ه، ى = ي، والحروف المكررة حرف واحد
 * ("تماااام" = "تمام" — و"الله" تصير "اله" في الطرفين فتبقى المطابقة صحيحة).
 */
class ChatAcknowledgement
{
    public const MAX_WORDS = 3;

    private const FILLER_WORDS = [
        'يا', 'و', 'استاذ', 'استاذه', 'استاذي', 'استاذتي', 'دكتور', 'دكتوره', 'مس', 'مستر', 'معلمي', 'معلمتي',
        'كثير', 'كتير', 'جدا', 'جزيلا', 'الف', 'لك', 'لكم', 'كمان', 'ايضا', 'اخي', 'اختي',
        'so', 'very', 'much', 'sir', 'teacher', 'you', 'a', 'lot',
    ];

    public function __construct(private readonly SettingsService $settings) {}

    public function isAcknowledgement(string $body): bool
    {
        if (str_contains($body, '?') || str_contains($body, '؟')) {
            return false;
        }

        $text = self::normalize($body);
        if ($text === '' || count(explode(' ', $text)) <= self::MAX_WORDS) {
            return true;
        }

        $padded = " {$text} ";
        foreach ($this->phrases() as $phrase) {
            // حتى لا يبقى تكرار متجاور ("شكرا شكرا"): كل استبدال يستهلك المسافة المشتركة
            while (str_contains($padded, " {$phrase} ")) {
                $padded = str_replace(" {$phrase} ", ' ', $padded);
            }
        }

        $remaining = array_diff(preg_split('/\s+/u', trim($padded), -1, PREG_SPLIT_NO_EMPTY), self::fillerWords());

        return $remaining === [];
    }

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        $text = preg_replace('/(\p{L})\1+/u', '$1', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** الأطول أولاً — "شكرا جزيلا" قبل "شكرا" */
    private function phrases(): array
    {
        return collect(preg_split('/[,،\n]+/u', (string) $this->settings->get('chat_acknowledgement_phrases', '')))
            ->map(fn ($phrase) => self::normalize($phrase))
            ->filter()
            ->unique()
            ->sortByDesc(fn ($phrase) => mb_strlen($phrase))
            ->values()
            ->all();
    }

    private static function fillerWords(): array
    {
        return array_map(self::normalize(...), self::FILLER_WORDS);
    }
}
