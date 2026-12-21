<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('curriculum_grade_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('curriculum_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('grade'); // 1-12، نفس نطاق grades[] الحالي عالباقة
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->enum('role', ['core', 'elective', 'advanced', 'specialized'])->default('core');
            // slot_key: يربط صفوف البدائل (OR) ببعضها — null يعني مادة مستقلة إجبارية
            $table->string('slot_key', 60)->nullable();
            $table->string('slot_label_ar', 120)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['curriculum_id', 'grade', 'subject_id']);
            $table->index(['curriculum_id', 'grade']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('curriculum_grade_subjects');
    }
};
