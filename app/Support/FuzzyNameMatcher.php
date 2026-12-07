<?php

namespace App\Support;

/**
 * مطابقة اسم متسامحة لبحث المعلمين: توحيد الكتابة (همزات، ى/ي، ة/ه، تشكيل، حالة الأحرف)
 * ثم كل كلمة من البحث يجب أن تطابق كلمة من الاسم — بادئةً ("ahm" ← Ahmed) أو بفرق حرف
 * أو حرفين حسب طول الكلمة ("ahmad" ← Ahmed، "eaid" ← Eiad). كلمة من حرفين أو أقل
 * بادئة كلمة فقط بلا تسامح ("ei" ← Eiad لا Zeinah)، وإلا طابقت كل الأسماء تقريباً.
 */
class FuzzyNameMatcher
{
    /** درجات القرب — الأصغر أقرب، ويُرتَّب بها البحث قبل ترتيب المستخدم */
    public const SCORE_PREFIX = 0;     // كل كلمة بادئة كلمة من الاسم (أو مطابقة تامة)

    public const SCORE_SUBSTRING = 1;  // النص (3 أحرف فأكثر) جزء من الاسم

    public const SCORE_FUZZY = 2;      // بفرق حرف أو حرفين

    /** درجة القرب، أو null إن لم يطابق */
    public static function score(string $query, string $name): ?int
    {
        $queryWords = self::words($query);
        if ($queryWords === []) {
            return null;
        }

        $nameWords = self::words($name);
        $score = self::SCORE_PREFIX;
        foreach ($queryWords as $queryWord) {
            $best = null;
            foreach ($nameWords as $nameWord) {
                $wordScore = self::wordScore($queryWord, $nameWord);
                if ($wordScore !== null && ($best === null || $wordScore < $best)) {
                    $best = $wordScore;
                }
            }
            if ($best === null) {
                $score = null;
                break;
            }
            $score = max($score, $best);
        }

        $normalizedQuery = self::normalize($query);
        if (($score === null || $score > self::SCORE_SUBSTRING)
            && mb_strlen($normalizedQuery) >= 3
            && str_contains(self::normalize($name), $normalizedQuery)) {
            return self::SCORE_SUBSTRING;
        }

        return $score;
    }

    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text); // تشكيل وتطويل
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه']);

        return preg_replace('/\s+/u', ' ', $text);
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[\s\-_.]+/u', self::normalize($text))));
    }

    private static function wordScore(string $queryWord, string $nameWord): ?int
    {
        if (str_starts_with($nameWord, $queryWord)) {
            return self::SCORE_PREFIX;
        }

        $length = mb_strlen($queryWord);
        $allowed = match (true) {
            $length <= 2 => 0,
            $length <= 5 => 1,
            default => 2,
        };
        if ($allowed === 0) {
            return null;
        }

        // الكلمة الكاملة، أو بادئتها بنفس طول المكتوب (خطأ أثناء كتابة جزء من الاسم)
        $fuzzy = self::distance($queryWord, $nameWord) <= $allowed
            || (mb_strlen($nameWord) > $length && self::distance($queryWord, mb_substr($nameWord, 0, $length)) <= $allowed);

        return $fuzzy ? self::SCORE_FUZZY : null;
    }

    /**
     * مسافة Damerau (OSA) بالأحرف لا بالبايتات: إضافة/حذف/استبدال حرف، وتبديل حرفين
     * متجاورين = خطأ واحد ("eaid" ← eiad) — levenshtein() تعدّه خطأين وتعدّ بايتات الحرف العربي.
     */
    private static function distance(string $a, string $b): int
    {
        $s = mb_str_split($a);
        $t = mb_str_split($b);
        $n = count($s);
        $m = count($t);

        $d = [];
        for ($i = 0; $i <= $n; $i++) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $m; $j++) {
            $d[0][$j] = $j;
        }

        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $cost = $s[$i - 1] === $t[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $s[$i - 1] === $t[$j - 2] && $s[$i - 2] === $t[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $d[$n][$m];
    }
}
