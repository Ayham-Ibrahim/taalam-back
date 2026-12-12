<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * سقف الباقات الحرة لكل معلم — راجع PackageService::assertFlexibleQuota. صفر = لا يستطيع
 * المعلم إنشاء باقة حرة.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'max_flexible_packages_per_teacher',
            'value' => '1',
            'type' => 'integer',
            'group' => 'packages',
            'label_ar' => 'أقصى عدد باقات حرة للمعلم',
            'description' => 'عدد الباقات الحرة (يختار الطالب فيها عدد جلساته) التي يستطيع المعلم إنشاءها — تُحسب المسودات وقيد المراجعة والمعتمدة، لا المرفوضة ولا المؤرشفة. صفر: لا باقات حرة',
            'is_editable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'max_flexible_packages_per_teacher')->delete();
    }
};
