<?php

namespace App\Services;

use App\Jobs\CreateBbbRoomJob;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\RescheduleRequest;
use App\Models\SessionAttendee;
use App\Models\SessionJoinLog;
use App\Models\User;
use App\Notifications\MakeupSessionScheduled;
use App\Traits\LogsAuditEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionService
{
    use LogsAuditEvents;

    /** يُسمح بالانضمام قبل الموعد المجدول بهذه المدة — ريثما يستعد الطرفان قبل بدء الجلسة فعلياً. */
    public const EARLY_JOIN_MINUTES = 5;

    /**
     * تُجهَّز غرفة BBB قبل الموعد بهذه المدة (prewarmUpcomingRooms) كي تكون جاهزة لحظة
     * فتح الانضمام بدل إنشائها عند أول ضغطة. أكبر من EARLY_JOIN_MINUTES عمداً.
     */
    public const PREWARM_MINUTES = 10;

    private const PREWARM_MAX_CONSECUTIVE_FAILURES = 2;

    /**
     * لا تبدأ دورة التجهيز جلسة جديدة بعد هذه المدة: أسوأ جلسة واحدة ~31 ثانية (فحص 5 +
     * create 10 + جاهزية ~16) + فحص isReachable 5 ← تنتهي الدورة قبل --timeout=90 للـ worker.
     */
    private const PREWARM_TIME_BUDGET_SECONDS = 45;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly BigBlueButtonService $bbb,
        private readonly NotificationService $notifications,
        private readonly ScheduleConflictService $conflicts,
        private readonly PayoutService $payouts,
    ) {}

    /**
     * ينشئ غرفة BBB فعلية عبر الـ API الحقيقي (create + روابط انضمام موقّعة).
     * إن لم يكن الخادم مهيَّأً بعد (BBB_URL/BBB_SECRET) أو تعذّر الاتصال،
     * يُحفظ رابط انضمام صالح شكلياً على أي حال حتى لا تتعطل دورة حياة الحجز/الجلسة —
     * سيعمل فعلياً بمجرد ضبط بيانات الاعتماد.
     */
    public function createBbbRoom(ClassSession $session): ClassSession
    {
        if ($session->bbb_meeting_id) {
            return $session;
        }

        $meetingId = (string) Str::uuid();
        $attendeePw = Str::random(16);
        $moderatorPw = Str::random(16);

        $created = $this->bbb->createMeeting($meetingId, "TAALAM Session #{$session->id}", $attendeePw, $moderatorPw, $this->bbbDurationMinutes($session), $this->bbbExpireIfNoUserJoinedMinutes($session));

        if (! $created) {
            Log::info("bbb.room_not_created_yet", ['session_id' => $session->id]);
        }

        $session->update([
            'bbb_meeting_id' => $meetingId,
            'bbb_attendee_pw' => $attendeePw,
            'bbb_moderator_pw' => $moderatorPw,
            'join_url_student' => $this->bbb->buildJoinUrl($meetingId, $attendeePw, 'Student'),
            'join_url_teacher' => $this->bbb->buildJoinUrl($meetingId, $moderatorPw, 'Teacher'),
        ]);

        return $session;
    }

    /**
     * فتح رابط BBB الخام مباشرةً كان يُظهر XML غير منسّق مباشرة في المتصفح
     * كلما لم يكن الاجتماع موجوداً فعلياً على BBB (السر غير مضبوط، لم تُنشأ
     * الغرفة بعد، أو انتهت الجلسة) — لأن فتح رابط لا يمكن "التقاط" فشله بعد
     * التنقّل. هذه الدالة تتحقق أولاً أن الغرفة موجودة فعلاً على BBB وتُرجع
     * رسالة عربية واضحة بدل ذلك حين لا تكون كذلك، بدل إعادة رابط BBB الخام.
     *
     * ترتيب الفحوص مهم: نافذة وقت الجلسة (بدأت؟ انتهت؟) تُفحص أولاً وتحسم
     * الأمر فوراً برسالة واضحة، وفقط ضمن النافذة الصحيحة يُفحص وجود الغرفة
     * فعلياً على BBB (meetingExists لا isMeetingRunning — الثانية تُرجع false
     * لأي اجتماع لم ينضم إليه أحد بعد حتى لو أُنشئ بنجاح تام، فتمنع أول
     * انضمام لأي جلسة إلى الأبد؛ راجع توثيق BigBlueButtonService::meetingExists).
     *
     * @return array{joinable: bool, url?: string, message?: string, reason?: string, seconds_until_joinable?: int}
     */
    public function resolveJoinUrl(ClassSession $session, User $user): array
    {
        $isSessionTeacher = $user->loadMissing('teacher')->teacher?->id === $session->teacher_id;
        $isTeacher = $user->isAdmin() || $isSessionTeacher;
        $joinUrl = $isTeacher ? $session->join_url_teacher : $session->join_url_student;

        // الأدمن يدخل مشرفاً بـ userID خاص فلا يُحسب معلماً في تقرير BBB
        if ($user->isAdmin() && ! $isSessionTeacher && $joinUrl && $session->bbb_meeting_id && $session->bbb_moderator_pw) {
            $joinUrl = $this->bbb->buildAdminJoinUrl($session->bbb_meeting_id, $session->bbb_moderator_pw);
        }

        if (! $joinUrl || ! $session->bbb_meeting_id) {
            return ['joinable' => false, 'message' => 'لم يتم إعداد رابط الجلسة بعد، يرجى المحاولة لاحقاً أو التواصل مع الدعم.'];
        }

        $now = now();
        $endsAt = $session->scheduled_at->clone()->addMinutes($session->duration_min);
        $joinableFrom = $session->scheduled_at->clone()->subMinutes(self::EARLY_JOIN_MINUTES);

        // seconds_until_joinable محسوب بساعة السيرفر: صفحة الانتظار تعدّ تنازلياً منه لا
        // من ساعة جهاز المستخدم (التي قد تتقدم دقيقة أو اثنتين فيظهر الزر ويُرفض الدخول).
        if ($now->lt($joinableFrom)) {
            return [
                'joinable' => false,
                'reason' => 'not_started',
                'seconds_until_joinable' => (int) ceil($now->diffInSeconds($joinableFrom)),
                'message' => 'لم تبدأ هذه الجلسة بعد، يُفتح الانضمام قبل موعدها بـ '.self::EARLY_JOIN_MINUTES.' دقائق.',
            ];
        }

        if ($now->gt($endsAt)) {
            return ['joinable' => false, 'message' => 'انتهت هذه الجلسة ولم تعد متاحة للانضمام.'];
        }

        if ($this->bbb->meetingExists($session->bbb_meeting_id)) {
            return ['joinable' => true, 'url' => $joinUrl];
        }

        // الغرفة قد لا تكون أُنشئت فعلاً على BBB من الأساس (مثال: بيانات اعتماد
        // BBB لم تكن مضبوطة بعد وقت جدولة الجلسة عبر CreateBbbRoomJob، أو فشل
        // استدعاء create وقتها لأي سبب عابر) — createBbbRoom لا يُعيد المحاولة
        // أبداً لجلسة معها bbb_meeting_id محفوظ سلفاً (يتوقف مبكراً)، فتبقى
        // الجلسة محظورة الانضمام إلى الأبد حتى لو أُصلح إعداد BBB لاحقاً. محاولة
        // إنشاء نفس الغرفة (نفس meetingId وكلمتَي المرور المحفوظتين — create آمن
        // التكرار على BBB لنفس meetingID) هنا مرة أخيرة قبل الاستسلام تجعل
        // الجلسة "تُشفى ذاتياً" بمجرد أن يصبح BBB متاحاً فعلاً، بلا أي تدخل يدوي.
        // كلمتا المرور قد تكونان null لجلسة قديمة جداً أُنشئت قبل حفظهما — لا
        // يصح استدعاء createMeeting بمعاملات ناقصة (تعطي TypeError صريحاً بدل
        // false هادئة)، فنتخطى إعادة المحاولة حينها ونسقط مباشرة لرسالة الفشل.
        if ($session->bbb_attendee_pw && $session->bbb_moderator_pw && $this->bbb->createMeeting(
            $session->bbb_meeting_id,
            "TAALAM Session #{$session->id}",
            $session->bbb_attendee_pw,
            $session->bbb_moderator_pw,
            $this->bbbDurationMinutes($session),
            $this->bbbExpireIfNoUserJoinedMinutes($session),
        )) {
            return ['joinable' => true, 'url' => $joinUrl];
        }

        return ['joinable' => false, 'message' => 'تعذّر الوصول إلى غرفة الجلسة حالياً، يرجى المحاولة خلال لحظات أو التواصل مع الدعم.'];
    }

    /**
     * عدّاد duration في BBB يبدأ من لحظة create لا من موعد الجلسة، فنمرّر الوقت
     * المتبقي حتى نهايتها المجدولة (scheduled_at + duration_min) — فتُغلق الغرفة
     * عند نهاية الجلسة تماماً مهما كان وقت إنشائها (مسبقاً، أو عند أول انضمام مبكر).
     */
    private function bbbDurationMinutes(ClassSession $session): int
    {
        $endsAt = $session->scheduled_at->clone()->addMinutes($session->duration_min);

        return max(1, (int) ceil(now()->diffInSeconds($endsAt, false) / 60));
    }

    /**
     * غرفة تُنشأ قرب موعدها تبقى حتى نهايته وإن لم يدخلها أحد بعد (بدل حذف BBB لها بعد
     * 5 دقائق). غرفة تُنشأ مبكراً (وقت الحجز) تبقى على افتراضي BBB — لا نُبقيها أياماً
     * على الخادم؛ prewarmUpcomingRooms يعيد إنشاءها قبل الموعد.
     */
    private function bbbExpireIfNoUserJoinedMinutes(ClassSession $session): int
    {
        if (now()->diffInMinutes($session->scheduled_at, false) > self::PREWARM_MINUTES) {
            return 0;
        }

        return $this->bbbDurationMinutes($session);
    }

    public function markPresent(SessionAttendee $attendee): SessionAttendee
    {
        $attendee->update([
            'attendance' => 'present',
            'joined_at' => $attendee->joined_at ?? now(),
        ]);

        $this->syncUsageForSessions([$attendee->class_session_id]);

        return $attendee->fresh();
    }

    /**
     * غياب الطالب. إشعار مسبق ≥ advance_notice_hours (6 افتراضياً) → excused ولا تُحتسب
     * من رصيده. أقل من ذلك (أو بلا إشعار) → absent وتُحتسب من رصيده.
     */
    public function recordStudentAbsence(SessionAttendee $attendee, ?Carbon $notifiedAt = null, ?string $reason = null): SessionAttendee
    {
        $attendee->loadMissing('session');
        $session = $attendee->session;

        $advanceHours = (int) $this->settings->get('advance_notice_hours', 6);
        $hasEnoughNotice = $notifiedAt !== null
            && $notifiedAt->diffInHours($session->scheduled_at) >= $advanceHours;

        if ($hasEnoughNotice) {
            $attendee->update([
                'attendance' => 'excused',
                'absence_notified_at' => $notifiedAt,
                'absence_reason' => $reason,
                'deducted_from_balance' => false,
            ]);

            return $attendee->fresh();
        }

        $attendee->update([
            'attendance' => 'absent',
            'absence_reason' => $reason,
            'deducted_from_balance' => true,
        ]);

        $this->syncUsageForSessions([$attendee->class_session_id]);

        return $attendee->fresh();
    }

    /**
     * غياب المعلم: الجلسة no_show_teacher، الطلاب لا يخسرون من رصيدهم، تُنشأ جلسة
     * تعويضية مجانية تلقائياً (بحاجة لإعادة جدولة لاحقاً عبر RescheduleService)،
     * ويزداد عداد غياب المعلم — مع تحذير/تعليق تلقائي عند بلوغ العتبة.
     */
    public function recordTeacherNoShow(ClassSession $session, ?string $notes = null): ClassSession
    {
        $session->update(['status' => 'no_show_teacher']);
        $session->loadMissing(['teacher', 'attendees']);

        foreach ($session->attendees as $attendee) {
            $attendee->update([
                'attendance' => 'excused',
                'deducted_from_balance' => false,
            ]);
        }

        $this->createMakeupSession($session);

        $teacher = $session->teacher;
        $teacher->update(['no_show_count' => $teacher->no_show_count + 1]);

        $warnThreshold = (int) $this->settings->get('teacher_no_show_warning_threshold', 1);
        $suspendThreshold = (int) $this->settings->get('teacher_no_show_suspend_threshold', 3);

        if ($teacher->no_show_count >= $suspendThreshold && $teacher->status !== 'suspended') {
            $teacher->update(['status' => 'suspended']);
            $this->audit(
                'teacher.suspended',
                $teacher,
                [],
                ['status' => 'suspended', 'no_show_count' => $teacher->no_show_count],
                $notes ?? 'تعليق تلقائي بعد تجاوز الحد الأقصى لمرات غياب المعلم',
            );
        } elseif ($teacher->no_show_count >= $warnThreshold) {
            $this->audit(
                'teacher.no_show_warning',
                $teacher,
                [],
                ['no_show_count' => $teacher->no_show_count],
            );
        }

        return $session->fresh(['attendees']);
    }

    /**
     * جلسة تعويضية يدوية من الأدمن — فقط لجلسة انتهت وحسم الحضور التلقائي أن المعلم غاب
     * عنها (teacher_absent) أو حضر ولم يدخلها أي طالب (student_no_show). جلسة عُقدت فعلاً
     * لا تُعوَّض. تعويضية واحدة لكل جلسة؛ إن غاب عنها أحد أيضاً تُعوَّض هي بدورها بنفس
     * الشروط. الموعد يحدده الأدمن: مستقبلي، بلا تعارض للمعلم أو أي طالب مدفوع.
     */
    public function scheduleMakeupByAdmin(ClassSession $original, User $admin, Carbon $scheduledAt, ?string $notes = null, ?int $approvedRequestId = null): ClassSession
    {
        $compensable = [ClassSession::OUTCOME_TEACHER_ABSENT, ClassSession::OUTCOME_STUDENT_NO_SHOW];

        if ($original->status !== 'completed' || ! in_array($original->attendance_outcome, $compensable, true)) {
            throw ValidationException::withMessages([
                'session' => ['يمكن إنشاء جلسة تعويضية فقط لجلسة منتهية غاب عنها المعلم أو لم يحضرها أي طالب'],
            ]);
        }

        return $this->scheduleMakeup($original, $admin, $scheduledAt, $notes, byAgreement: false, approvedRequestId: $approvedRequestId);
    }

    /**
     * التعويضية باتفاق الطرفين (المسار التلقائي في RescheduleService::respond): الطرف الآخر وافق
     * على الموعد المقترح. السياسة: التعويض المجاني لغياب المعلم وحده — غياب الطالب لا يُعوَّض إلا
     * باستثناء من الأدمن (scheduleMakeupByAdmin).
     */
    public function scheduleMakeupByAgreement(ClassSession $original, User $acceptedBy, Carbon $scheduledAt, int $requestId): ClassSession
    {
        if (! self::isEligibleForMakeupRequest($original)) {
            throw ValidationException::withMessages([
                'session' => ['التعويض متاح فقط لجلسة منتهية غاب عنها المعلم ولم تُنشأ لها تعويضية'],
            ]);
        }

        return $this->scheduleMakeup($original, $acceptedBy, $scheduledAt, null, byAgreement: true, approvedRequestId: $requestId);
    }

    /**
     * شروط طلب التعويضية من الطالب/المعلم: جلسة فردية منتهية غاب عنها المعلم (teacher_absent)،
     * حجزها ما زال مدفوعاً، بلا تعويضية سابقة. الجماعية والدورات وغياب الطالب تبقى للأدمن.
     * الحجز المنتهي/الملغى لا يُعوَّض تلقائياً — scheduleMakeup يرفضه أصلاً (لا طالب مدفوع).
     */
    public static function isEligibleForMakeupRequest(ClassSession $session): bool
    {
        $booking = $session->loadMissing('booking.package')->booking;

        return $session->status === 'completed'
            && $session->attendance_outcome === ClassSession::OUTCOME_TEACHER_ABSENT
            && $session->course_id === null
            && $booking?->package?->session_format !== 'group'
            && in_array($booking?->status, ClassSession::PAID_BOOKING_STATUSES, true)
            && ! $session->makeupSessions()->exists();
    }

    private function scheduleMakeup(ClassSession $original, User $actor, Carbon $scheduledAt, ?string $notes, bool $byAgreement, ?int $approvedRequestId): ClassSession
    {

        if ($original->makeupSessions()->exists()) {
            throw ValidationException::withMessages([
                'session' => ['لهذه الجلسة جلسة تعويضية بالفعل'],
            ]);
        }

        if ($scheduledAt->lte(now())) {
            throw ValidationException::withMessages([
                'scheduled_at' => ['يجب أن يكون موعد الجلسة التعويضية في المستقبل'],
            ]);
        }

        $paidAttendees = $original->attendees()->with('student.user');
        ClassSession::constrainToPaidAttendee($paidAttendees);
        $students = $paidAttendees->get()->pluck('student')->filter()->unique('id');

        if ($students->isEmpty()) {
            throw ValidationException::withMessages([
                'session' => ['لا يوجد في هذه الجلسة طالب باشتراك مدفوع لتعويضه'],
            ]);
        }

        foreach ($students as $student) {
            $this->conflicts->assertNoConflict($student, $original->teacher_id, [$scheduledAt], $original->duration_min);
        }

        $makeup = DB::transaction(function () use ($original, $actor, $scheduledAt, $notes, $byAgreement, $approvedRequestId) {
            $makeup = $this->createMakeupSession($original, $scheduledAt);

            $this->audit($byAgreement ? 'session.makeup_created_by_agreement' : 'session.makeup_created', $makeup, [], [
                'makeup_for_session_id' => $original->id,
                'attendance_outcome' => $original->attendance_outcome,
                'scheduled_at' => $scheduledAt->toDateTimeString(),
            ], $notes, $actor->id);

            // أي طلب موعد تعويضي آخر معلّق على هذه الجلسة لم يعد له معنى — التعويضية أُنشئت
            RescheduleRequest::where('class_session_id', $original->id)
                ->where('type', RescheduleRequest::TYPE_MAKEUP)
                ->where('status', 'pending')
                ->when($approvedRequestId, fn ($q) => $q->whereKeyNot($approvedRequestId))
                ->update([
                    'status' => 'rejected',
                    'rejection_reason' => 'أُنشئت الجلسة التعويضية بالفعل',
                    'reviewed_by' => $byAgreement ? null : $actor->id,
                    'reviewed_at' => now(),
                ]);

            return $makeup;
        });

        $original->loadMissing('teacher.user');

        collect([$original->teacher?->user])
            ->merge($students->map(fn ($student) => $student->user))
            ->filter()
            ->unique('id')
            ->each(fn (User $party) => $this->notifications->send(
                $party,
                new MakeupSessionScheduled($original->scheduled_at, $scheduledAt, $notes, $byAgreement),
                'session.makeup_created',
            ));

        return $makeup->fresh();
    }

    /**
     * الجلسة التعويضية كانت تُنشأ بلا أي سطر حضور وبلا غرفة BBB: لا يراها أي طالب
     * (visibleTo تشترط سطر حضور)، ولا يمكن لأحد الانضمام إليها — ومع ذلك يحوّلها
     * completeEndedSessions إلى completed بعد موعدها فتُحتسب ضمن مستحقات المعلم.
     * تُنسخ الآن أسطر حضور الجلسة الأصلية (بنفس الحجز/التسجيل، بحالة registered)،
     * وتُنشأ غرفتها فوراً إن كانت الأصلية مدفوعة أصلاً (لها غرفة)؛ غير ذلك يلتقطها
     * createMissingRooms بمجرد اكتمال الدفع.
     */
    public function createMakeupSession(ClassSession $original, ?Carbon $scheduledAt = null): ClassSession
    {
        $makeup = ClassSession::create([
            'booking_id' => $original->booking_id,
            'course_id' => $original->course_id,
            'teacher_id' => $original->teacher_id,
            'sequence_no' => $original->sequence_no,
            'scheduled_at' => $scheduledAt ?? $original->scheduled_at->copy()->addWeek(),
            'duration_min' => $original->duration_min,
            'status' => 'scheduled',
            'is_makeup' => true,
            'makeup_for_session_id' => $original->id,
        ]);

        // المدفوع فقط — سطر حضور الحجز المنتهي/الملغى يبقى على الأصلية ولا حق له في تعويض
        $paidAttendees = $original->attendees();
        ClassSession::constrainToPaidAttendee($paidAttendees);

        foreach ($paidAttendees->get() as $attendee) {
            SessionAttendee::create([
                'class_session_id' => $makeup->id,
                'student_id' => $attendee->student_id,
                'booking_id' => $attendee->booking_id,
                'enrollment_id' => $attendee->enrollment_id,
                'attendance' => 'registered',
            ]);
        }

        if ($original->bbb_meeting_id) {
            CreateBbbRoomJob::dispatch($makeup->id)->afterCommit();
        }

        // الأصلية لم تعد تُحتسب من الرصيد — التعويضية تُحتسب بدلها حين تُغلق
        $this->syncUsageForSessions([$original->id]);

        return $makeup;
    }

    /**
     * شبكة أمان دورية (CreateMissingBbbRoomsJob): أي جلسة قادمة مدفوعة فعلاً (طالب
     * واحد على الأقل حجزه/تسجيله مؤكَّد) لكن بلا غرفة BBB — لأي مسار لم يُنشئ غرفتها
     * (حجز يدوي أو مجموعة أو تعويضية قبل إصلاحها، أو أي مسار مستقبلي يُنسى فيه ذلك)
     * — تُنشأ غرفتها هنا، فيظهر رابطها ويصل تذكيرها كأي جلسة أخرى. جلسات pending_payment
     * مستبعدة عمداً: الرابط ينتظر الدفع.
     */
    public function createMissingRooms(int $limit = 100): int
    {
        $sessions = ClassSession::query()
            ->where('status', 'scheduled')
            ->whereNull('bbb_meeting_id')
            ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) > ?', [now()])
            ->whereHas('attendees', fn ($a) => ClassSession::constrainToPaidAttendee($a))
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get();

        foreach ($sessions as $session) {
            $this->createBbbRoom($session);
        }

        return $sessions->count();
    }

    /**
     * كل دقيقة (PrewarmBbbRoomsJob): تجهيز غرف الجلسات التي تبدأ خلال PREWARM_MINUTES
     * أو الجارية الآن على BBB، فتكون جاهزة لحظة الضغط على "انضمام" — بدل أن يُنشئها
     * أول من يضغط ثم يُحوَّل قبل جاهزيتها. غرفة موجودة تُترك كما هي (فحص واحد فقط).
     *
     * جلسة انضمّ إليها أحد (session_join_logs) لا تُجهَّز: غرفتها إن اختفت فإما أنهاها
     * المعلم عمداً ("إنهاء الاجتماع للجميع" — status تبقى scheduled حتى نهاية الموعد)
     * فلا يصح فتحها تلقائياً للطلاب، أو خرج الجميع فحذفها BBB — وحينها يعيد resolveJoinUrl
     * إنشاءها عند أول ضغطة "انضمام" كما قبل. الحالة تُقرأ من القاعدة لا من BBB، لأن BBB
     * ينسى الاجتماع المنتهي بعد قليل فيبدو كأنه لم يُنشأ أصلاً.
     *
     * فشل create لـ PREWARM_MAX_CONSECUTIVE_FAILURES جلسات متتالية: نسأل BBB مرة واحدة
     * إن كان يستجيب أصلاً. معطّل/معلّق ← نتوقف عن بقية الجلسات في هذه الدورة بدل انتظار
     * مهلة كل طلب (فيبقى التشغيل دون --timeout الـ worker)؛ الدورة التالية بعد دقيقة، وزر
     * الانضمام احتياط. يستجيب ← الفشل يخص تلك الجلسات بعينها، فنكمل — وإلا فأقدم جلستين
     * عالقتين (مرتبتين أولاً في كل دورة) تمنعان تجهيز كل ما بعدهما حتى ينتهي موعدهما.
     *
     * BBB بطيء لكنه يستجيب لا يوقفه شيء مما سبق، فلا تبدأ الدورة جلسة جديدة بعد
     * PREWARM_TIME_BUDGET_SECONDS — يُقتل الـ worker بعد 90 ثانية فيبقى قفل ShouldBeUnique
     * دقائق بلا تجهيز، وتتأخر التذكيرات خلفه. الباقي للدورة التالية بعد دقيقة.
     */
    public function prewarmUpcomingRooms(): int
    {
        $sessions = ClassSession::query()
            ->where('status', 'scheduled')
            ->whereNotNull('bbb_meeting_id')
            ->whereNotNull('bbb_attendee_pw')
            ->whereNotNull('bbb_moderator_pw')
            ->where('scheduled_at', '<=', now()->addMinutes(self::PREWARM_MINUTES))
            ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) > ?', [now()])
            ->whereHas('attendees', fn ($a) => ClassSession::constrainToPaidAttendee($a))
            // انضمام ضمن نافذة الموعد الحالي فقط (كـ attendanceOutcome) — جلسة نُقل موعدها
            // بعد انضمام مبكر (تغيير الموعد مسموح حتى scheduled_at) تبقى سجلاتها القديمة.
            ->whereDoesntHave('joinLogs', fn ($q) => $q->whereRaw(
                'session_join_logs.last_joined_at >= DATE_SUB(class_sessions.scheduled_at, INTERVAL ? MINUTE)',
                [self::EARLY_JOIN_MINUTES],
            ))
            ->orderBy('scheduled_at')
            ->get();

        $created = 0;
        $consecutiveFailures = 0;
        $deadline = now()->addSeconds(self::PREWARM_TIME_BUDGET_SECONDS);

        foreach ($sessions as $session) {
            if (now()->gte($deadline)) {
                Log::warning('bbb.prewarm_time_budget_exceeded', ['session_id' => $session->id, 'created' => $created]);

                break;
            }

            if ($this->bbb->meetingExists($session->bbb_meeting_id)) {
                continue;
            }

            if ($this->bbb->createMeeting(
                $session->bbb_meeting_id,
                "TAALAM Session #{$session->id}",
                $session->bbb_attendee_pw,
                $session->bbb_moderator_pw,
                $this->bbbDurationMinutes($session),
                $this->bbbExpireIfNoUserJoinedMinutes($session),
            )) {
                $created++;
                $consecutiveFailures = 0;

                continue;
            }

            if (++$consecutiveFailures < self::PREWARM_MAX_CONSECUTIVE_FAILURES) {
                continue;
            }

            if (! $this->bbb->isReachable()) {
                Log::warning('bbb.prewarm_stopped_early', ['session_id' => $session->id, 'created' => $created]);

                break;
            }

            $consecutiveFailures = 0;
        }

        return $created;
    }

    /**
     * رصيد الحجز (bookings.sessions_used/remaining) يُعاد اشتقاقه كاملاً من جلساته بدل زيادته
     * جلسة جلسة — فتصحيح الحضور لاحقاً (recomputeCompletedOutcome) أو إنشاء تعويضية يصحّحه، ولا
     * تُحتسب جلسة مرتين. المستهلَك: كل جلسة أُغلقت (completed، أو no_show_student القديمة) إلا
     * غياب المعلم، أو سُجّل فيها حضور/غياب يدوي مخصوم، والجلسة التي لها تعويضية تُحتسب تعويضيتها
     * بدلها. غياب الطالب يُحتسب.
     *
     * باستهلاك كل الجلسات يصير الحجز المدفوع completed (نسبة الاستخدام 100% وحالة "مكتمل")، ويعود
     * confirmed إن صُحّح حضور فنقص المستهلَك. تسجيلات الدورات (enrollments) لا رصيد لها في المخطط.
     */
    public function syncBookingUsage(Booking $booking): void
    {
        // نسخة المستدعي قد تكون قديمة (مزامنة أخرى عدّلت الصف) — فيظن update أن لا تغيير فلا يحفظ
        $booking->refresh();

        // الملغى/المنتهي/غير المدفوع ليس اشتراكاً — يبقى صفّه كما هو (سطر حضوره يبقى بعد إلغائه)
        if (! in_array($booking->status, ClassSession::PAID_BOOKING_STATUSES, true)) {
            return;
        }

        $closedAndConsumed = fn ($s) => $s
            ->where(fn ($c) => $c->where('status', 'completed')
                ->where(fn ($o) => $o->whereNull('attendance_outcome')
                    ->orWhere('attendance_outcome', '!=', ClassSession::OUTCOME_TEACHER_ABSENT)))
            ->orWhere('status', 'no_show_student');

        $used = SessionAttendee::query()
            ->where('booking_id', $booking->id)
            // تسجيل يدوي صريح (markPresent/recordStudentAbsence) يُحتسب ولو قبل إغلاق الجلسة
            ->where(fn ($a) => $a->where('attendance', 'present')
                ->orWhere('deducted_from_balance', true)
                ->orWhereHas('session', $closedAndConsumed))
            ->whereHas('session', fn ($s) => $s->whereDoesntHave('makeupSessions'))
            ->count();

        $used = min($used, $booking->sessions_total);

        // احتياط لبيانات شاذة (جلسات أكثر من sessions_total): لا "مكتمل" وله جلسة لم تُعقد ولم تُحتسب بعد
        $hasPendingSession = SessionAttendee::where('booking_id', $booking->id)
            ->where('attendance', '!=', 'present')
            ->where('deducted_from_balance', false)
            ->whereHas('session', fn ($s) => $s->where('status', 'scheduled'))
            ->exists();
        $isFinished = $booking->sessions_total > 0 && $used >= $booking->sessions_total && ! $hasPendingSession;

        $status = match (true) {
            $isFinished && in_array($booking->status, ['confirmed', 'active'], true) => 'completed',
            ! $isFinished && $booking->status === 'completed' => 'confirmed',
            default => $booking->status,
        };

        $booking->update([
            'sessions_used' => $used,
            'sessions_remaining' => $booking->sessions_total - $used,
            'status' => $status,
        ]);
    }

    /** @param  iterable<int>  $sessionIds */
    private function syncUsageForSessions(iterable $sessionIds): void
    {
        $bookingIds = SessionAttendee::whereIn('class_session_id', collect($sessionIds)->all())
            ->whereNotNull('booking_id')
            ->distinct()
            ->pluck('booking_id');

        Booking::whereIn('id', $bookingIds)->get()->each(fn (Booking $booking) => $this->syncBookingUsage($booking));
    }

    /**
     * لا شيء آخر في النظام يُحوّل جلسة إلى 'completed' فعلياً بمجرد انتهاء وقتها
     * — تبقى status='scheduled' إلى الأبد سواء حضر الطالب أو غاب (markPresent/
     * recordStudentAbsence يُحدّثان رصيد الحجز فقط، لا حالة الجلسة نفسها). هذا
     * يكسر ثلاثة أجزاء تعتمد حرفياً على status='completed': توليد المستحقات
     * المالية (PayoutService::generateForPeriod يرفض دائماً "لا توجد جلسات
     * مكتملة" لأن لا جلسة تحمل هذه القيمة فعلياً)، تقييم الجلسة (ReviewService)،
     * ومنع تغيير موعد جلسة منتهية (RescheduleService، الذي أضاف فحصاً زمنياً
     * مستقلاً تحسّباً لهذا بالضبط). تُستدعى دورياً (CompleteEndedSessionsJob).
     *
     * الحالة تبقى 'completed' لكل جلسة منتهية كما كانت (لا أثر ظاهر للطالب/المعلم)، لكن
     * تُحسم معها نتيجة الحضور التلقائي من session_join_logs ونسبة مستحق المعلم منها
     * (راجع attendanceOutcome)، ولغياب الطلاب مبلغ التعويض (نسبة الإعداد من قيمة الجلسة) — يُثبَّتان
     * لحظتها فلا يغيّر تعديل الإعداد لاحقاً جلسات سابقة. سجل الانضمام لا يُكتب إلا ضمن نافذة الجلسة (resolveJoinUrl)، فهو
     * نهائي بمجرد انتهاء وقتها.
     *
     * جلسة بلا أي حاضر باشتراك مدفوع (حجز expired/cancelled/غير مدفوع — سطر الحضور يبقى
     * بعد إلغائه) تُغلق بنتيجة no_paid_attendee ونسبة صفر، قبل أي فحص دخول، حتى لا يُصرف
     * للمعلم مستحق عن اشتراك لم يُدفع ثمنه (ولا كاملاً عبر untracked). جلسة بلا أي سطر
     * حضور (بيانات قديمة) يُرجَع فيها لحجزها المالك — نفس احتياط PayoutService.
     */
    public function completeEndedSessions(): int
    {
        $trackedSince = SessionJoinLog::trackingStartedAt();
        $noShowCompensationPercent = (float) $this->settings->get('student_no_show_teacher_compensation_percent', 0);
        $lateMinutes = (int) $this->settings->get('student_no_show_after_minutes', 20);
        $completed = 0;

        $this->withOutcomeContext(ClassSession::query())
            ->where('status', 'scheduled')
            ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) < ?', [now()])
            ->chunkById(200, function ($sessions) use ($trackedSince, $noShowCompensationPercent, $lateMinutes, &$completed) {
                $closed = [];

                foreach ($sessions as $session) {
                    if (ClassSession::whereKey($session->id)
                        ->where('status', 'scheduled')
                        ->update(['status' => 'completed'] + $this->outcomeAttributes($session, $trackedSince, $noShowCompensationPercent, $lateMinutes))) {
                        $closed[] = $session->id;
                    }
                }

                $completed += count($closed);
                $this->syncUsageForSessions($closed);
            });

        return $completed;
    }

    /**
     * إعادة حسم نتيجة حضور جلسة مكتملة بعد تسجيل الأدمن حضوراً متأخراً (SessionJoinLogService::recordByAdmin)
     * — بنفس قواعد completeEndedSessions. إن لم تتغير النتيجة تبقى القيم المثبَّتة كما هي (نسبة
     * التعويض وقت الإغلاق)، وإلا تُحسب من جديد بالإعداد الحالي.
     */
    public function recomputeCompletedOutcome(ClassSession $session): void
    {
        $session = $this->withOutcomeContext(ClassSession::query())->whereKey($session->id)->where('status', 'completed')->first();

        if (! $session) {
            return;
        }

        $attributes = $this->outcomeAttributes(
            $session,
            SessionJoinLog::trackingStartedAt(),
            (float) $this->settings->get('student_no_show_teacher_compensation_percent', 0),
            (int) $this->settings->get('student_no_show_after_minutes', 20),
        );

        if ($attributes['attendance_outcome'] === $session->attendance_outcome) {
            return;
        }

        $old = $session->only(array_keys($attributes));
        $session->update($attributes);
        $this->syncUsageForSessions([$session->id]);

        $this->audit('session.attendance_outcome_recomputed', $session, $old, $attributes);
    }

    /** سجلات الانضمام وأعلام الدفع التي يحتاجها outcomeAttributes — استعلام واحد لكل دفعة */
    private function withOutcomeContext($query)
    {
        return $query
            ->with('joinLogs')
            ->withExists([
                'attendees as has_paid_attendee' => fn ($q) => ClassSession::constrainToPaidAttendee($q),
                'attendees as has_any_attendee',
                'booking as has_paid_booking' => fn ($q) => $q->whereIn('status', ClassSession::PAID_BOOKING_STATUSES),
                'booking as is_free_booking' => fn ($q) => $q->whereHas('package', fn ($p) => $p->where('student_price', '<=', 0)),
                'booking as is_excluded_from_payouts' => fn ($q) => $q->where('excluded_from_payouts', true),
            ]);
    }

    /**
     * نتيجة الحضور ونسبة مستحق المعلم وتعويض غياب الطلاب لجلسة منتهية (محمّلة بـ withOutcomeContext).
     *
     * @return array{attendance_outcome: string, teacher_payout_percent: ?int, teacher_compensation_amount: ?float, teacher_compensation_percent: ?float}
     */
    private function outcomeAttributes(ClassSession $session, ?Carbon $trackedSince, float $noShowCompensationPercent, int $lateMinutes): array
    {
        $isPaid = $session->has_any_attendee ? $session->has_paid_attendee : $session->has_paid_booking;

        $outcome = $isPaid
            ? $this->attendanceOutcome($session, $trackedSince, $lateMinutes)
            : ClassSession::OUTCOME_NO_PAID_ATTENDEE;

        // غياب الطلاب: نسبة من قيمة الجلسة مرة واحدة بدل مستحقها، يتحمّلها هامش المنصة.
        // لا تعويض عن جلسة تعويضية — يُصرف مرة واحدة على الأصلية لكل سلسلة تعويض.
        // ولا عن جلسة باقة مجانية — لا مستحق للمعلم عنها أصلاً فلا شيء يُعوَّض.
        // ولا عن جلسة باقة حملة — المعلم يأخذ عنها راتباً ثابتاً لا مستحقاً لكل جلسة
        $compensated = $outcome === ClassSession::OUTCOME_STUDENT_NO_SHOW && ! $session->is_makeup && ! $session->is_free_booking && ! $session->is_excluded_from_payouts;
        $compensation = $compensated
            ? round(($this->payouts->sessionValues(collect([$session]))[$session->id] ?? 0.0) * $noShowCompensationPercent / 100, 2)
            : null;

        return [
            'attendance_outcome' => $outcome,
            'teacher_payout_percent' => match ($outcome) {
                ClassSession::OUTCOME_STUDENT_NO_SHOW,
                ClassSession::OUTCOME_TEACHER_ABSENT,
                ClassSession::OUTCOME_NO_PAID_ATTENDEE => 0,
                ClassSession::OUTCOME_UNTRACKED => null,
                default => 100,
            },
            'teacher_compensation_amount' => $compensation,
            'teacher_compensation_percent' => $compensated ? $noShowCompensationPercent : null,
        ];
    }

    /**
     * الحضور التلقائي فقط: "دخل" = له سجل في session_join_logs آخر انضمام فيه ضمن نافذة
     * الجلسة الحالية (يُستبعد سجل من موعد سابق قبل تغيير الموعد). attendance اليدوي
     * (ومنه excused) لا يدخل هنا — إلغاء الطالب الفعلي يتم بتغيير موعد الجلسة عبر الأدمن.
     *
     * المعلم والطالب على نفس المهلة: يُعدّ حاضراً فقط من دخل خلال أول $lateMinutes دقيقة من بدء
     * الجلسة (student_no_show_after_minutes). المعلم لم يدخل حتى المهلة → غياب المعلم (لا مستحق)،
     * ولو دخل بعدها وحضر الطلاب. دخل المعلم في المهلة ولم يدخل أي طالب حتى المهلة → غياب الطلاب
     * (تعويض ثابت للمعلم)، ولو دخل طالب بعدها.
     */
    private function attendanceOutcome(ClassSession $session, ?Carbon $trackedSince, int $lateMinutes): string
    {
        if ($trackedSince === null || $session->scheduled_at->lt($trackedSince)) {
            return ClassSession::OUTCOME_UNTRACKED;
        }

        $windowStart = $session->scheduled_at->clone()->subMinutes(self::EARLY_JOIN_MINUTES);
        $windowEnd = $session->scheduled_at->clone()->addMinutes($session->duration_min);
        $deadline = $session->scheduled_at->clone()->addMinutes($lateMinutes);

        $joinedOnTime = fn (string $role) => $session->joinLogs->contains(fn (SessionJoinLog $log) => $log->role === $role
            && $log->last_joined_at->between($windowStart, $windowEnd)
            && $this->firstJoinInWindow($log, $windowStart)->lte($deadline));

        if (! $joinedOnTime('teacher')) {
            return ClassSession::OUTCOME_TEACHER_ABSENT;
        }

        return $joinedOnTime('student') ? ClassSession::OUTCOME_ATTENDED : ClassSession::OUTCOME_STUDENT_NO_SHOW;
    }

    /**
     * أول دخول ضمن نافذة الجلسة الحالية. السجل واحد لكل مستخدم في الجلسة (أول وآخر دخول فقط)، فإن
     * كان أول دخول من موعد سابق قبل تغيير الموعد لا يُعرف أول دخول في الموعد الحالي — يُؤخذ آخر
     * دخول (المعروف أنه ضمن النافذة)، وهو تقدير متأخر لا مبكر.
     */
    private function firstJoinInWindow(SessionJoinLog $log, Carbon $windowStart): Carbon
    {
        return $log->first_joined_at->gte($windowStart) ? $log->first_joined_at : $log->last_joined_at;
    }

    /**
     * تُستدعى دورياً (FetchSessionRecordingsJob) — تبحث عن جلسات أُنشئت غرفتها
     * فعلياً على BBB وانتهى موعدها لكن لم يُعثر على رابط تسجيلها بعد، وتستعلم
     * BBB دفعة واحدة (لا استعلام منفصل لكل جلسة) عن أي منها بات تسجيله جاهزاً
     * ومنشوراً. تتوقف عن محاولة جلسة تجاوز عمرها نافذة البحث (افتراضياً 14
     * يوماً عبر recording_lookup_window_days) كي لا تتراكم استعلامات BBB إلى
     * الأبد لجلسات لم يُسجَّل لها شيء أصلاً (فشل صامت، أو كانت قبل تفعيل
     * التسجيل). حذف BBB/ZcaleRight للتسجيلات بعد فترة الاحتفاظ لديهم (6 أشهر
     * حالياً) مسؤوليتهم وحدهم — لا شيء هنا يُخفي/يمسح recording_url بعدها.
     */
    public function fetchAvailableRecordings(): int
    {
        $windowDays = (int) $this->settings->get('recording_lookup_window_days', 14);

        $sessions = ClassSession::query()
            ->whereNotNull('bbb_meeting_id')
            ->whereNull('recording_url')
            ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) <= ?', [now()])
            ->where('scheduled_at', '>=', now()->subDays($windowDays))
            ->get(['id', 'bbb_meeting_id']);

        if ($sessions->isEmpty()) {
            return 0;
        }

        $urlsByMeetingId = $this->bbb->getRecordingUrls($sessions->pluck('bbb_meeting_id')->all());

        if (empty($urlsByMeetingId)) {
            return 0;
        }

        $updated = 0;

        foreach ($sessions as $session) {
            if (isset($urlsByMeetingId[$session->bbb_meeting_id])) {
                $session->update(['recording_url' => $urlsByMeetingId[$session->bbb_meeting_id]]);
                $updated++;
            }
        }

        return $updated;
    }

    /** BBB يقبل عدة meetingID في getRecordings، لكن رابط GET طويل جداً يُرفض — دفعات */
    private const REPORT_LOOKUP_CHUNK = 50;

    /**
     * روابط تقرير الجلسة PDF (BigBlueButtonService::getMeetingReports) للجلسات المنتهية.
     * يُولَّد التقرير مع معالجة التسجيل على BBB، فيُستقصى دورياً ضمن نافذة البحث كالتسجيل
     * (fetchAvailableRecordings)، وبلا نافذة لجلب تقارير الجلسات القديمة (sessions:fetch-bbb-reports).
     *
     * تُحفظ تقارير الاجتماعات التي تتقاطع مع موعد الجلسة فقط (من فتح الانضمام حتى نهايتها):
     * الغرفة تُنشأ على BBB عند الحجز فيغلقها بعد دقائق لأن أحداً لم يدخل، وبعد تغيير الموعد
     * يبقى اجتماع الموعد القديم — ولكل منها تقرير مستقل لا يخص الجلسة. ويُعاد فحص الجلسات
     * التي لها تقرير أيضاً، فتقرير الجلسة الفعلية قد يجهز بعد تقرير اجتماع سابق لها.
     */
    public function fetchAvailableReports(bool $withinLookupWindow = true): int
    {
        $windowDays = (int) $this->settings->get('recording_lookup_window_days', 14);
        $updated = 0;

        ClassSession::query()
            ->whereNotNull('bbb_meeting_id')
            ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) <= ?', [now()])
            ->when($withinLookupWindow, fn ($q) => $q->where('scheduled_at', '>=', now()->subDays($windowDays)))
            ->select(['id', 'bbb_meeting_id', 'scheduled_at', 'duration_min', 'bbb_report_urls'])
            ->chunkById(self::REPORT_LOOKUP_CHUNK, function ($sessions) use (&$updated) {
                $reports = $this->bbb->getMeetingReports($sessions->pluck('bbb_meeting_id')->all());

                foreach ($sessions as $session) {
                    if (! isset($reports[$session->bbb_meeting_id])) {
                        continue;
                    }

                    $windowStart = $session->scheduled_at->timestamp - self::EARLY_JOIN_MINUTES * 60;
                    $windowEnd = $session->scheduled_at->timestamp + $session->duration_min * 60;

                    $urls = collect($reports[$session->bbb_meeting_id])
                        ->filter(fn (array $report) => $report['end'] >= $windowStart && $report['start'] <= $windowEnd)
                        ->pluck('url')
                        ->values()
                        ->all();

                    if ($urls !== ($session->bbb_report_urls ?? [])) {
                        $session->update(['bbb_report_urls' => $urls]);
                        $updated++;
                    }
                }
            });

        return $updated;
    }
}
