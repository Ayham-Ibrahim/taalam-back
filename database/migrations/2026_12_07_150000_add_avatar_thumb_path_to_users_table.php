<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نسخة مصغَّرة (160px) من صورة المستخدم الشخصية — تُستخدَم فقط بأماكن العرض
 * الصغيرة (كاردات المعلمين بالبحث/أنواع التعليم/معلمون مميزون) بدل تحميل
 * الصورة الكاملة (640px) لعرضها بدائرة صغيرة. فاضية = تُستخدَم avatar_path
 * الكاملة كما كان الحال قبلها (راجع teacherService.js/TeacherCard.jsx).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_thumb_path')->nullable()->after('avatar_path');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('avatar_thumb_path');
        });
    }
};
