<?php

namespace App\Http\Controllers\SupporterPayout;

use App\Exports\SupporterPayoutsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\SupporterPayout\MarkSupporterPayoutPaidRequest;
use App\Http\Resources\SupporterPayout\SupporterPayoutDetailResource;
use App\Http\Resources\SupporterPayout\SupporterPayoutResource;
use App\Models\SupporterPayout;
use App\Services\InvoicePdfService;
use App\Services\SupporterPayoutService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/** كشوف مستحقات الداعمين الأكاديميين (تبويب الدعم الأكاديمي في صفحة المستحقات المالية) — نظير PayoutController */
class SupporterPayoutController extends Controller
{
    public function __construct(
        private readonly SupporterPayoutService $service,
        private readonly InvoicePdfService $invoicePdfService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', SupporterPayout::class);

        $request->validate($this->filterRules());

        $payouts = SupporterPayout::query()
            ->with('supporter.user:id,name')
            ->filter($request->only(['status', 'month', 'academic_supporter_id']))
            ->latest()
            ->latest('id')
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($payouts->through(fn (SupporterPayout $payout) => new SupporterPayoutResource($payout)));
    }

    public function show(SupporterPayout $supporterPayout)
    {
        $this->authorize('view', $supporterPayout);

        $supporterPayout->load([
            'supporter.user:id,name',
            'items.purchase.student.user:id,name',
            'items.purchase.supportPackage' => fn ($q) => $q->withTrashed(),
        ]);

        return $this->success(new SupporterPayoutDetailResource($supporterPayout));
    }

    public function downloadInvoice(SupporterPayout $supporterPayout)
    {
        $this->authorize('view', $supporterPayout);

        return $this->pdfDownload(
            $this->invoicePdfService->forSupporterPayout($supporterPayout),
            "supporter-payout-{$supporterPayout->id}.pdf",
        );
    }

    public function export(Request $request)
    {
        $this->authorize('export', SupporterPayout::class);

        $request->validate($this->filterRules());

        return Excel::download(
            new SupporterPayoutsExport($request->only(['status', 'month', 'academic_supporter_id'])),
            'supporter-payouts.xlsx',
        );
    }

    public function markPaid(MarkSupporterPayoutPaidRequest $request, SupporterPayout $supporterPayout)
    {
        $payout = $this->service->markPaid($supporterPayout, $request->validated('transfer_reference'));

        return $this->success(new SupporterPayoutResource($payout->load('supporter.user:id,name')), 'تم تحويل المستحقات');
    }

    private function filterRules(): array
    {
        return [
            'status' => ['nullable', 'in:pending,paid'],
            'month' => ['nullable', 'date_format:Y-m'],
            'academic_supporter_id' => ['nullable', 'integer'],
        ];
    }
}
