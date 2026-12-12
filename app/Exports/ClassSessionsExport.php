<?php

namespace App\Exports;

use App\Exports\Concerns\ArabicSheetStyling;
use App\Models\ClassSession;
use App\Models\SessionJoinLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * صفحة "الجلسات" لدى الأدمن بنفس فلاترها (ClassSessionController::export). الجلسات محمّلة مسبقاً
 * بعلاقاتها وسجل انضمامها، ومستحق المعلم محسوب دفعة واحدة (PayoutService::sessionPayoutAmounts).
 * الحضور كعمود الجدول: مُشتق من سجل الانضمام، والموعد بمنطقة الطالب.
 */
class ClassSessionsExport implements FromCollection, ShouldAutoSize, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    use ArabicSheetStyling;

    /** نفس شارات الحالة في جدول الأدمن (TEACHER_SESSION_STATUS_STYLES في الواجهة) */
    private const STATUS_LABELS = [
        'scheduled' => 'قادمة',
        'reschedule_pending' => 'بانتظار موافقة تغيير الموعد',
        'rescheduled' => 'أُعيد جدولتها',
        'active' => 'جارية',
        'completed' => 'مكتملة',
        'cancelled' => 'ملغاة',
        'suspended' => 'مؤجلة (تجميد)',
        'no_show_student' => 'غياب الطالب',
        'no_show_teacher' => 'غياب المعلم',
    ];

    private const OUTCOME_LABELS = [
        ClassSession::OUTCOME_ATTENDED => 'انعقدت',
        ClassSession::OUTCOME_TEACHER_ABSENT => 'غاب المعلم',
        ClassSession::OUTCOME_STUDENT_NO_SHOW => 'لم يحضر الطلاب',
        ClassSession::OUTCOME_NO_PAID_ATTENDEE => 'بلا اشتراك مدفوع',
        ClassSession::OUTCOME_UNTRACKED => 'غير متتبَّعة',
    ];

    private const CATEGORY_LABELS = ['individual' => 'فردية', 'group' => 'جماعية'];

    /** لم يكن الانضمام إليها متاحاً أصلاً — لا معنى لعمود حضور فيها (NO_ATTENDANCE_STATUSES في الواجهة) */
    private const NO_ATTENDANCE_STATUSES = ['cancelled', 'suspended'];

    private readonly ?Carbon $trackingSince;

    /**
     * @param  Collection<int, ClassSession>  $sessions
     * @param  array<int, array{amount: float, paid: bool, capped: bool}>  $payouts
     */
    public function __construct(private readonly Collection $sessions, private readonly array $payouts)
    {
        $this->trackingSince = SessionJoinLog::trackingStartedAt();
    }

    public function title(): string
    {
        return 'الجلسات';
    }

    public function collection(): Collection
    {
        return $this->sessions;
    }

    public function headings(): array
    {
        return [
            'الجلسة',
            'النوع',
            'تعويضية',
            'المعلم',
            'الطلاب',
            'الموعد (بتوقيت الطالب)',
            'المنطقة الزمنية',
            'المدة (دقيقة)',
            'الحالة',
            'نتيجة الحضور',
            'حضور المعلم',
            'الطلاب الحاضرون',
            'مستحق المعلم',
            'حالة المستحق',
        ];
    }

    /** @param  ClassSession  $session */
    public function map($session): array
    {
        $timezone = $session->studentTimezone();
        $payout = $this->payouts[$session->id] ?? null;
        [$teacherAttendance, $presentStudents] = $this->attendance($session);

        return [
            $session->booking?->package?->title ?? $session->course?->title ?? '—',
            $session->course_id ? 'دورة' : (self::CATEGORY_LABELS[$session->booking?->package?->session_format] ?? '—'),
            $session->is_makeup ? 'نعم' : 'لا',
            $session->teacher?->user?->name ?? '—',
            $session->attendees->map(fn ($a) => $a->student?->user?->name)->filter()->implode('، ') ?: '—',
            $session->scheduled_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i') ?? '—',
            $timezone,
            (int) $session->duration_min,
            self::STATUS_LABELS[$session->status] ?? $session->status,
            self::OUTCOME_LABELS[$session->attendance_outcome] ?? '—',
            $teacherAttendance,
            $presentStudents,
            $payout ? round((float) $payout['amount'], 2) : null,
            $payout ? ($payout['paid'] ? 'مصروف' : 'متوقع').($payout['capped'] ? ' (تجاوز السقف)' : '') : '—',
        ];
    }

    /** عمود مستحق المعلم (M) يُجمع أسفل الورقة */
    protected function totalColumns(): array
    {
        return ['M'];
    }

    /**
     * حضور المعلم والطلاب الحاضرون — من سجل الانضمام كجدول الأدمن (attendanceState في الواجهة):
     * قبل موعدها لم تبدأ، وبعد انتهائها بلا سجل لم يحضر. جلسة قبل بدء تتبع الانضمام لا يُستنتج منها غياب.
     *
     * @return array{0: string, 1: string}
     */
    private function attendance(ClassSession $session): array
    {
        if (in_array($session->status, self::NO_ATTENDANCE_STATUSES, true) || ! $session->scheduled_at) {
            return ['—', '—'];
        }

        if ($this->trackingSince === null || $session->scheduled_at->lt($this->trackingSince)) {
            return ['غير متتبَّع', '—'];
        }

        $logs = $session->joinLogs;
        $endsAt = $session->scheduled_at->copy()->addMinutes((int) $session->duration_min);

        $teacher = match (true) {
            $logs->contains('role', 'teacher') => 'حضر',
            now()->lt($session->scheduled_at) => 'لم تبدأ',
            now()->gt($endsAt) => 'لم يحضر',
            default => 'لم يدخل بعد',
        };

        $joinedStudentIds = $logs->where('role', 'student')->pluck('student_id')->filter()->map(fn ($id) => (int) $id)->all();
        $present = $session->attendees
            ->filter(fn ($a) => in_array((int) $a->student_id, $joinedStudentIds, true))
            ->map(fn ($a) => $a->student?->user?->name)
            ->filter()
            ->implode('، ');

        return [$teacher, $present !== '' ? $present : (now()->lt($session->scheduled_at) ? '—' : 'لا أحد')];
    }
}
