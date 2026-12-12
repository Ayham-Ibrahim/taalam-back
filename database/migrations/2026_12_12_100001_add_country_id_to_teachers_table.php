<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            // عمود جديد بجانب city النصي القديم — لا يُستبدَل ولا يُحذَف، فتبقى بيانات
            // المعلمين الحاليين كما هي. المعلم يختار دولته من قائمة بدل كتابتها حراً.
            // city يبقى مخزَّناً لكنه لم يعد يُعرَض علناً (راجع PublicTeacherResource).
            $table->foreignId('country_id')->nullable()->after('city')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('country_id');
        });
    }
};
