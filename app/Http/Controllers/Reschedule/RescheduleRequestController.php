<?php

namespace App\Http\Controllers\Reschedule;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reschedule\ApproveRescheduleRequestRequest;
use App\Http\Requests\Reschedule\CreateMakeupRequestRequest;
use App\Http\Requests\Reschedule\CreateRescheduleRequestRequest;
use App\Http\Requests\Reschedule\RejectRescheduleRequestRequest;
use App\Models\ClassSession;
use App\Models\RescheduleRequest;
use App\Services\RescheduleService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class RescheduleRequestController extends Controller
{
    public function __construct(private readonly RescheduleService $rescheduleService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', RescheduleRequest::class);

        $user = $request->user();

        $requests = RescheduleRequest::query()
            ->with([
                'requester:id,name,timezone',
                'booking.student.user:id,name,timezone',
                // duration_min: مهلة رد الطرف الآخر على نقل الموعد = نهاية الجلسة (awaitsCounterpartyResponse)
                'session:id,teacher_id,booking_id,duration_min',
                'session.teacher.user:id,name',
                'session.attendees:id,class_session_id,student_id',
                'session.attendees.student.user:id,name,timezone',
            ])
            ->when(! $user->isAdmin(), fn ($q) => $q->where('requested_by', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            // needs_admin: ما يحتاج قرار الأدمن فعلاً (المسار اليدوي أو المصعَّد) —
            // awaiting_counterparty: بانتظار رد الطرف الآخر، للمتابعة فقط
            ->when($request->string('stage')->value() === 'needs_admin', fn ($q) => $q->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('counterparty_response')->orWhere('counterparty_response', '!=', 'pending')))
            ->when($request->string('stage')->value() === 'awaiting_counterparty', fn ($q) => $q->where('status', 'pending')
                ->where('counterparty_response', 'pending'))
            ->latest()
            ->paginate($request->integer('per_page', 20));

        $requests->setCollection(
            $requests->getCollection()->map(fn (RescheduleRequest $rescheduleRequest) => $this->serializeListItem($rescheduleRequest))
        );

        return $this->paginate($requests);
    }

    /** قيود اختيار الموعد في نافذتي تغيير الموعد والتعويضية — من الإعدادات، والباك يفرضها أيضاً */
    public function policy()
    {
        return $this->success([
            'min_hours_ahead' => $this->rescheduleService->minHoursAhead(),
        ]);
    }

    public function show(Request $request, RescheduleRequest $rescheduleRequest)
    {
        $this->authorize('view', $rescheduleRequest);

        $rescheduleRequest->load([
            'requester:id,name,email,phone,timezone',
            'reviewer:id,name',
            'booking.student.user:id,name,timezone',
            'booking.package:id,title,session_format',
            'session:id,teacher_id,booking_id,course_id,sequence_no,scheduled_at,duration_min,status',
            'session.teacher.user:id,name',
            'session.course:id,title',
            'session.attendees:id,class_session_id,student_id',
            'session.attendees.student.user:id,name,timezone',
        ]);

        return $this->success($this->serializeDetails($rescheduleRequest));
    }

    /** نافذة "عرض" في جدول الأدمن — كل ما في serializeListItem + تفاصيل الجلسة والمراجعة */
    private function serializeDetails(RescheduleRequest $rescheduleRequest): array
    {
        $session = $rescheduleRequest->session;

        return [
            ...$this->serializeListItem($rescheduleRequest),
            'requesterEmail' => $rescheduleRequest->requester?->email,
            'requesterPhone' => $rescheduleRequest->requester?->phone,
            'requesterTimezone' => $rescheduleRequest->requester?->timezone,
            'sessionId' => $session?->id,
            'sessionSequenceNo' => $session?->sequence_no,
            'sessionStatus' => $session?->status,
            'sessionCurrentScheduledAt' => $this->toIso($session?->scheduled_at),
            'sessionDurationMin' => $session?->duration_min,
            'packageTitle' => $rescheduleRequest->booking?->package?->title ?? $session?->course?->title,
            'bookingId' => $rescheduleRequest->booking_id,
            'hoursBeforeSession' => $rescheduleRequest->hours_before_session,
            'reviewerName' => $rescheduleRequest->reviewer?->name,
            'adminNotes' => $rescheduleRequest->admin_notes,
            'escalated' => (bool) $rescheduleRequest->escalated,
            'updatedAt' => $this->toIso($rescheduleRequest->updated_at),
        ];
    }

    public function store(CreateRescheduleRequestRequest $request, ClassSession $session)
    {
        $user = $request->user();
        $role = $user->isStudent() ? 'student' : 'teacher';

        $proposedAt = $request->validated('proposed_scheduled_at')
            ? Carbon::parse($request->validated('proposed_scheduled_at'))
            : null;

        $rescheduleRequest = $this->rescheduleService->request(
            $session,
            $user,
            $role,
            $proposedAt,
            $request->validated('reason'),
        );

        $message = $rescheduleRequest->counterparty_response === 'pending'
            ? 'تم إرسال الطلب للطرف الآخر — يُطبَّق الموعد الجديد فور موافقته'
            : 'تم إرسال الطلب بانتظار مراجعة الأدمن';

        return $this->success($rescheduleRequest, $message, 201);
    }

    /** اقتراح موعد جلسة تعويضية لجلسة فائتة غاب عنها المعلم — للطرف الآخر أولاً */
    public function storeMakeup(CreateMakeupRequestRequest $request, ClassSession $session)
    {
        $user = $request->user();

        $rescheduleRequest = $this->rescheduleService->requestMakeup(
            $session,
            $user,
            $user->isStudent() ? 'student' : 'teacher',
            Carbon::parse($request->validated('proposed_scheduled_at')),
            $request->validated('reason'),
        );

        $message = $rescheduleRequest->counterparty_response === 'pending'
            ? 'تم إرسال الموعد المقترح للطرف الآخر — تُنشأ الجلسة التعويضية فور موافقته'
            : 'تم إرسال الموعد المقترح بانتظار مراجعة الأدمن';

        return $this->success($rescheduleRequest, $message, 201);
    }

    /** الطرف الآخر يوافق على الموعد المقترح — يُطبَّق فوراً بلا أدمن */
    public function accept(Request $request, RescheduleRequest $rescheduleRequest)
    {
        $this->authorize('respond', $rescheduleRequest);

        $rescheduleRequest = $this->rescheduleService->respond($rescheduleRequest, $request->user(), true);

        return $this->success($rescheduleRequest, $rescheduleRequest->isMakeup()
            ? 'تمت الموافقة وأُنشئت الجلسة التعويضية'
            : 'تمت الموافقة وتغيّر موعد الجلسة');
    }

    /** الطرف الآخر يرفض الموعد المقترح — يُحال الطلب للأدمن */
    public function decline(Request $request, RescheduleRequest $rescheduleRequest)
    {
        $this->authorize('respond', $rescheduleRequest);

        $rescheduleRequest = $this->rescheduleService->respond($rescheduleRequest, $request->user(), false);

        return $this->success($rescheduleRequest, 'تم رفض الموعد المقترح وأُحيل الطلب للإدارة');
    }

    public function approve(ApproveRescheduleRequestRequest $request, RescheduleRequest $rescheduleRequest)
    {
        $alternative = $request->validated('alternative_scheduled_at')
            ? Carbon::parse($request->validated('alternative_scheduled_at'))
            : null;

        $rescheduleRequest = $this->rescheduleService->approve(
            $rescheduleRequest,
            $request->user(),
            $alternative,
            $request->validated('notes'),
        );

        return $this->success($rescheduleRequest, 'تمت الموافقة على طلب تغيير الموعد');
    }

    public function reject(RejectRescheduleRequestRequest $request, RescheduleRequest $rescheduleRequest)
    {
        $rescheduleRequest = $this->rescheduleService->reject($rescheduleRequest, $request->user(), $request->validated('reason'));

        return $this->success($rescheduleRequest, 'تم رفض طلب تغيير الموعد');
    }

    private function serializeListItem(RescheduleRequest $rescheduleRequest): array
    {
        $teacherName = $rescheduleRequest->session?->teacher?->user?->name
            ?? ($rescheduleRequest->requester_role === 'teacher' ? $rescheduleRequest->requester?->name : null);

        $studentName = $this->resolveStudentName($rescheduleRequest);

        return [
            'id' => $rescheduleRequest->id,
            'teacherName' => $teacherName,
            'studentName' => $studentName,
            // كل التواريخ أدناه تُعرَض للأدمن بتوقيت الطالب تحديداً في الواجهة —
            // بصرف النظر عمّن أرسل الطلب فعلياً (طالب أو معلم)، لأن الجلسة تخص
            // جدول الطالب هو أصلاً؛ هذا الحقل هو ما تعتمد عليه الواجهة لذلك
            // بدل توقيت متصفح الأدمن نفسه (كان هذا الخطأ سابقاً).
            'studentTimezone' => $this->resolveStudentTimezone($rescheduleRequest),
            'requesterName' => $rescheduleRequest->requester?->name,
            'requesterRole' => $rescheduleRequest->requester_role,
            // makeup: originalScheduledAt = الجلسة الفائتة، والموافقة تُنشئ تعويضية بالموعد المقترح
            'type' => $rescheduleRequest->type,
            'status' => $rescheduleRequest->status,
            'reason' => $rescheduleRequest->reason,
            'rejectionReason' => $rescheduleRequest->rejection_reason,
            // null لطلب التعويضية — الجلسة الأصلية فائتة أصلاً
            'hoursBeforeSession' => $rescheduleRequest->hours_before_session,
            'originalScheduledAt' => $this->toIso($rescheduleRequest->current_scheduled_at),
            'proposedScheduledAt' => $this->toIso($rescheduleRequest->proposed_scheduled_at),
            'alternativeScheduledAt' => $this->toIso($rescheduleRequest->admin_alternative_at),
            'reviewedAt' => $this->toIso($rescheduleRequest->reviewed_at),
            'slaDueAt' => $this->toIso($rescheduleRequest->sla_due_at),
            // null = المسار اليدوي (للأدمن مباشرة) | pending | accepted | declined | timeout
            'counterpartyResponse' => $rescheduleRequest->counterparty_response,
            'counterpartyDeadline' => $this->toIso($rescheduleRequest->counterparty_deadline),
            'counterpartyRespondedAt' => $this->toIso($rescheduleRequest->counterparty_responded_at),
            'escalated' => (bool) $rescheduleRequest->escalated,
            // لصاحب الطلب في "طلباتي": ما زال بانتظار الطرف الآخر — حتى بعد التصعيد الداخلي للأدمن
            'awaitingCounterparty' => $rescheduleRequest->awaitsCounterpartyResponse(),
            'createdAt' => $this->toIso($rescheduleRequest->created_at),
        ];
    }

    private function resolveStudentName(RescheduleRequest $rescheduleRequest): ?string
    {
        if ($rescheduleRequest->requester_role === 'student') {
            return $rescheduleRequest->requester?->name
                ?? $rescheduleRequest->booking?->student?->user?->name
                ?? $rescheduleRequest->session?->attendees->first()?->student?->user?->name;
        }

        $bookingStudentName = $rescheduleRequest->booking?->student?->user?->name;
        if ($bookingStudentName) {
            return $bookingStudentName;
        }

        $attendeeCount = $rescheduleRequest->session?->attendees?->count() ?? 0;
        if ($attendeeCount > 1) {
            return sprintf('مجموعة (%d طلاب)', $attendeeCount);
        }

        return $rescheduleRequest->session?->attendees->first()?->student?->user?->name;
    }

    /** يوازي resolveStudentName تماماً في ترتيب الأولوية — لكن يُرجع المنطقة الزمنية لا الاسم */
    private function resolveStudentTimezone(RescheduleRequest $rescheduleRequest): ?string
    {
        if ($rescheduleRequest->requester_role === 'student') {
            return $rescheduleRequest->requester?->timezone
                ?? $rescheduleRequest->booking?->student?->user?->timezone
                ?? $rescheduleRequest->session?->attendees->first()?->student?->user?->timezone;
        }

        return $rescheduleRequest->booking?->student?->user?->timezone
            ?? $rescheduleRequest->session?->attendees->first()?->student?->user?->timezone;
    }

    private function toIso(?Carbon $dateTime): ?string
    {
        return $dateTime?->toIso8601String();
    }
}
