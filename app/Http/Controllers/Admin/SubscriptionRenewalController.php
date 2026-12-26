<?php

namespace App\Http\Controllers\Admin;

use App\Exports\SubscriptionRenewalsExport;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Student;
use App\Models\SubscriptionRenewal;
use App\Services\RenewalFollowUpListService;
use App\Traits\LogsAuditEvents;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * صفحة "لم يجدّدوا" للأدمن: صف لكل طالب بمواده المنتهية وهل جدّد كل مادة واشتراكاته الجارية —
 * قائمة عمل يومية للتواصل (RenewalFollowUpListService). حالة المتابعة والملاحظة للطالب، وتُحفظ
 * على صفوف مواده غير المجدَّدة فتبقى "لا يرغب" توقف تذكيراتها كما كانت. نفس بوابة تفويض
 * ChatUnreadAlertController (Setting::viewAny = صفحات مراقبة للأدمن).
 */
class SubscriptionRenewalController extends Controller
{
    use LogsAuditEvents;

    public function __construct(private readonly RenewalFollowUpListService $list) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $filters = $request->validate($this->listRules() + [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $students = $this->list->students($filters);
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        return $this->paginate(new LengthAwarePaginator(
            $students->forPage($page, $perPage)->map(fn (array $student) => $this->present($student))->values(),
            $students->count(),
            $perPage,
            $page,
        ));
    }

    /** نفس القائمة بفلاترها كلها (بلا ترقيم صفحات) كملف Excel */
    public function export(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $filters = $request->validate($this->listRules());

        return Excel::download(new SubscriptionRenewalsExport($this->list->students($filters)), 'subscription-renewals.xlsx');
    }

    /** نسبة التجديد حسب المادة للاشتراكات المنتهية في الفترة، وأي رسالة سبقت كل تجديد */
    public function stats(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        return $this->success($this->list->stats($request->validate($this->filterRules())));
    }

    /** حالة المتابعة والملاحظة للطالب — على كل صفوف مواده التي لم يجدّدها */
    public function updateStudent(Request $request, Student $student)
    {
        $this->authorize('viewAny', Setting::class);

        $data = $request->validate([
            'follow_up_status' => ['sometimes', Rule::in(SubscriptionRenewal::MANUAL_STATUSES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $ids = $this->list->openRenewalIds($student->id);

        if ($ids === []) {
            throw ValidationException::withMessages([
                'follow_up_status' => ['الطالب جدّد كل مواده — لا تتغير حالة المتابعة'],
            ]);
        }

        foreach (SubscriptionRenewal::whereKey($ids)->get() as $renewal) {
            $old = $renewal->only(['follow_up_status', 'note']);

            $renewal->update($data + [
                'followed_up_by' => $request->user()->id,
                'followed_up_at' => now(),
            ]);

            $this->audit('subscription_renewal.updated', $renewal, $old, $renewal->only(['follow_up_status', 'note']), null, $request->user()->id);
        }

        return $this->success($this->present($this->list->students(['student_id' => $student->id])->first()));
    }

    private function filterRules(): array
    {
        return [
            'teacher_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ];
    }

    private function listRules(): array
    {
        return $this->filterRules() + [
            'status' => ['nullable', Rule::in(['pending', ...SubscriptionRenewal::MANUAL_STATUSES, SubscriptionRenewal::STATUS_RENEWED])],
            'active' => ['nullable', Rule::in(['with', 'without'])],
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function present(array $student): array
    {
        return collect($student)->except(['open_renewal_ids', 'all_subscriptions'])->all();
    }
}
