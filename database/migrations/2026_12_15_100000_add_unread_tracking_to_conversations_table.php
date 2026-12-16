<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * متابعة رسائل الطالب التي لم يقرأها مقدّم الخدمة (معلم/داعم) — راجع ChatUnreadMonitorService.
 * unread_since = وقت أقدم رسالة من الطالب لم يقرأها بعد، ويُفرَّغ مع العمودين
 * الآخرين عند قراءة مقدّم الخدمة أو رده. لا تعبئة للمحادثات القديمة: المتابعة تبدأ من أول
 * رسالة طالب بعد الإطلاق، كي لا يصل الأدمن سيل تنبيهات عن محادثات قديمة دفعة واحدة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('unread_since')->nullable()->after('last_message_at')->index();
            $table->timestamp('unread_reminder_sent_at')->nullable()->after('unread_since');
            $table->timestamp('unread_alert_sent_at')->nullable()->after('unread_reminder_sent_at');
        });

        DB::table('settings')->insertOrIgnore([
            [
                'key' => 'chat_unread_reminder_hours',
                'value' => '2',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'تذكير المعلم برسالة طالب لم يقرأها بعد (ساعة)',
                'description' => 'يصل المعلم/الداعم إشعار وبريد إن بقيت رسالة الطالب غير مقروءة هذه المدة (فتح المحادثة أو الرد يكفي). صفر: بلا تذكير',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'chat_unread_admin_alert_hours',
                'value' => '6',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'تنبيه الإدارة بعدم قراءة المعلم لرسالة طالب بعد (ساعة)',
                'description' => 'يصل كل الأدمنز إشعار وبريد إن بقيت رسالة الطالب غير مقروءة هذه المدة (فتح المحادثة أو الرد يكفي). صفر: بلا تنبيه',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'chat_quiet_hours_start',
                'value' => '22',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'بداية ساعات الهدوء الليلية للمحادثات (الساعة 0-23)',
                'description' => 'بتوقيت المعلم/الداعم: لا تُحسب ساعات الهدوء من مهلتي التذكير وتنبيه الإدارة عن الرسائل غير المقروءة. البداية = النهاية: بلا هدوء',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'chat_quiet_hours_end',
                'value' => '8',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'نهاية ساعات الهدوء الليلية للمحادثات (الساعة 0-23)',
                'description' => 'رسالة تصل ليلاً يبدأ عدّ مهلتها من هذه الساعة بتوقيت المعلم/الداعم',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'chat_acknowledgement_phrases',
                'value' => 'شكرا, شكرا لك, شكرا جزيلا, الف شكر, مشكور, مشكوره, يعطيك العافية, الله يعطيك العافية, جزاك الله خير, جزاك الله خيرا, بارك الله فيك, الله يسلمك, تسلم, تسلمي, تمام, اوكي, حاضر, طيب, ماشي, ممتاز, وصلت, وصل, ان شاء الله, بإذن الله, ok, okay, thanks, thank you, thx',
                'type' => 'string',
                'group' => 'chat',
                'label_ar' => 'عبارات الشكر والتأكيد في المحادثات (مفصولة بفواصل)',
                'description' => 'رسالة الطالب المكوّنة من هذه العبارات وحدها (أو 3 كلمات فأقل) بلا علامة استفهام لا تُعدّ بانتظار قراءة المعلم، فلا يصل عنها تذكير ولا تنبيه للإدارة',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['chat_unread_reminder_hours', 'chat_unread_admin_alert_hours', 'chat_quiet_hours_start', 'chat_quiet_hours_end', 'chat_acknowledgement_phrases'])->delete();

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['unread_since']);
            $table->dropColumn(['unread_since', 'unread_reminder_sent_at', 'unread_alert_sent_at']);
        });
    }
};
