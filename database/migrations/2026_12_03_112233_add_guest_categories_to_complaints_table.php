<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * فئات مشكلة الزائر غير المسجَّل (نموذج "تواصل معنا" بلا حساب) لا تتعلق بحجز
 * أو جلسة كفئات الطالب/المعلم — فئات جديدة خاصة بها بدل إجبارها كلها على
 * 'other'. MODIFY COLUMN خام لنفس سبب add_chat_report_to_complaints_table
 * (لا doctrine/dbal مثبَّت فـ Schema::table العادي لا يعدّل ENUM).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE complaints MODIFY category ENUM(
                'session_quality', 'teacher_no_show', 'technical_issue',
                'payment_issue', 'schedule_issue', 'other', 'chat_report',
                'general_inquiry', 'login_issue', 'registration_issue', 'partnership'
            ) NOT NULL
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE complaints MODIFY category ENUM(
                'session_quality', 'teacher_no_show', 'technical_issue',
                'payment_issue', 'schedule_issue', 'other', 'chat_report'
            ) NOT NULL
        ");
    }
};
