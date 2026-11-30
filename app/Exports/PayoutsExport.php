<?php

namespace App\Exports;

use App\Exports\Concerns\ArabicSheetStyling;
use App\Models\Payout;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * أول ميزة تصدير Excel في المشروع (maatwebsite/excel كان يُستخدم للاستيراد
 * فقط سابقاً — StudentsImport/TeachersImport). FromQuery لا FromCollection
 * عمداً كي لا يُحمَّل كل جدول payouts في الذاكرة دفعة واحدة على حساب طويل.
 */
class PayoutsExport implements FromQuery, ShouldAutoSize, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    use ArabicSheetStyling;

    public function __construct(private readonly array $filters = []) {}

    public function query()
    {
        return Payout::query()
            ->with([
                'teacher.user:id,name',
                // المادة تُستنتج من جلسات المستحقات: حجز فردي ← باقته، أو دورة ← مادتها
                'items.session.booking.package.subject:id,name_ar',
                'items.session.course.subject:id,name_ar',
            ])
            ->when(! empty($this->filters['status']), fn ($q) => $q->where('status', $this->filters['status']))
            ->when(! empty($this->filters['teacher_id']), fn ($q) => $q->where('teacher_id', $this->filters['teacher_id']))
            ->when(! empty($this->filters['month']), fn ($q) => $q->overlappingMonth($this->filters['month']))
            ->latest();
    }

    public function title(): string
    {
        return 'مستحقات المعلمين والمراكز';
    }

    public function headings(): array
    {
        return [
            'رقم المستحقات',
            'المعلم',
            'المادة',
            'من',
            'إلى',
            'عدد الجلسات',
            'الإجمالي',
            'الخصومات',
            'الصافي',
            'العملة',
            'الحالة',
            'تاريخ الدفع',
        ];
    }

    public function map($payout): array
    {
        return [
            $payout->id,
            $payout->teacher?->user?->name,
            $this->subjectsOf($payout),
            $payout->period_start->format('Y-m-d'),
            $payout->period_end->format('Y-m-d'),
            $payout->sessions_count,
            (float) $payout->gross_amount,
            (float) $payout->deductions,
            (float) $payout->net_amount,
            $payout->currency,
            $this->statusLabel($payout->status),
            $payout->paid_at?->format('Y-m-d H:i'),
        ];
    }

    /** المواد المميّزة لكل جلسات المستحقات، مفصولة بفاصلة عربية — قد يعطي المعلم أكثر من مادة في فترة واحدة */
    private function subjectsOf($payout): string
    {
        return $payout->items
            ->map(function ($item) {
                $session = $item->session;

                return $session?->booking?->package?->subject?->name_ar ?? $session?->course?->subject?->name_ar;
            })
            ->filter()
            ->unique()
            ->values()
            ->implode('، ');
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'غير مدفوعة',
            'paid' => 'مدفوعة',
            default => $status,
        };
    }

    protected function totalColumns(): array
    {
        return ['F', 'G', 'H', 'I'];
    }
}
