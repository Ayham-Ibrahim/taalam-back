<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class PackageSchedule extends Model
{
    protected $fillable = ['package_id', 'date', 'day_of_week', 'start_time', 'end_time'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }

    /** نطاق: start_time–end_time، والطالب يبدأ في أي خطوة منه (booking_slot_step_minutes) */
    public const SLOT_RANGE = 'range';

    /** ساعة محددة: start_time بالضبط، بلا end_time */
    public const SLOT_FIXED = 'fixed';

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * نوع الوقت المتاح في صفوف الباقة الفردية/الحملة (بلا date). null = صف يوم فقط
     * (الباقات الفردية القديمة: الساعات من ساعات توفّر المعلم العامة) أو صف جماعي بتاريخ.
     */
    public function slotType(): ?string
    {
        if ($this->date || ! $this->start_time) {
            return null;
        }

        return $this->end_time ? self::SLOT_RANGE : self::SLOT_FIXED;
    }

    /**
     * لحظة بداية هذا الموعد الفعلية بتوقيت النظام — date/start_time أُدخلا بمنطقة
     * المعلم وقت إنشاء الباقة (Package::schedule_timezone)، لا UTC ساذجة ولا منطقة
     * من يعرضها. null لمواعيد الباقات الفردية (يوم أسبوع فقط بلا تاريخ/وقت).
     */
    public function startsAt(?string $timezone): ?Carbon
    {
        if (! $this->date || ! $this->start_time) {
            return null;
        }

        // date كائن Carbon (date cast) — toDateString() ضروري، وإلا Carbon::parse يتجاهل $timezone
        return Carbon::parse($this->date->toDateString(), $timezone ?? 'UTC')
            ->setTimeFromTimeString((string) $this->start_time)
            ->setTimezone(config('app.timezone'));
    }
}
