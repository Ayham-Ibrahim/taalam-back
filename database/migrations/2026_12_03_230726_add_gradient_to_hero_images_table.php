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
            // 3 ألوان hex محسوبة وقت الرفع (لا وقت العرض بالصفحة الرئيسية) — راجع
            // FileStorage::extractGradientColors. يتجنّب تحليل ألوان الصورة عبر
            // canvas بالمتصفح العام، الذي يفشل لصور من مصدر مختلف (CORS).
            $table->json('gradient')->nullable()->after('path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hero_images', function (Blueprint $table) {
            $table->dropColumn('gradient');
        });
    }
};
