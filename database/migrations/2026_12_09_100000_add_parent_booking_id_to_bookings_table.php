<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تمديد الاشتراك (جلسات إضافية على باقة فردية) = حجز مستقل في نفس الجدول مربوط
 * بالحجز الأصلي. سعره بنسبة ما دُفع فعلاً للجلسة الواحدة في الأصلي، فحصة المعلم
 * للجلسة (teacher_amount / sessions_total) هي نفسها — المستحقات تعمل بلا أي تعديل.
 * فارغ = حجز أصلي (اشتراك جديد).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('parent_booking_id')->nullable()->after('package_id')
                ->constrained('bookings')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_booking_id');
        });
    }
};
