<?php

namespace App\Http\Controllers\SupportPackagePurchase;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupportPackagePurchase\PurchaseSupportPackageRequest;
use App\Models\SupportPackage;
use App\Models\SupportPackagePurchase;
use App\Services\InvoicePdfService;
use App\Services\PaymentService;
use App\Services\SupportPackagePurchaseService;
use Illuminate\Http\Request;
use RuntimeException;

class SupportPackagePurchaseController extends Controller
{
    public function __construct(
        private readonly SupportPackagePurchaseService $purchaseService,
        private readonly PaymentService $paymentService,
        private readonly InvoicePdfService $invoicePdfService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', SupportPackagePurchase::class);
        $this->purchaseService->expireStalePendingPurchases();

        $user = $request->user();

        $purchases = SupportPackagePurchase::query()
            ->with(['student.user:id,name,avatar_path', 'supportPackage:id,title,tier', 'supportPackage.subjects:id,name_ar', 'academicSupporter.user:id,name'])
            ->when(! $user->isAdmin() && $user->loadMissing('academicSupporter')->academicSupporter, fn ($q) => $q->where('academic_supporter_id', $user->academicSupporter->id))
            ->when(! $user->isAdmin() && $user->loadMissing('student')->student, fn ($q) => $q->where('student_id', $user->student->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest()
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($purchases);
    }

    /**
     * اشتراكات الدعم الأكاديمي لصفحة "الحجوزات والمدفوعات" (الأدمن والمحاسب) بنفس شكل صفوف
     * الحجوزات وفلاترها (الحالة وتاريخ الإنشاء)، لتُعرض معها بجدول واحد.
     */
    public function finance(Request $request)
    {
        $this->authorize('viewFinance', SupportPackagePurchase::class);
        $this->purchaseService->expireStalePendingPurchases();

        $request->validate([
            'status' => ['nullable', 'string'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $purchases = SupportPackagePurchase::query()
            ->with([
                'student.user:id,name',
                'academicSupporter' => fn ($q) => $q->withTrashed()->with('user:id,name'),
                'supportPackage' => fn ($q) => $q->withTrashed(),
            ])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->createdBetween($request->input('date_from'), $request->input('date_to'))
            ->latest()
            ->paginate($request->integer('per_page', 20))
            ->through(fn (SupportPackagePurchase $purchase) => [
                'id' => $purchase->id,
                'reference' => InvoicePdfService::supportPackagePurchaseReference($purchase),
                'student_name' => $purchase->student?->user?->name,
                'supporter_name' => $purchase->academicSupporter?->user?->name,
                'package_title' => $purchase->supportPackage?->title,
                'amount_paid' => round((float) $purchase->amount, 2),
                'supporter_amount' => round($purchase->supporterAmount(), 2),
                'platform_amount' => round((float) $purchase->amount - $purchase->supporterAmount(), 2),
                'currency' => $purchase->currency,
                'status' => $purchase->status,
                'created_at' => $purchase->created_at,
                'confirmed_at' => $purchase->confirmed_at,
            ]);

        return $this->paginate($purchases);
    }

    public function show(Request $request, SupportPackagePurchase $supportPackagePurchase)
    {
        $this->authorize('view', $supportPackagePurchase);
        $this->purchaseService->expireStalePendingPurchases();
        $supportPackagePurchase->refresh();

        $supportPackagePurchase->load(['supportPackage.subjects:id,name_ar', 'academicSupporter.user:id,name']);

        return $this->success($supportPackagePurchase);
    }

    public function store(PurchaseSupportPackageRequest $request, SupportPackage $supportPackage)
    {
        $this->authorize('create', SupportPackagePurchase::class);
        // لازم قبل initiate() مباشرة: assertNoOpenPurchase بداخلها كانت سترفض محاولة
        // إعادة الشراء لو بقي شراء سابق مهجور pending_payment بلا هذا التنظيف أولاً
        $this->purchaseService->expireStalePendingPurchases();

        $student = $request->user()->loadMissing('student')->student;

        $purchase = $this->purchaseService->initiate($student, $supportPackage, $request->validated('coupon_code'));
        $checkoutUrl = $this->paymentService->createCheckoutSessionForSupportPackagePurchase($purchase);

        return $this->success([
            'purchase' => $purchase,
            'checkout_url' => $checkoutUrl,
        ], 'تم إنشاء طلب الاشتراك، أكمل الدفع لتأكيده', 201);
    }

    /** إعادة محاولة الدفع لاشتراك ما زال بانتظار الدفع. */
    public function checkout(Request $request, SupportPackagePurchase $supportPackagePurchase)
    {
        $this->authorize('view', $supportPackagePurchase);

        if ($supportPackagePurchase->status !== 'pending_payment') {
            return $this->error('هذا الاشتراك ليس بانتظار الدفع', 422);
        }

        $checkoutUrl = $this->paymentService->createCheckoutSessionForSupportPackagePurchase($supportPackagePurchase);

        return $this->success(['checkout_url' => $checkoutUrl]);
    }

    public function downloadInvoice(Request $request, SupportPackagePurchase $supportPackagePurchase)
    {
        $this->authorize('view', $supportPackagePurchase);

        try {
            $pdf = $this->invoicePdfService->forSupportPackagePurchase($supportPackagePurchase);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $reference = InvoicePdfService::supportPackagePurchaseReference($supportPackagePurchase);

        return $this->pdfDownload($pdf, "invoice-{$reference}.pdf");
    }
}
