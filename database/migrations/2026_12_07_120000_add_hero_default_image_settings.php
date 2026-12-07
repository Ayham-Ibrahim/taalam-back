<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * الصورة الافتراضية لقسم الهيرو بالصفحة الرئيسية (تظهر ما دام الأدمن لم يضف
 * عناصر من شاشة "صور وويدجيتات الهيرو") — صارت قابلة للتعديل من هناك بدل أن
 * تبقى ملفاً ثابتاً بالكود. راجع HeroImageController::updateDefault.
 * القيمتان فاضيتان افتراضياً = تبقى الصورة المدمجة الأصلية كما هي.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            [
                'key' => 'hero_default_image_path',
                'value' => '',
                'type' => 'string',
                'group' => 'content',
                'label_ar' => 'صورة الهيرو الافتراضية',
                'description' => 'تظهر ما دام لم تُضَف عناصر هيرو من شاشة "صور وويدجيتات الهيرو" — فاضية = الصورة المدمجة الأصلية',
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
                'description' => 'محسوب تلقائياً عند رفع الصورة الافتراضية — لا يُعدَّل يدوياً',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['hero_default_image_path', 'hero_default_gradient'])->delete();
    }
};
