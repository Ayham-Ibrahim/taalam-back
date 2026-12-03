<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * زائر غير مسجَّل يقدر يرسل رسالة/شكوى من صفحة "تواصل معنا" برقم هاتفه فقط —
 * بلا حساب على الإطلاق، فـ student_id/teacher_id/filed_by_user_id كلها null.
 * نفس نمط add_chat_report_to_complaints_table: MODIFY/CHECK خام لأن
 * doctrine/dbal غير مثبَّت، فـ Schema::table العادي لا يعدّل قيود CHECK.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complaints', function (Blueprint $table) {
            $table->string('guest_phone', 25)->nullable()->after('filed_by_user_id');
        });

        DB::statement('ALTER TABLE complaints DROP CONSTRAINT chk_complaints_filer');
        DB::statement('
            ALTER TABLE complaints
            ADD CONSTRAINT chk_complaints_filer
            CHECK (student_id IS NOT NULL OR teacher_id IS NOT NULL OR filed_by_user_id IS NOT NULL OR guest_phone IS NOT NULL)
        ');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE complaints DROP CONSTRAINT chk_complaints_filer');
        DB::statement('
            ALTER TABLE complaints
            ADD CONSTRAINT chk_complaints_filer
            CHECK (student_id IS NOT NULL OR teacher_id IS NOT NULL OR filed_by_user_id IS NOT NULL)
        ');

        Schema::table('complaints', function (Blueprint $table) {
            $table->dropColumn('guest_phone');
        });
    }
};
