<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * السعر قبل التخفيض لباقة الحملة — عرض فقط (يظهر مشطوباً بجانب سعرها)، لا يدخل أي حساب.
 * null = بلا سعر قديم معروض.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('original_price', 10, 2)->nullable()->after('student_price');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('original_price');
        });
    }
};
