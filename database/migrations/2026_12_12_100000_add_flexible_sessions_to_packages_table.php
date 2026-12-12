<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الباقة الحرة (فردية فقط): الطالب يختار عدد جلساته بين sessions_count (الحد الأدنى) و
 * max_sessions (الحد الأعلى) اللذين يحددهما المعلم، ويدفع سعر الجلسة × العدد. student_price
 * يبقى سعر الحد الأدنى ("يبدأ من") فلا يتغير معناه في البحث والفلترة والعرض.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('is_flexible')->default(false)->after('session_format');
            $table->unsignedSmallInteger('max_sessions')->nullable()->after('sessions_count');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['is_flexible', 'max_sessions']);
        });
    }
};
