<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** أقل مدة التقاء المعلم بالطالب في مراقبة الحضور من تقرير BBB (SessionAttendanceReportService::monitor) */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'attendance_min_overlap_minutes',
            'value' => '10',
            'type' => 'integer',
            'group' => 'attendance',
            'label_ar' => 'أقل مدة التقاء المعلم بالطالب (دقيقة) — تقرير BBB',
            'description' => 'مراقبة فقط: التقى المعلم والطالب في الغرفة أقل من هذه المدة (اتفقا على الإلغاء) — يُعرض غياب المعلم في مراقبة تقرير BBB',
            'is_editable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'attendance_min_overlap_minutes')->delete();
    }
};
