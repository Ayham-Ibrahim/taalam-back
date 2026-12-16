<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حذف المعلم لباقة عليها حجوزات (PackageService::delete): لا حذف ناعم (يكسر booking->package)
 * بل تعطيل + teacher_deleted_at، فتختفي من قائمته فقط ويراها الأدمن موسومة "حذفها المعلم".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('teacher_deleted_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('teacher_deleted_at');
        });
    }
};
