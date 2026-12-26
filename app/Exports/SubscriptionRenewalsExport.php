<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use App\Models\SubscriptionRenewal;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * صفحة "لم يجدّدوا" كملف Excel — صف لكل طالب بنفس الفلاتر (RenewalFollowUpListService::students).
 */
class SubscriptionRenewalsExport implements WithMultipleSheets
{
    private const STATUS_LABELS = [
        SubscriptionRenewal::STATUS_NEW => 'جديد',
        SubscriptionRenewal::STATUS_CONTACTED => 'تم الاتصال',
        SubscriptionRenewal::STATUS_WILL_RENEW => 'سيجدد',
        SubscriptionRenewal::STATUS_NOT_INTERESTED => 'لا يرغب',
        SubscriptionRenewal::STATUS_RENEWED => 'جدّد',
    ];

    /**
     * @param  Collection<int, array>  $students
     */
    public function __construct(private readonly Collection $students) {}

    public function sheets(): array
    {
        return [new ReportSheet('لم يجدّدوا', [
            'الطالب',
            'البريد',
            'الهاتف',
            'المواد المنتهية',
            'لم يجدّد',
            'جدّد',
            'اشتراك جارٍ',
            'آخر انتهاء',
            'أيام منذ الانتهاء',
            'المتابعة',
            'ملاحظة',
            'تابعه',
            'تاريخ المتابعة',
        ], $this->students->map(fn (array $student) => [
            $student['student']['name'],
            $student['student']['email'],
            $student['student']['phone'],
            collect($student['subjects'])->map(fn (array $subject) => $this->subjectLine($subject))->implode("\n"),
            collect($student['subjects'])->where('renewed', false)->count(),
            collect($student['subjects'])->where('renewed', true)->count(),
            collect($student['active_subscriptions'])
                ->map(fn (array $booking) => implode(' — ', array_filter([$booking['subject'] ?? $booking['package'], $booking['teacher']])))
                ->implode("\n") ?: 'لا يوجد',
            $student['ended_at']->format('Y-m-d H:i'),
            $student['days_since_ended'],
            self::STATUS_LABELS[$student['follow_up_status']] ?? $student['follow_up_status'],
            $student['note'],
            $student['followed_up_by'],
            $student['followed_up_at']?->format('Y-m-d H:i'),
        ])->all(), ['الإجمالي', $this->students->count(), '', '', '', '', '', '', '', '', '', '', ''])];
    }

    private function subjectLine(array $subject): string
    {
        $name = implode(' — ', array_filter([$subject['subject'] ?? $subject['package'], $subject['teacher']]));

        return "{$name} (انتهى {$subject['ended_at']->format('Y-m-d')}): ".($subject['renewed'] ? 'جدّد' : 'لم يجدّد');
    }
}
