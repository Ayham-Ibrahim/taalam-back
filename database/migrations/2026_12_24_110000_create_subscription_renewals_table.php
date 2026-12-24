<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * متابعة تجديد الاشتراكات المنتهية — صف لكل اشتراك انتهى (آخر حلقة مدفوعة في سلسلته)، يُنشأ مع
 * بريد انتهاء الاشتراك. يحمل مرحلة التذكيرات وحالة متابعة الأدمن ونتيجة التجديد — راجع
 * SubscriptionRenewalService. لا تعبئة للاشتراكات القديمة: المتابعة تبدأ من أول اشتراك ينتهي
 * بعد النشر، كي لا يخرج بريد جماعي عن اشتراكات منتهية من زمن.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            // dateTime لا timestamp: عمود timestamp ثانٍ NOT NULL بلا قيمة افتراضية يرفضه MySQL حين
            // explicit_defaults_for_timestamp معطّل (Invalid default value)
            $table->dateTime('ended_at')->index();
            // حجز للطالب أُنشئ من هذه اللحظة يُعدّ تجديداً: لحظة "بقيت جلسة واحدة" إن مرّ بها، وإلا الانتهاء
            $table->dateTime('watch_from');
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('admin_alerted_at')->nullable();
            $table->enum('follow_up_status', ['new', 'contacted', 'will_renew', 'not_interested', 'renewed'])->default('new')->index();
            $table->text('note')->nullable();
            $table->foreignId('followed_up_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('followed_up_at')->nullable();
            $table->foreignId('renewed_booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->timestamp('renewed_at')->nullable();
            // آخر رسالة سبقت التجديد: last_session | ended | reminder | admin_alert — لقياس أثر كل مرحلة
            $table->string('renewed_after', 20)->nullable();
            $table->timestamps();
        });

        DB::table('settings')->insertOrIgnore([
            [
                'key' => 'renewal_reminders_enabled',
                'value' => '1',
                'type' => 'boolean',
                'group' => 'booking',
                'label_ar' => 'تذكيرات تجديد الاشتراك',
                'description' => 'عند تفعيلها: بريد وإشعار للطالب وللمعلم حين تبقى جلسة واحدة، وتذكير للطالب بعد الانتهاء، وتنبيه للإدارة إن لم يجدد. بريد الانتهاء نفسه يُرسَل دائماً',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'renewal_reminder_days',
                'value' => '3',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'تذكير الطالب بالتجديد بعد انتهاء اشتراكه (يوم)',
                'description' => 'تذكير واحد بالبريد والإشعار إن لم يحجز الطالب أي باقة خلال هذه المدة من انتهاء آخر جلسة. صفر: بلا تذكير',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'renewal_admin_alert_days',
                'value' => '7',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'تنبيه الإدارة بعدم تجديد الطالب بعد (يوم)',
                'description' => 'يصل كل الأدمنز إشعار وبريد إن لم يجدد الطالب خلال هذه المدة من انتهاء اشتراكه ولم يُتابَع بعد في صفحة "لم يجدّدوا". صفر: بلا تنبيه',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['renewal_reminders_enabled', 'renewal_reminder_days', 'renewal_admin_alert_days'])->delete();

        Schema::dropIfExists('subscription_renewals');
    }
};
