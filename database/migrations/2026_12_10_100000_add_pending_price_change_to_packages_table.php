<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تعديل سعر باقة معتمدة بانتظار موافقة الأدمن — الباقة تبقى نشطة بسعرها الحالي حتى
 * يعتمد الأدمن السعر الجديد (PackageApprovalService::approvePriceChange). الحجوزات
 * القائمة لا تتأثر أصلاً: مبالغها نسخة وقت الحجز.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('pending_teacher_price', 10, 2)->nullable()->after('platform_revenue');
            $table->timestamp('price_change_requested_at')->nullable()->after('pending_teacher_price');
            $table->text('price_change_rejection_reason')->nullable()->after('price_change_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['pending_teacher_price', 'price_change_requested_at', 'price_change_rejection_reason']);
        });
    }
};
