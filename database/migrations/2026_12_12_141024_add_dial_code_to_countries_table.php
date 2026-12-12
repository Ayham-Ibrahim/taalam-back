<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** رمز النداء الدولي لكل دولة عربية موجودة أصلاً — يُستخدَم بحقل إدخال رقم الهاتف (رمز الدولة + الرقم) */
    private const DIAL_CODES = [
        'AE' => '+971', 'SA' => '+966', 'KW' => '+965', 'QA' => '+974', 'BH' => '+973', 'OM' => '+968',
        'JO' => '+962', 'SY' => '+963', 'EG' => '+20', 'LB' => '+961', 'IQ' => '+964', 'PS' => '+970',
        'YE' => '+967', 'LY' => '+218', 'TN' => '+216', 'DZ' => '+213', 'MA' => '+212', 'SD' => '+249',
        'SO' => '+252', 'DJ' => '+253', 'KM' => '+269', 'MR' => '+222',
    ];

    public function up(): void
    {
        Schema::table('countries', function (Blueprint $table) {
            $table->string('dial_code', 10)->nullable()->after('code');
        });

        foreach (self::DIAL_CODES as $code => $dialCode) {
            DB::table('countries')->where('code', $code)->update(['dial_code' => $dialCode]);
        }
    }

    public function down(): void
    {
        Schema::table('countries', function (Blueprint $table) {
            $table->dropColumn('dial_code');
        });
    }
};
