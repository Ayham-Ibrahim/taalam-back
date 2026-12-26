<?php

namespace App\Http\Controllers\Admin;

use App\Exports\SubscriptionRenewalsExport;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SubscriptionRenewal;
use App\Traits\LogsAuditEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * صفحة "لم يجدّدوا" للأدمن: كل اشتراك انتهى مع حالة متابعته — قائمة عمل يومية للتواصل مع الطلاب،
 * و"لا يرغب" توقف تذكيراته. renewed تُضبط تلقائياً (SubscriptionRenewalService). نفس بوابة تفويض
 * ChatUnreadAlertController (Setting::viewAny = صفحات مراقبة للأدمن).
 */
class SubscriptionRenewalController extends Controller
{
    use LogsAuditEvents;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $request->validate($this->listRules() + [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $renewals = $this->listed($request)->paginate($request->integer('per_page', 20));

        return $this->paginate($renewals->through(fn (SubscriptionRenewal $renewal) => $this->present($renewal)));
    }

    /** نفس القائمة بفلاترها كلها (بلا ترقيم صفحات) كملف Excel */
    public function export(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $request->validate($this->listRules());

        return Excel::download(new SubscriptionRenewalsExport($this->listed($request)->get()), 'subscription-renewals.xlsx');
    }

    /** نسبة التجديد للاشتراكات المنتهية في الفترة، وأي رسالة سبقت كل تجديد */
    public function stats(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $request->validate($this->filterRules());

        $rows = $this->filtered($request)
            ->selectRaw('follow_up_status, renewed_after, COUNT(*) as total')
            ->groupBy('follow_up_status', 'renewed_after')
            ->get();

        $total = (int) $rows->sum('total');
        $renewed = (int) $rows->where('follow_up_status', SubscriptionRenewal::STATUS_RENEWED)->sum('total');

        return $this->success([
            'total' => $total,
            'renewed' => $renewed,
            'renewal_rate' => $total > 0 ? round($renewed / $total * 100, 1) : 0,
            'pending' => (int) $rows->whereNotIn('follow_up_status', [SubscriptionRenewal::STATUS_RENEWED, SubscriptionRenewal::STATUS_NOT_INTERESTED])->sum('total'),
            'not_interested' => (int) $rows->where('follow_up_status', SubscriptionRenewal::STATUS_NOT_INTERESTED)->sum('total'),
            'renewed_after' => collect([
                SubscriptionRenewal::AFTER_LAST_SESSION,
                SubscriptionRenewal::AFTER_ENDED,
                SubscriptionRenewal::AFTER_REMINDER,
                SubscriptionRenewal::AFTER_ADMIN_ALERT,
            ])->mapWithKeys(fn ($stage) => [$stage => (int) $rows->where('renewed_after', $stage)->sum('total')]),
        ]);
    }

    public function update(Request $request, SubscriptionRenewal $renewal)
    {
        $this->authorize('viewAny', Setting::class);

        $data = $request->validate([
            'follow_up_status' => ['sometimes', Rule::in(SubscriptionRenewal::MANUAL_STATUSES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if (isset($data['follow_up_status']) && $renewal->follow_up_status === SubscriptionRenewal::STATUS_RENEWED) {
            throw ValidationException::withMessages([
                'follow_up_status' => ['الطالب جدّد اشتراكه بالفعل — لا تتغير حالة المتابعة'],
            ]);
        }

        $old = $renewal->only(['follow_up_status', 'note']);

        $renewal->update($data + [
            'followed_up_by' => $request->user()->id,
            'followed_up_at' => now(),
        ]);

        $this->audit('subscription_renewal.updated', $renewal, $old, $renewal->only(['follow_up_status', 'note']), null, $request->user()->id);

        return $this->success($this->present($renewal->fresh([
            'student:id,user_id,guardian_phone',
            'student.user:id,name,email,phone',
            'teacher:id,user_id',
            'teacher.user:id,name',
            'package:id,title',
            'followedUpBy:id,name',
        ])));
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
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** القائمة بفلاتر الحالة والبحث والفترة — ما زال بانتظار المتابعة أولاً، ثم الأحدث انتهاءً */
    private function listed(Request $request): Builder
    {
        return $this->filtered($request)
            ->with([
                'student:id,user_id,guardian_phone',
                'student.user:id,name,email,phone',
                'teacher:id,user_id',
                'teacher.user:id,name',
                'package:id,title',
                'followedUpBy:id,name',
            ])
            ->when($request->input('status') === 'pending', fn ($q) => $q->pending())
            ->when($request->filled('status') && $request->input('status') !== 'pending', fn ($q) => $q->where('follow_up_status', $request->input('status')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->whereHas('student.user', fn ($u) => $u->where('name', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->orderByRaw("follow_up_status IN ('renewed', 'not_interested') ASC")
            ->latest('ended_at');
    }

    private function filtered(Request $request): Builder
    {
        return SubscriptionRenewal::query()
            ->when($request->filled('teacher_id'), fn ($q) => $q->where('teacher_id', $request->integer('teacher_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('ended_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('ended_at', '<=', $request->date('to')->endOfDay()));
    }

    private function present(SubscriptionRenewal $renewal): array
    {
        $student = $renewal->student;

        return [
            'id' => $renewal->id,
            'booking_id' => $renewal->booking_id,
            'student' => [
                'id' => $renewal->student_id,
                'name' => $student?->user?->name,
                'email' => $student?->user?->email,
                'phone' => $student?->user?->phone ?: $student?->guardian_phone,
            ],
            'teacher' => [
                'id' => $renewal->teacher_id,
                'name' => $renewal->teacher?->user?->name,
            ],
            'package' => [
                'id' => $renewal->package_id,
                'title' => $renewal->package?->title,
            ],
            'ended_at' => $renewal->ended_at,
            'days_since_ended' => (int) $renewal->ended_at->diffInDays(now()),
            'reminder_sent_at' => $renewal->reminder_sent_at,
            'admin_alerted_at' => $renewal->admin_alerted_at,
            'follow_up_status' => $renewal->follow_up_status,
            'note' => $renewal->note,
            'followed_up_by' => $renewal->followedUpBy?->name,
            'followed_up_at' => $renewal->followed_up_at,
            'renewed_booking_id' => $renewal->renewed_booking_id,
            'renewed_at' => $renewal->renewed_at,
            'renewed_after' => $renewal->renewed_after,
        ];
    }
}
