<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * روابط تقرير الجلسة PDF من BBB (تنسيق report_pdf في getRecordings) — قائمة لأن للجلسة
 * تسجيلاً وتقريراً لكل مرة أُنشئت فيها غرفتها (BigBlueButtonService::getReportPdfUrls).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_sessions', function (Blueprint $table) {
            $table->json('bbb_report_urls')->nullable()->after('recording_url');
        });
    }

    public function down(): void
    {
        Schema::table('class_sessions', function (Blueprint $table) {
            $table->dropColumn('bbb_report_urls');
        });
    }
};
