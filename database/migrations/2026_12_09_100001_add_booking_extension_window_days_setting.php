<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * مهلة تمديد الاشتراك الفردي: يُقبل طلب جلسات إضافية ما دام الاشتراك قائماً أو خلال هذه
 * الأيام من نهاية آخر جلسة في الاشتراك الأصلي (جلسات التمديدات لا تُحسب) — راجع BookingService::extensionDeadline.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'booking_extension_window_days',
            'value' => '30',
            'type' => 'integer',
            'group' => 'booking',
            'label_ar' => 'مهلة تمديد الاشتراك بعد آخر جلسة (يوم)',
            'description' => 'يستطيع الطالب طلب جلسات إضافية بنفس سعر جلسة اشتراكه ما دام الاشتراك قائماً أو خلال هذه المدة من نهاية آخر جلسة فيه، وبعدها يشترك في الباقة من جديد',
            'is_editable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'booking_extension_window_days')->delete();
    }
};
