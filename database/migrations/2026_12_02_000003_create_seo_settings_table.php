<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نص السيو (عنوان/وصف/صورة مشاركة/فهرسة) لكل صفحة ثابتة في الموقع، قابل للتعديل
 * من الأدمن. page_key لا تُقيَّد بقيم محددة هنا كي تُضاف صفحات جديدة من الفرونت
 * دون أي تعديل على قاعدة البيانات لاحقاً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_settings', function (Blueprint $table) {
            $table->id();
            $table->string('page_key')->unique();
            $table->string('title', 200)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('og_image')->nullable();
            $table->boolean('noindex')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_settings');
    }
};
