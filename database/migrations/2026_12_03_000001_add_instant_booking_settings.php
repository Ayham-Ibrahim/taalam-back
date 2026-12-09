<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * قواعد الحجز الفوري بلا موافقة المعلم (PackageAvailabilityService، BookingService) — الكود يستخدم
 * نفس القيم افتراضياً إن غابت، وهذه الصفوف تُظهرها في صفحة الإعدادات ليعدّلها الأدمن.
 */
return new class extends Migration
{
    private const KEYS = [
        'booking_slot_step_minutes',
        'booking_min_notice_hours',
        'booking_max_advance_days',
        'max_pending_payment_bookings',
    ];

    public function up(): void
    {
        $rows = [
            [
                'key' => 'booking_slot_step_minutes',
                'value' => '30',
                'label_ar' => 'خطوة أوقات البداية ضمن نطاق الباقة (دقيقة)',
                'description' => 'المعلم يحدد نطاقاً (مثلاً 10:00–13:00) فيختار الطالب بداية الجلسة كل هذه المدة من بدايته',
            ],
            [
                'key' => 'booking_min_notice_hours',
                'value' => '3',
                'label_ar' => 'أقل مدة بين الحجز وموعد الجلسة (ساعة)',
                'description' => 'الحجز فوري بلا موافقة المعلم — هذه المهلة تمنحه وقتاً للتحضير',
            ],
            [
                'key' => 'booking_max_advance_days',
                'value' => '90',
                'label_ar' => 'أبعد موعد يمكن حجزه مقدماً (يوم)',
                'description' => null,
            ],
            [
                'key' => 'max_pending_payment_bookings',
                'value' => '3',
                'label_ar' => 'أقصى عدد حجوزات غير مدفوعة للطالب في نفس الوقت',
                'description' => 'كل حجز غير مدفوع يحجز مواعيد المعلم طوال مهلة الدفع',
            ],
        ];

        foreach ($rows as $row) {
            DB::table('settings')->insertOrIgnore(array_merge($row, [
                'type' => 'integer',
                'group' => 'booking',
                'is_editable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', self::KEYS)->delete();
    }
};
