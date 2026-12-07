<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * أُلغيت فكرة "صورة افتراضية مُدارة من لوحة الإعدادات" — الشريحة الافتراضية
 * صارت دائماً جزءاً ثابتاً من تسلسل شرائح الهيرو (راجع Hero.jsx) بدل أن تكون
 * بديلاً يظهر فقط حين تكون قائمة الويدجيتات فاضية، فلم تعد هناك حاجة لهذين
 * الإعدادين. يُحذَف أي ملف مرفوع فعلياً تحتهما قبل حذف الصفّين.
 */
return new class extends Migration
{
    public function up(): void
    {
        $path = DB::table('settings')->where('key', 'hero_default_image_path')->value('value');

        if ($path) {
            Storage::disk('public')->delete(Str::after($path, '/storage/'));
        }

        DB::table('settings')->whereIn('key', ['hero_default_image_path', 'hero_default_gradient'])->delete();
    }

    public function down(): void
    {
        DB::table('settings')->insertOrIgnore([
            [
                'key' => 'hero_default_image_path',
                'value' => '',
                'type' => 'string',
                'group' => 'content',
                'label_ar' => 'صورة الهيرو الافتراضية',
                'description' => null,
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'hero_default_gradient',
                'value' => '',
                'type' => 'json',
                'group' => 'content',
                'label_ar' => 'تدرّج الصورة الافتراضية',
                'description' => null,
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }
};
