<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تقرير BBB بعد انتهاء كل اجتماع (meta_analytics-callback-url): دخول وخروج كل مشارك ومدته.
 * صف لكل اجتماع فعلي على BBB (internal_meeting_id) — إعادة إنشاء الغرفة أثناء الجلسة تعطي تقريراً
 * ثانياً لنفس الجلسة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_attendance_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_session_id')->constrained()->cascadeOnDelete();
            $table->string('internal_meeting_id')->unique();
            $table->dateTime('started_at');
            $table->dateTime('finished_at');
            $table->json('payload');
            $table->timestamps();

            $table->index(['class_session_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_attendance_reports');
    }
};
