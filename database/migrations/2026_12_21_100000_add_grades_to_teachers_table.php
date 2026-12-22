<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الصفوف التي يدرّسها المعلم المدرسي — أرقام صِرفة 1-12 كـ packages.grades
 * (عمود JSON مباشر بلا جدول تصنيف). الجامعي والمركز التدريبي بلا صفوف.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->json('grades')->nullable()->after('exam_prep');
        });
    }

    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropColumn('grades');
        });
    }
};
