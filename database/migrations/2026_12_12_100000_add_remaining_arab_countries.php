<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * يكمل جدول countries (أُنشئ بدول الخليج الـ6 فقط — راجع
 * 2026_11_14_000002_add_countries_to_regions_and_students.php) بباقي دول
 * الجامعة العربية الـ16 — ليختار المعلم دولته الفعلية (الأردن/سوريا/مصر...)
 * بدل أن يجد قائمة خليجية فقط. إضافي بحت، لا يلمس الدول الست الموجودة.
 */
return new class extends Migration
{
    private const COUNTRIES = [
        ['code' => 'JO', 'name_ar' => 'الأردن', 'name_en' => 'Jordan'],
        ['code' => 'SY', 'name_ar' => 'سوريا', 'name_en' => 'Syria'],
        ['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt'],
        ['code' => 'LB', 'name_ar' => 'لبنان', 'name_en' => 'Lebanon'],
        ['code' => 'IQ', 'name_ar' => 'العراق', 'name_en' => 'Iraq'],
        ['code' => 'PS', 'name_ar' => 'فلسطين', 'name_en' => 'Palestine'],
        ['code' => 'YE', 'name_ar' => 'اليمن', 'name_en' => 'Yemen'],
        ['code' => 'LY', 'name_ar' => 'ليبيا', 'name_en' => 'Libya'],
        ['code' => 'TN', 'name_ar' => 'تونس', 'name_en' => 'Tunisia'],
        ['code' => 'DZ', 'name_ar' => 'الجزائر', 'name_en' => 'Algeria'],
        ['code' => 'MA', 'name_ar' => 'المغرب', 'name_en' => 'Morocco'],
        ['code' => 'SD', 'name_ar' => 'السودان', 'name_en' => 'Sudan'],
        ['code' => 'SO', 'name_ar' => 'الصومال', 'name_en' => 'Somalia'],
        ['code' => 'DJ', 'name_ar' => 'جيبوتي', 'name_en' => 'Djibouti'],
        ['code' => 'KM', 'name_ar' => 'جزر القمر', 'name_en' => 'Comoros'],
        ['code' => 'MR', 'name_ar' => 'موريتانيا', 'name_en' => 'Mauritania'],
    ];

    public function up(): void
    {
        $nextSortOrder = ((int) DB::table('countries')->max('sort_order')) + 1;

        DB::table('countries')->insertOrIgnore(array_map(fn (array $country, int $i) => [
            ...$country,
            'sort_order' => $nextSortOrder + $i,
            'created_at' => now(),
            'updated_at' => now(),
        ], self::COUNTRIES, array_keys(self::COUNTRIES)));
    }

    public function down(): void
    {
        DB::table('countries')->whereIn('code', array_column(self::COUNTRIES, 'code'))->delete();
    }
};
