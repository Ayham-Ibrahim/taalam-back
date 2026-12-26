<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use App\Models\SubscriptionRenewal;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * صفحة "لم يجدّدوا" كملف Excel — نفس الصفوف بفلاترها (SubscriptionRenewalController::export).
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

    private const RENEWED_AFTER_LABELS = [
        SubscriptionRenewal::AFTER_LAST_SESSION => 'قبل الانتهاء',
        SubscriptionRenewal::AFTER_ENDED => 'بعد بريد الانتهاء',
        SubscriptionRenewal::AFTER_REMINDER => 'بعد التذكير',
        SubscriptionRenewal::AFTER_ADMIN_ALERT => 'بعد تنبيه الإدارة',
    ];

    /**
     * @param  Collection<int, SubscriptionRenewal>  $renewals  مع student.user وteacher.user وpackage وfollowedUpBy
     */
    public function __construct(private readonly Collection $renewals) {}

    public function sheets(): array
    {
        return [new ReportSheet('لم يجدّدوا', [
            'الطالب',
            'البريد',
            'الهاتف',
            'المعلم',
            'الباقة',
            'انتهى في',
            'أيام منذ الانتهاء',
            'المتابعة',
            'ملاحظة',
            'تابعه',
            'تاريخ المتابعة',
            'تذكير الطالب',
            'تنبيه الإدارة',
            'جدّد في',
            'جدّد بعد',
        ], $this->renewals->map(fn (SubscriptionRenewal $renewal) => [
            $renewal->student?->user?->name,
            $renewal->student?->user?->email,
            $renewal->student?->user?->phone ?: $renewal->student?->guardian_phone,
            $renewal->teacher?->user?->name,
            $renewal->package?->title,
            $renewal->ended_at->format('Y-m-d H:i'),
            (int) $renewal->ended_at->diffInDays(now()),
            self::STATUS_LABELS[$renewal->follow_up_status] ?? $renewal->follow_up_status,
            $renewal->note,
            $renewal->followedUpBy?->name,
            $renewal->followed_up_at?->format('Y-m-d H:i'),
            $renewal->reminder_sent_at?->format('Y-m-d H:i'),
            $renewal->admin_alerted_at?->format('Y-m-d H:i'),
            $renewal->renewed_at?->format('Y-m-d H:i'),
            self::RENEWED_AFTER_LABELS[$renewal->renewed_after] ?? null,
        ])->all(), ['الإجمالي', $this->renewals->count(), '', '', '', '', '', '', '', '', '', '', '', '', ''])];
    }
}
