<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ClassSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * تقرير "طلاب كل معلم" للأدمن: الطلاب الذين دفعوا اشتراكاً (باقة) عند المعلم خلال فترة بالأشهر،
 * مع باقاتهم وموادهم وجلساتهم وما دفعوه.
 *
 * - الاشتراك المدفوع: حجز بحالة مدفوعة (ClassSession::PAID_BOOKING_STATUSES) ومبلغه > 0 — فلا
 *   تدخل الحجوزات التي انقضت مهلة دفعها (expired) ولا الملغاة ولا الجلسات التعريفية المجانية.
 * - الفترة على تاريخ الدفع (confirmed_at، وإلا created_at) بأشهر كاملة بتوقيت المنصة.
 * - مجمّع حسب المعلم (groups، لكل معلم مجاميعه)، وداخله صف واحد لكل طالب: صاحب عدة اشتراكات
 *   عند نفس المعلم لا يتكرر، وتُجمع اشتراكاته في subscriptions مع مجاميع الجلسات والمبلغ.
 * - الجلسات المأخوذة = sessions_used (رصيد يُخصم عند الحضور) — لا عدّ class_sessions المكتملة،
 *   فهي تشمل جلسات غاب عنها المعلم ثم عُوّضت، وجلسات أُغلقت تلقائياً بلا حاضر دافع.
 */
class TeacherStudentsReportService
{
    public function getReport(?string $fromMonth, ?string $toMonth, ?int $teacherId = null): array
    {
        $tz = StudentsReportService::REPORT_TIMEZONE;
        $from = $fromMonth ? Carbon::createFromFormat('Y-m', $fromMonth, $tz)->startOfMonth()->utc() : null;
        $to = $toMonth ? Carbon::createFromFormat('Y-m', $toMonth, $tz)->endOfMonth()->utc() : null;

        $bookings = $this->paidBookings()
            ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
            ->when($from, fn ($q) => $q->whereRaw('COALESCE(confirmed_at, created_at) >= ?', [$from]))
            ->when($to, fn ($q) => $q->whereRaw('COALESCE(confirmed_at, created_at) <= ?', [$to]))
            ->with([
                'student' => fn ($q) => $q->withTrashed()->with('user:id,name,email,phone'),
                'teacher' => fn ($q) => $q->withTrashed()->with('user:id,name'),
                'package' => fn ($q) => $q->withTrashed()->with('subject:id,name_ar'),
            ])
            ->get(['id', 'student_id', 'teacher_id', 'package_id', 'amount_paid', 'currency', 'sessions_total', 'sessions_used', 'sessions_remaining', 'status', 'confirmed_at', 'created_at']);

        $groups = $bookings
            ->groupBy('teacher_id')
            ->map(fn (Collection $teacherBookings) => [
                'teacherId' => $teacherBookings->first()->teacher_id,
                'teacherName' => $teacherBookings->first()->teacher?->user?->name,
                'rows' => $teacherBookings
                    ->groupBy('student_id')
                    ->map(fn (Collection $group) => $this->studentRow($group, $tz))
                    ->sortBy('studentName')
                    ->values()
                    ->all(),
                'totals' => $this->totals($teacherBookings),
            ])
            ->sortBy('teacherName')
            ->values();

        return [
            'groups' => $groups->all(),
            'totals' => ['teachersCount' => $groups->count()] + $this->totals($bookings),
            'teacherOptions' => $this->teacherOptions(),
        ];
    }

    private function totals(Collection $bookings): array
    {
        return [
            'studentsCount' => $bookings->pluck('student_id')->unique()->count(),
            'subscriptionsCount' => $bookings->count(),
            'sessionsTotal' => (int) $bookings->sum('sessions_total'),
            'sessionsUsed' => (int) $bookings->sum('sessions_used'),
            'sessionsRemaining' => (int) $bookings->sum('sessions_remaining'),
            'amountPaid' => round((float) $bookings->sum('amount_paid'), 2),
        ];
    }

    private function paidBookings()
    {
        return Booking::query()
            ->whereIn('status', ClassSession::PAID_BOOKING_STATUSES)
            ->where('amount_paid', '>', 0);
    }

    private function studentRow(Collection $group, string $tz): array
    {
        $first = $group->first();
        $paidAt = fn (Booking $b) => ($b->confirmed_at ?? $b->created_at)->copy()->setTimezone($tz);
        $sorted = $group->sortBy(fn (Booking $b) => $paidAt($b)->timestamp)->values();

        return [
            'studentId' => $first->student_id,
            'studentName' => $first->student?->user?->name,
            'email' => $first->student?->user?->email,
            'phone' => $first->student?->user?->phone ?: $first->student?->guardian_phone,
            'subjects' => $sorted->map(fn (Booking $b) => $b->package?->subject?->name_ar)->filter()->unique()->values()->all(),
            'subscriptionsCount' => $group->count(),
            'sessionsTotal' => (int) $group->sum('sessions_total'),
            'sessionsUsed' => (int) $group->sum('sessions_used'),
            'sessionsRemaining' => (int) $group->sum('sessions_remaining'),
            'amountPaid' => round((float) $group->sum('amount_paid'), 2),
            'currency' => $first->currency,
            'firstPaidAt' => $paidAt($sorted->first())->toDateString(),
            'lastPaidAt' => $paidAt($sorted->last())->toDateString(),
            'subscriptions' => $sorted->map(fn (Booking $b) => [
                'bookingId' => $b->id,
                'package' => $b->package?->title,
                'subject' => $b->package?->subject?->name_ar,
                'status' => $b->status,
                'sessionsTotal' => $b->sessions_total,
                'sessionsUsed' => $b->sessions_used,
                'sessionsRemaining' => $b->sessions_remaining,
                'amountPaid' => round((float) $b->amount_paid, 2),
                'paidAt' => $paidAt($b)->toDateString(),
            ])->all(),
        ];
    }

    /** المعلمون الذين لهم اشتراك مدفوع واحد على الأقل (بلا فلتر فترة) — لقائمة فلتر المعلم */
    private function teacherOptions(): array
    {
        return $this->paidBookings()
            ->select('teacher_id')
            ->distinct()
            ->with(['teacher' => fn ($q) => $q->withTrashed()->with('user:id,name')])
            ->get()
            ->map(fn (Booking $b) => ['value' => $b->teacher_id, 'label' => $b->teacher?->user?->name ?? "#{$b->teacher_id}"])
            ->sortBy('label')
            ->values()
            ->all();
    }
}
