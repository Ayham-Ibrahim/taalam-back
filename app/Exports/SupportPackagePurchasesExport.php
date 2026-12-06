<?php

namespace App\Exports;

use App\Exports\Concerns\ArabicSheetStyling;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\SupportPackagePurchase;
use App\Services\InvoicePdfService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/** ورقة الدعم الأكاديمي في ملف "الحجوزات والمدفوعات" — نفس صفوف SupportPackagePurchaseController::finance */
class SupportPackagePurchasesExport implements FromQuery, ShouldAutoSize, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    use ArabicSheetStyling;

    private const STATUS_LABELS = [
        'pending_payment' => 'بانتظار الدفع',
        'confirmed' => 'مؤكد',
        'expired' => 'منتهي',
    ];

    /** أول دفعة لكل طالب — تُحمَّل مرة واحدة للتصدير كله (Payment::firstPaidByStudent) */
    private ?Collection $firstPayments = null;

    public function __construct(private readonly array $filters = []) {}

    public function title(): string
    {
        return 'الدعم الأكاديمي';
    }

    public function query()
    {
        return SupportPackagePurchase::query()
            ->with([
                'student.user:id,name',
                'academicSupporter' => fn ($q) => $q->withTrashed()->with('user:id,name'),
                'supportPackage' => fn ($q) => $q->withTrashed(),
            ])
            ->when(BookingsExport::statusesFor($this->filters['status'] ?? null), fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->activityBetween($this->filters['date_from'] ?? null, $this->filters['date_to'] ?? null)
            ->orderByRaw(Booking::ACTIVITY_DATE_SQL.' desc')
            ->orderByDesc('id');
    }

    public function headings(): array
    {
        return [
            'المرجع',
            'الطالب',
            'الداعم',
            'الباقة',
            'المدفوع',
            'مستحق الداعم',
            'حصة المنصة',
            'العملة',
            'الحالة',
            'تاريخ الحجز',
            'تاريخ الدفع',
            'أول دفعة للطالب',
        ];
    }

    public function map($purchase): array
    {
        return [
            InvoicePdfService::supportPackagePurchaseReference($purchase),
            $purchase->student?->user?->name,
            $purchase->academicSupporter?->user?->name,
            $purchase->supportPackage?->title,
            (float) $purchase->amount,
            $purchase->supporterAmount(),
            (float) $purchase->amount - $purchase->supporterAmount(),
            $purchase->currency,
            self::STATUS_LABELS[$purchase->status] ?? $purchase->status,
            $purchase->created_at?->format('Y-m-d H:i'),
            $purchase->confirmed_at?->format('Y-m-d H:i'),
            $this->firstPaymentLabel($purchase),
        ];
    }

    /** نعم/لا لما دُفع — فارغ لما لم يُدفع بعد */
    private function firstPaymentLabel($purchase): ?string
    {
        if ($purchase->confirmed_at === null) {
            return null;
        }

        $this->firstPayments ??= Payment::firstPaidByStudent();

        return $this->firstPayments->get($purchase->student_id)?->support_package_purchase_id == $purchase->id ? 'نعم' : 'لا';
    }

    protected function totalColumns(): array
    {
        return ['E', 'F', 'G'];
    }
}
