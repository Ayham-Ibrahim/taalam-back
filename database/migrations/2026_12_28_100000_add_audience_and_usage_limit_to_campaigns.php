<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إعدادات الحملة وربط باقاتها بها — إضافة بحتة.
 *
 * campaigns.audience:
 *   new_accounts → يحجز باقاتها من سجّل من رابطها فقط (السلوك السابق، الافتراضي)
 *   everyone     → أي طالب (قديم أو جديد) يفتح الرابط ويحجز
 * campaigns.max_uses_per_user: عدد حجوزات الحساب من باقات هذه الحملة — null = بلا حد.
 *
 * packages.campaign_id: حملة باقة الحملة. الباقات القائمة تبقى بلا حملة (مخفية عن الجميع)
 * حتى يربطها الأدمن يدوياً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->enum('audience', ['new_accounts', 'everyone'])->default('new_accounts')->after('slug');
            $table->unsignedSmallInteger('max_uses_per_user')->nullable()->default(1)->after('audience');
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->foreignId('campaign_id')->nullable()->after('audience')
                ->constrained('campaigns')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('campaign_id');
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['audience', 'max_uses_per_user']);
        });
    }
};
