<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * البونص والخصم يُدخلان بالدرهم من الآن لكل الموظفين، أياً كانت عملة راتبهم. عملة كل بند تُحفظ معه:
 * البنود السابقة كانت بعملة راتب الموظف — تُعبَّأ بها كي لا تتغير قيمتها ولا كشوفها.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_adjustments', function (Blueprint $table) {
            $table->char('currency', 3)->default('AED')->after('amount');
        });

        DB::table('employee_adjustments')->update([
            'currency' => DB::raw('(SELECT employees.currency FROM employees WHERE employees.id = employee_adjustments.employee_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('employee_adjustments', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
