<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * لحظة إطلاق متابعة التجديد — التمديد قبل الانتهاء الأقدم منها لا يُسجَّل صفاً مجدَّداً
 * (SubscriptionRenewalService::recordExtendedBeforeEnd). بدونها: أول تشغيل بعد النشر يسجّل بصمت
 * تمديدات آخر 60 يوماً "جدّد" بلا مقابلها ممن لم يجدد، فتظهر نسبة التجديد أعلى من حقيقتها.
 * غير قابل للتعديل من اللوحة — ثابت تاريخي لا إعداد تشغيلي.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'renewal_tracking_started_at',
            'value' => now()->utc()->toDateTimeString(),
            'type' => 'string',
            'group' => 'booking',
            'label_ar' => 'بداية متابعة تجديد الاشتراكات',
            'description' => 'التمديدات الأقدم من هذا الوقت (UTC) لا تُحتسب في صفحة "لم يجدّدوا" ونسبة التجديد',
            'is_editable' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'renewal_tracking_started_at')->delete();
    }
};
