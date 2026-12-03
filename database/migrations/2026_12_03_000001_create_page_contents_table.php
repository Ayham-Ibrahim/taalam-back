<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نصوص صفحات ثابتة (الرئيسية حالياً) قابلة للتعديل من الأدمن — خريطة مفاتيح
 * مسطّحة حرة (راجع src/lib/pageContentFields.js بالفرونت للقائمة المُهيكَلة)
 * بدل أعمدة ثابتة، لأن أقسام كل صفحة غير متجانسة الشكل (Hero بأربعة حقول،
 * بطاقات متكررة بحقلين لكل بطاقة...) خلافاً لـlegal_pages ذات الشكل الموحَّد.
 * الصفحة التي لم تُعدَّل بعد لا صف لها أصلاً — الفرونت يعتمد عندها على نصّه
 * الافتراضي المبرمَج (نفس فلسفة seo_settings بالضبط).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_contents', function (Blueprint $table) {
            $table->id();
            $table->string('page_key')->unique(); // 'home' مبدئياً
            $table->json('content'); // { "hero.title1": "...", "educationTypes.items.school.title": "...", ... }
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_contents');
    }
};
