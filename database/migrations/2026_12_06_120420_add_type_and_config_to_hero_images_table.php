<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('hero_images', function (Blueprint $table) {
            // 'photo' = السلوك القديم (صورة + غراديانت بس). أنماط أخرى (متلاً
            // 'package_offer') تعرض ويدجت تفاعلي فوق نفس الخلفية، بإعداداته بـconfig.
            $table->string('type')->default('photo')->after('path');
            $table->json('config')->nullable()->after('type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hero_images', function (Blueprint $table) {
            $table->dropColumn(['type', 'config']);
        });
    }
};
