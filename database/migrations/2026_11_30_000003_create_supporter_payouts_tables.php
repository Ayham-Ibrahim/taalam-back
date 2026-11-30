<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كشوف مستحقات الداعمين الأكاديميين — نظير payouts/payout_items للمعلمين: بند لكل اشتراك
 * باقة دعم مؤكَّد. unique على support_package_purchase_id: الاشتراك يُصرف مرة واحدة فقط
 * حتى مع ضغطتي توليد متزامنتين. جدولان جديدان فقط — لا يمس أي بيانات.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supporter_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_supporter_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('purchases_count')->default(0);
            $table->decimal('gross_amount', 10, 2)->default(0);
            $table->decimal('net_amount', 10, 2)->default(0);
            $table->string('currency', 3)->default('AED');
            $table->string('status')->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->string('transfer_reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('supporter_payout_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supporter_payout_id')->constrained()->cascadeOnDelete();
            $table->foreignId('support_package_purchase_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supporter_payout_items');
        Schema::dropIfExists('supporter_payouts');
    }
};
