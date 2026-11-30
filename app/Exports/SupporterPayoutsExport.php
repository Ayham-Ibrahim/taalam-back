<?php

namespace App\Exports;

use App\Exports\Concerns\ArabicSheetStyling;
use App\Models\SupporterPayout;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/** كشوف مستحقات الداعمين — نظير PayoutsExport بنفس الفلاتر (SupporterPayout::scopeFilter) */
class SupporterPayoutsExport implements FromQuery, ShouldAutoSize, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    use ArabicSheetStyling;

    public function __construct(private readonly array $filters = []) {}

    public function query()
    {
        return SupporterPayout::query()
            ->with('supporter.user:id,name')
            ->filter($this->filters)
            ->latest();
    }

    public function title(): string
    {
        return 'مستحقات الداعمين';
    }

    public function headings(): array
    {
        return [
            'رقم الكشف',
            'الداعم',
            'من',
            'إلى',
            'عدد الاشتراكات',
            'المستحق',
            'العملة',
            'الحالة',
            'تاريخ الدفع',
            'مرجع التحويل',
        ];
    }

    public function map($payout): array
    {
        return [
            $payout->id,
            $payout->supporter?->user?->name,
            $payout->period_start->format('Y-m-d'),
            $payout->period_end->format('Y-m-d'),
            $payout->purchases_count,
            (float) $payout->net_amount,
            $payout->currency,
            $payout->isPaid() ? 'مدفوعة' : 'غير مدفوعة',
            $payout->paid_at?->format('Y-m-d H:i'),
            $payout->transfer_reference,
        ];
    }

    protected function totalColumns(): array
    {
        return ['E', 'F'];
    }
}
