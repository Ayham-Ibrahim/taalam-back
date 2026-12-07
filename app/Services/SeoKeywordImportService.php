<?php

namespace App\Services;

use App\Imports\SeoKeywordsImport;
use App\Models\SeoSetting;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

/**
 * استيراد كلمات مفتاحية (ملف Excel/CSV بعمود "keyword") لصفحة سيو واحدة —
 * تُدمَج (بلا تكرار) مع الكلمات الموجودة مسبقاً لنفس الصفحة ثم تُخزَّن. نفس
 * نمط ReviewImportService: معالجة متزامنة بلا Job/قائمة انتظار لأن حجم ملف
 * كلمات مفتاحية يبقى صغيراً نسبياً حتى مع آلاف الصفوف.
 */
class SeoKeywordImportService
{
    private const MAX_ROWS = 2000;

    /** يطابق قيد UpdateSeoSettingRequest (عمود keywords صار TEXT، راجع migration 2026_12_06_105340) */
    private const MAX_TOTAL_LENGTH = 20000;

    /** @return array{added: int, duplicates: int, keywords: string} */
    public function importForPage(string $pageKey, UploadedFile $file): array
    {
        $sheets = Excel::toCollection(new SeoKeywordsImport, $file);
        $rows = $sheets->first() ?? collect();

        $existing = SeoSetting::where('page_key', $pageKey)->first();
        $current = $this->splitKeywords($existing?->keywords);

        $seen = collect($current)->map(fn (string $k) => mb_strtolower($k))->flip();

        $added = 0;
        $duplicates = 0;

        foreach ($rows->take(self::MAX_ROWS) as $row) {
            $keyword = $this->normalize($row['keyword'] ?? null);

            if ($keyword === null) {
                continue;
            }

            $key = mb_strtolower($keyword);

            if ($seen->has($key)) {
                $duplicates++;

                continue;
            }

            $seen->put($key, true);
            $current[] = $keyword;
            $added++;
        }

        $keywords = $this->joinWithinLimit($current);

        SeoSetting::updateOrCreate(['page_key' => $pageKey], ['keywords' => $keywords]);

        return ['added' => $added, 'duplicates' => $duplicates, 'keywords' => $keywords];
    }

    /** @return array<int, string> */
    private function splitKeywords(?string $keywords): array
    {
        if ($keywords === null || trim($keywords) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $keywords)), fn (string $k) => $k !== ''));
    }

    /** @param array<int, string> $keywords */
    private function joinWithinLimit(array $keywords): string
    {
        $result = '';

        foreach ($keywords as $keyword) {
            $candidate = $result === '' ? $keyword : "{$result}, {$keyword}";

            if (mb_strlen($candidate) > self::MAX_TOTAL_LENGTH) {
                break;
            }

            $result = $candidate;
        }

        return $result;
    }

    private function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
