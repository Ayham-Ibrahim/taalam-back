<?php

namespace App\Http\Controllers\Booking;

use App\Exports\BookingsExport;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\SupportPackagePurchase;
use App\Services\BookingService;
use App\Services\InvoicePdfService;
use App\Services\SupportPackagePurchaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * صفحة "الحجوزات والمدفوعات" (الأدمن والمحاسب): حجوزات الحصص واشتراكات الدعم الأكاديمي بجدول
 * واحد مرتّب بتاريخ الإنشاء، مُرقّم من السيرفر — UNION على (kind, id, created_at) ثم تحميل صفوف
 * الصفحة فقط. نفس فلاتر BookingController::export (الحالة وتاريخ الإنشاء).
 */
class FinanceBookingController extends Controller
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly SupportPackagePurchaseService $purchaseService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('export', Booking::class);
        $this->authorize('viewFinance', SupportPackagePurchase::class);
        $this->bookingService->expireStalePendingTeacherConfirmations();
        $this->bookingService->expireStalePendingPayments();
        $this->purchaseService->expireStalePendingPurchases();

        $request->validate([
            'status' => ['nullable', 'string'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $statuses = BookingsExport::statusesFor($request->input('status'));
        $from = $request->input('date_from');
        $to = $request->input('date_to');

        $bookingRows = Booking::query()
            ->select('id', 'created_at', DB::raw("'booking' as kind"))
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->createdBetween($from, $to)
            ->toBase();

        $supportRows = SupportPackagePurchase::query()
            ->select('id', 'created_at', DB::raw("'support' as kind"))
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->createdBetween($from, $to)
            ->toBase();

        $page = DB::query()
            ->fromSub($bookingRows->unionAll($supportRows), 'rows')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        $ids = collect($page->items())->groupBy('kind')->map(fn ($rows) => $rows->pluck('id'));

        $bookings = Booking::query()
            ->with(['package:id,title', 'teacher:id,user_id', 'teacher.user:id,name', 'student:id,user_id', 'student.user:id,name'])
            ->whereIn('id', $ids->get('booking', []))
            ->get()
            ->keyBy('id');

        $purchases = SupportPackagePurchase::query()
            ->with([
                'student.user:id,name',
                'academicSupporter' => fn ($q) => $q->withTrashed()->with('user:id,name'),
                'supportPackage' => fn ($q) => $q->withTrashed(),
            ])
            ->whereIn('id', $ids->get('support', []))
            ->get()
            ->keyBy('id');

        $page->through(function ($row) use ($bookings, $purchases) {
            if ($row->kind === 'booking') {
                $b = $bookings->get($row->id);

                return [
                    'kind' => 'booking',
                    'id' => $b->id,
                    'reference' => $b->reference,
                    'student_name' => $b->student?->user?->name,
                    'provider_name' => $b->teacher?->user?->name,
                    'package_title' => $b->package?->title,
                    'amount_paid' => round((float) $b->amount_paid, 2),
                    'provider_amount' => round((float) $b->teacher_amount, 2),
                    'platform_amount' => round((float) $b->platform_amount, 2),
                    'status' => $b->status,
                    // حجز أنشأه الأدمن مؤكَّداً فوراً بلا دفع عبر Stripe (BookingService::createManualBooking)
                    'is_manual' => (bool) $b->is_manual,
                    'created_at' => $b->created_at,
                    'confirmed_at' => $b->confirmed_at,
                ];
            }

            $p = $purchases->get($row->id);

            return [
                'kind' => 'support',
                'id' => $p->id,
                'reference' => InvoicePdfService::supportPackagePurchaseReference($p),
                'student_name' => $p->student?->user?->name,
                'provider_name' => $p->academicSupporter?->user?->name,
                'package_title' => $p->supportPackage?->title,
                'amount_paid' => round((float) $p->amount, 2),
                'provider_amount' => round($p->supporterAmount(), 2),
                'platform_amount' => round((float) $p->amount - $p->supporterAmount(), 2),
                'status' => $p->status,
                'is_manual' => false,
                'created_at' => $p->created_at,
                'confirmed_at' => $p->confirmed_at,
            ];
        });

        return $this->paginate($page);
    }
}
