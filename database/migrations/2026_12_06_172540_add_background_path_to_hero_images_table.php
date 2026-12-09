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
            // صورة خلفية ثانية اختيارية — حالياً نمط "عرض خاص" فقط: path تبقى
            // صورة الباقة (الثمبنيل داخل البطاقة)، وbackground_path صورة اللوحة
            // كاملة خلف البطاقة (لو فاضية، تُعرض الخلفية بالغراديانت المستخرَج
            // من path كما كان الحال قبل إضافة هذا العمود).
            $table->string('background_path')->nullable()->after('path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hero_images', function (Blueprint $table) {
            $table->dropColumn('background_path');
        });
    }
};
