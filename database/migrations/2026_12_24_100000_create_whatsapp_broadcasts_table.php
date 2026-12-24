<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * رسائل واتساب يرسلها الأدمن يدوياً لمجموعة مستخدمين (قالب معتمد + فلاتر المستلمين). نتيجة كل
 * مستلم سطر في notification_logs مربوط بالحملة — نفس مكان مراقبة بقية الإشعارات.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('template', 512);
            $table->string('language', 16);
            // قيم متغيرات القالب {{1}}، {{2}}... بالترتيب — {name} داخلها يُستبدل باسم كل مستلم
            $table->json('parameters')->nullable();
            // الفلاتر كما أرسلها الأدمن — المستلمون يُحسبون منها عند المعالجة
            $table->json('filters');
            $table->enum('status', ['queued', 'processing', 'dispatched', 'failed'])->default('queued');
            $table->unsignedInteger('recipients_count')->default(0);
            // مستخدمون طابقوا الفلاتر بلا رقم واتساب صالح — لم يُرسل لهم
            $table->unsignedInteger('skipped_count')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::table('notification_logs', function (Blueprint $table) {
            $table->foreignId('whatsapp_broadcast_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('whatsapp_broadcast_id');
        });

        Schema::dropIfExists('whatsapp_broadcasts');
    }
};
