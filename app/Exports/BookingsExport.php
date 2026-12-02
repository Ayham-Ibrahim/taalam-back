<?php

namespace App\Exports;

use App\Exports\Concerns\ArabicSheetStyling;
use App\Models\Booking;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/** صفحة "الحجوزات والمدفوعات" (الأدمن/المحاسب) كما هي بنفس فلتر الحالة والتاريخ — بلا ترقيم صفحات */
class BookingsExport implements FromQuery, ShouldAutoSize, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    use ArabicSheetStyling;

    public const STATUS_LABELS = [
        'pending_teacher_confirmation' => 'بانتظار موافقة المعلم',
        'pending_payment' => 'بانتظار الدفع',
        'confirmed' => 'مؤكد',
        'active' => 'نشط',
        'completed' => 'مكتمل',
        'cancelled' => 'ملغى',
        'expired' => 'منتهي',
    ];

    /** قيم فلتر تجمع أكثر من حالة — "paid" = كل ما دُفع فعلاً (مؤكد + مكتمل) */
    public const STATUS_GROUPS = [
        'paid' => ['confirmed', 'completed'],
    ];

    /** حالات قيمة فلتر الحالة (مفردة أو مجموعة) — null بلا فلتر */
    public static function statusesFor(?string $status): ?array
    {
        return filled($status) ? (self::STATUS_GROUPS[$status] ?? [$status]) : null;
    }

    public function __construct(private readonly array $filters = []) {}

    public function title(): string
    {
        return 'الحصص';
    }

    public function query()
    {
        return Booking::query()
            ->with([
                'package:id,title',
                'teacher:id,user_id',
                'teacher.user:id,name',
                'student:id,user_id',
                'student.user:id,name',
            ])
            ->when(self::statusesFor($this->filters['status'] ?? null), fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->createdBetween($this->filters['date_from'] ?? null, $this->filters['date_to'] ?? null)
            ->latest();
    }

    public function headings(): array
    {
        return [
            'المرجع',
            'الطالب',
            'المعلم',
            'الباقة',
            'المدفوع',
            'صافي المعلم',
            'حصة المنصة',
            'العملة',
            'الجلسات',
            'المستخدمة',
            'الحالة',
            'تاريخ الحجز',
            'تاريخ الدفع',
            'طريقة الدفع',
        ];
    }

    public function map($booking): array
    {
        return [
            $booking->reference,
            $booking->student?->user?->name,
            $booking->teacher?->user?->name,
            $booking->package?->title,
            (float) $booking->amount_paid,
            (float) $booking->teacher_amount,
            (float) $booking->platform_amount,
            $booking->currency,
            $booking->sessions_total,
            $booking->sessions_used,
            self::STATUS_LABELS[$booking->status] ?? $booking->status,
            $booking->created_at?->format('Y-m-d H:i'),
            $booking->confirmed_at?->format('Y-m-d H:i'),
            // الحجز اليدوي مؤكَّد فوراً من الأدمن بلا دفع عبر الموقع (BookingService::createManualBooking)
            match (true) {
                (bool) $booking->is_manual => 'يدوي من الأدمن',
                $booking->confirmed_at !== null => 'إلكتروني',
                default => null,
            },
        ];
    }

    protected function totalColumns(): array
    {
        return ['E', 'F', 'G'];
    }
}
