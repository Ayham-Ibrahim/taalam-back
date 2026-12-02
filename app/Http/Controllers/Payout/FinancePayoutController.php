<?php

namespace App\Http\Controllers\Payout;

use App\Exports\FinancePayoutsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\GeneratePayrollRequest;
use App\Http\Requests\Payout\MarkAllPayoutsPaidRequest;
use App\Models\Payout;
use App\Services\FinancePayoutService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * زر "توليد المستحقات" الموحّد — المعلمون والمراكز، والداعمون، ورواتب الموظفين لشهر واحد
 * (FinancePayoutService). نفس مدخلات توليد الرواتب: month (الحالي افتراضياً) وأسعار صرفه.
 */
class FinancePayoutController extends Controller
{
    public function __construct(private readonly FinancePayoutService $service) {}

    public function generate(GeneratePayrollRequest $request)
    {
        $result = $this->service->generateAll(
            $request->validated('month'),
            array_filter($request->validated('rates') ?? []),
            $request->user(),
        );

        $total = $result['teachers'] + $result['supporters'] + $result['employees'];

        return $this->success(
            $result,
            $total > 0
                ? "تم توليد {$result['teachers']} كشف للمعلمين، و{$result['supporters']} للداعمين، و{$result['employees']} كشف راتب لشهر {$result['month']}"
                : 'لا توجد مستحقات جديدة لتوليدها',
            $total > 0 ? 201 : 200,
        );
    }

    /** زر "تحديد الكل كمدفوع": تبويب واحد أو الثلاثة (scope) بفلتر الشهر — FinancePayoutService::markAllPaid */
    public function markAllPaid(MarkAllPayoutsPaidRequest $request)
    {
        $result = $this->service->markAllPaid(
            $request->validated('scope'),
            $request->validated('month'),
            $request->user(),
        );

        $total = $result['teachers'] + $result['supporters'] + $result['employees'];

        return $this->success(
            $result,
            $total > 0 ? "تم تحديد {$total} كشف كمدفوع" : 'لا توجد كشوف غير مدفوعة بهذا الفلتر',
        );
    }

    /** التصدير الشامل: ملف بثلاث أوراق (المعلمون، الداعمون، الرواتب) بفلاتر الصفحة المشتركة */
    public function export(Request $request)
    {
        // export على Payout = isFinance — نفس صلاحية تصدير الداعمين والرواتب
        $this->authorize('export', Payout::class);

        $request->validate([
            'status' => ['nullable', 'in:pending,paid'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        return Excel::download(new FinancePayoutsExport($request->only(['status', 'month'])), 'finance-payouts.xlsx');
    }
}
