<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * الزمن الافتراضي بين شرائح الهيرو صار 8 ثوانٍ (كان 6) — تُحدَّث القيمة الحالية
 * فقط لو لم يُغيّرها أحد الأدمن سابقاً عن القيمة الافتراضية القديمة، فلا تُفقَد
 * أي قيمة مخصَّصة مُدخَلة فعلاً من لوحة الإعدادات.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')
            ->where('key', 'hero_slide_interval_seconds')
            ->where('value', '6')
            ->update(['value' => '8']);
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('key', 'hero_slide_interval_seconds')
            ->where('value', '8')
            ->update(['value' => '6']);
    }
};
