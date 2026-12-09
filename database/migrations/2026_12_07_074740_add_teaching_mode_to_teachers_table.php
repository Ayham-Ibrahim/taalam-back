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
        Schema::table('teachers', function (Blueprint $table) {
            // بلا قيمة = اونلاين افتراضياً بالعرض (راجع PublicTeacherResource/الفرونت)، لا
            // قيمة ديفولت بالقاعدة نفسها كي نفرّق لاحقاً بين "لم يُحدَّد" و"online صراحة"
            $table->enum('teaching_mode', ['online', 'onsite', 'both'])->nullable()->after('teaching_methods');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropColumn('teaching_mode');
        });
    }
};
