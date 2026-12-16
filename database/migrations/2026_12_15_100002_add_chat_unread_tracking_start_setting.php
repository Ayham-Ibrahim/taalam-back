<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * لحظة إطلاق متابعة الرسائل غير المقروءة — رسائل الطالب الأقدم منها لا تُحتسب
 * (Conversation::refreshUnreadTracking). بدونها: أول رسالة جديدة في محادثة فيها رسائل
 * غير مقروءة من قبل الإطلاق تعيد العدّ لأقدمها، فيصل تذكير المعلم وتنبيه الأدمن معاً
 * خلال دقائق. غير قابل للتعديل من اللوحة — ثابت تاريخي لا إعداد تشغيلي.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'chat_unread_tracking_started_at',
            'value' => now()->utc()->toDateTimeString(),
            'type' => 'string',
            'group' => 'chat',
            'label_ar' => 'بداية متابعة الرسائل غير المقروءة',
            'description' => 'رسائل الطلاب الأقدم من هذا الوقت (UTC) لا تُحتسب في التذكير وتنبيه الإدارة',
            'is_editable' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'chat_unread_tracking_started_at')->delete();
    }
};
