<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سجل تنبيهات الإدارة عن رسائل طالب لم يقرأها المعلم/الداعم (صفحة "تنبيهات" في لوحة الأدمن).
 * سطر لكل تنبيه يرسله ChatUnreadMonitorService، ويُغلق (resolved_at) تلقائياً حين تتصفّر
 * متابعة المحادثة: قراءة المعلم أو رده أو حظر المحادثة — راجع Conversation::booted. أعمدة
 * conversations.unread_* تُصفَّر عند القراءة، فهذا الجدول وحده يحفظ التاريخ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_unread_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('provider_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('unread_since');
            $table->unsignedInteger('unread_count');
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->enum('resolution', ['read', 'blocked'])->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_unread_alerts');
    }
};
