<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * عمود الخصومات في كشف المعلم لم يكتب فيه أي كود قط (الصافي = الإجمالي دائماً)، فيُحذف.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn('deductions');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->decimal('deductions', 12, 2)->default(0)->after('gross_amount');
        });
    }
};
