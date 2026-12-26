<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\SubscriptionRenewal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * صفحة "لم يجدّدوا" مجمّعة لكل طالب: مواده المنتهية (آخر اشتراك لكل مادة)، وهل جدّد كل مادة،
 * واشتراكاته الجارية. التجديد حسب المادة — حجز لنفس المادة (عند أي معلم) منذ watch_from — بنفس
 * قاعدة SubscriptionRenewalService::renewalBookingFor، لكن يُحسب هنا مباشرة فلا ينتظر job الساعة
 * ولا يتوقف بعد TRACKING_DAYS. للقراءة فقط: لا يغيّر follow_up_status التي تتحكم بالتذكيرات.
 */
class RenewalFollowUpListService
{
    /** نفس حالات SubscriptionRenewalService::RENEWAL_STATUSES */
    private const RENEWAL_STATUSES = ['pending_teacher_confirmation', 'confirmed', 'active', 'completed'];

    /** حالة الطالب "بانتظار المتابعة" = ليست واحدة من هذه */
    private const CLOSED_STATUSES = [SubscriptionRenewal::STATUS_RENEWED, SubscriptionRenewal::STATUS_NOT_INTERESTED];

    /**
     * @param  array{teacher_id?:int, from?:string, to?:string, search?:string, status?:string, active?:string, student_id?:int}  $filters
     * @return Collection<int, array> طالب لكل عنصر — بانتظار المتابعة أولاً، ثم الأحدث انتهاءً
     */
    public function students(array $filters = []): Collection
    {
        $status = $filters['status'] ?? null;
        $active = $filters['active'] ?? null;

        return $this->groups($filters)
            ->filter(fn (array $group) => match ($status) {
                null, '' => true,
                'pending' => ! in_array($group['follow_up_status'], self::CLOSED_STATUSES, true),
                default => $group['follow_up_status'] === $status,
            })
            ->filter(fn (array $group) => match ($active) {
                'with' => $group['active_subscriptions'] !== [],
                'without' => $group['active_subscriptions'] === [],
                default => true,
            })
            ->sortBy([
                fn (array $a, array $b) => in_array($a['follow_up_status'], self::CLOSED_STATUSES, true) <=> in_array($b['follow_up_status'], self::CLOSED_STATUSES, true),
                fn (array $a, array $b) => $b['ended_at'] <=> $a['ended_at'],
            ])
            ->values();
    }

    /** نسبة تجديد الاشتراكات المنتهية في الفترة حسب المادة، وأي رسالة سبقت كل تجديد، وعدد الطلاب حسب حالتهم */
    public function stats(array $filters = []): array
    {
        $groups = $this->groups($filters);
        $subjects = $groups->flatMap(fn (array $group) => $group['all_subscriptions']);
        $renewed = $subjects->where('renewed', true);

        return [
            'total' => $subjects->count(),
            'renewed' => $renewed->count(),
            'renewal_rate' => $subjects->isNotEmpty() ? round($renewed->count() / $subjects->count() * 100, 1) : 0,
            'pending' => $groups->reject(fn (array $group) => in_array($group['follow_up_status'], self::CLOSED_STATUSES, true))->count(),
            'not_interested' => $groups->where('follow_up_status', SubscriptionRenewal::STATUS_NOT_INTERESTED)->count(),
            'renewed_after' => collect([
                SubscriptionRenewal::AFTER_LAST_SESSION,
                SubscriptionRenewal::AFTER_ENDED,
                SubscriptionRenewal::AFTER_REMINDER,
                SubscriptionRenewal::AFTER_ADMIN_ALERT,
            ])->mapWithKeys(fn ($stage) => [$stage => $renewed->where('renewed_after', $stage)->count()]),
        ];
    }

    /** صفوف الطالب التي لم تُجدَّد مادتها — هي التي تأخذ حالة المتابعة والملاحظة */
    public function openRenewalIds(int $studentId): array
    {
        $group = $this->groups(['student_id' => $studentId])->first();

        return $group ? $group['open_renewal_ids'] : [];
    }

    private function groups(array $filters): Collection
    {
        $rows = SubscriptionRenewal::query()
            ->when(! empty($filters['student_id']), fn ($q) => $q->where('student_id', $filters['student_id']))
            ->when(! empty($filters['teacher_id']), fn ($q) => $q->where('teacher_id', $filters['teacher_id']))
            ->when(! empty($filters['from']), fn ($q) => $q->where('ended_at', '>=', Carbon::parse($filters['from'])->startOfDay()))
            ->when(! empty($filters['to']), fn ($q) => $q->where('ended_at', '<=', Carbon::parse($filters['to'])->endOfDay()))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $like = '%'.addcslashes($filters['search'], '%_\\').'%';
                $q->whereHas('student.user', fn ($u) => $u->where('name', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->with([
                'student:id,user_id,guardian_phone',
                'student.user:id,name,email,phone',
                'teacher' => fn ($q) => $q->withTrashed()->select('id', 'user_id'),
                'teacher.user:id,name',
                'package' => fn ($q) => $q->withTrashed()->select('id', 'title', 'subject_id'),
                'package.subject:id,name_ar',
                'followedUpBy:id,name',
            ])
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $studentIds = $rows->pluck('student_id')->unique()->values();
        $bookingRelations = [
            'package' => fn ($q) => $q->withTrashed()->select('id', 'title', 'subject_id', 'is_trial'),
            'package.subject:id,name_ar',
            'teacher' => fn ($q) => $q->withTrashed()->select('id', 'user_id'),
            'teacher.user:id,name',
        ];

        // حجوزات قد تكون تجديداً لمادة — نفس شروط SubscriptionRenewalService::renewalBookingFor بلا قيد المادة
        $candidates = Booking::query()
            ->whereIn('student_id', $studentIds)
            ->where(fn ($q) => $q->whereIn('status', self::RENEWAL_STATUSES)
                ->orWhere(fn ($p) => $p->where('status', 'pending_payment')
                    ->where(fn ($h) => $h->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))))
            ->whereDoesntHave('package', fn ($p) => $p->where('is_trial', true))
            ->with($bookingRelations)
            ->orderBy('id')
            ->get()
            ->groupBy('student_id');

        // "اشتراك جارٍ" = Booking::open (نفس تعريف منع الحجز المكرر)
        $open = Booking::query()->open()->whereIn('student_id', $studentIds)->with($bookingRelations)->orderBy('id')->get()->groupBy('student_id');

        return $rows->groupBy('student_id')->map(function (Collection $studentRows, int $studentId) use ($candidates, $open) {
            $bookings = $candidates->get($studentId, collect());

            $ended = $studentRows->sortByDesc('ended_at')->values()->map(fn (SubscriptionRenewal $row) => $this->subject($row, $bookings));
            // آخر اشتراك منتهٍ لكل مادة — اشتراك بلا مادة يبقى وحده
            $subjects = $ended->unique(fn (array $subject) => $subject['row']->package?->subject_id ?? 'booking-'.$subject['booking_id'])->values();

            $notRenewed = $subjects->where('renewed', false)->values();
            $latest = ($notRenewed->first() ?? $subjects->first())['row'];
            // renewed في صف مادة لم تُجدَّد: رُصد قبل أن يصير التجديد حسب المادة (حجز مادة أخرى) — لم تبدأ متابعته
            $manualStatus = $latest->follow_up_status === SubscriptionRenewal::STATUS_RENEWED ? SubscriptionRenewal::STATUS_NEW : $latest->follow_up_status;
            $student = $latest->student;

            return [
                'student' => [
                    'id' => $studentId,
                    'name' => $student?->user?->name,
                    'email' => $student?->user?->email,
                    'phone' => $student?->user?->phone ?: $student?->guardian_phone,
                ],
                'subjects' => $subjects->map(fn (array $subject) => collect($subject)->except('row')->all())->all(),
                'active_subscriptions' => $open->get($studentId, collect())->map(fn (Booking $booking) => [
                    'booking_id' => $booking->id,
                    'subject' => $booking->package?->subject?->name_ar,
                    'package' => $booking->package?->title,
                    'teacher' => $booking->teacher?->user?->name,
                    'status' => $booking->status,
                ])->values()->all(),
                'ended_at' => $latest->ended_at,
                'days_since_ended' => (int) $latest->ended_at->diffInDays(now()),
                'reminder_sent_at' => $latest->reminder_sent_at,
                'admin_alerted_at' => $latest->admin_alerted_at,
                'follow_up_status' => $notRenewed->isEmpty() ? SubscriptionRenewal::STATUS_RENEWED : $manualStatus,
                'note' => $latest->note,
                'followed_up_by' => $latest->followedUpBy?->name,
                'followed_up_at' => $latest->followed_up_at,
                'open_renewal_ids' => $notRenewed->map(fn (array $subject) => $subject['renewal_id'])->all(),
                // كل اشتراك منتهٍ (لا آخر كل مادة فقط) — نسبة التجديد لا تُسقط تجديداً تلاه انتهاء جديد
                'all_subscriptions' => $ended->map(fn (array $subject) => collect($subject)->except('row')->all())->all(),
            ];
        })->values();
    }

    /** مادة منتهية: أول حجز لنفس المادة منذ watch_from (اشتراك بلا مادة: أي حجز، كما يرصده الباك) */
    private function subject(SubscriptionRenewal $row, Collection $bookings): array
    {
        $subjectId = $row->package?->subject_id;

        $renewal = $bookings->first(fn (Booking $booking) => $booking->id !== $row->booking_id
            && $booking->created_at->gte($row->watch_from)
            && ($subjectId === null || $booking->package?->subject_id === $subjectId));

        $at = $renewal?->created_at;

        return [
            'row' => $row,
            'renewal_id' => $row->id,
            'booking_id' => $row->booking_id,
            'subject' => $row->package?->subject?->name_ar,
            'package' => $row->package?->title,
            'teacher' => $row->teacher?->user?->name,
            'ended_at' => $row->ended_at,
            'renewed' => $renewal !== null,
            'renewed_at' => $at,
            'renewed_with' => $renewal ? [
                'package' => $renewal->package?->title,
                'teacher' => $renewal->teacher?->user?->name,
            ] : null,
            'renewed_after' => $at === null ? null : match (true) {
                $row->admin_alerted_at !== null && $at->gte($row->admin_alerted_at) => SubscriptionRenewal::AFTER_ADMIN_ALERT,
                $row->reminder_sent_at !== null && $at->gte($row->reminder_sent_at) => SubscriptionRenewal::AFTER_REMINDER,
                $at->gte($row->ended_at) => SubscriptionRenewal::AFTER_ENDED,
                default => SubscriptionRenewal::AFTER_LAST_SESSION,
            },
        ];
    }
}
