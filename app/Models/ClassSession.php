<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ClassSession extends Model
{
    protected $fillable = [
        'booking_id',
        'course_id',
        'teacher_id',
        'sequence_no',
        'scheduled_at',
        'duration_min',
        'original_scheduled_at',
        'bbb_meeting_id',
        'bbb_attendee_pw',
        'bbb_moderator_pw',
        'join_url_student',
        'join_url_teacher',
        'reminder_sent_at',
        'recording_url',
        'bbb_report_urls',
        'status',
        'attendance_outcome',
        'teacher_payout_percent',
        'teacher_compensation_amount',
        'teacher_compensation_percent',
        'started_at',
        'ended_at',
        'cancellation_reason',
        'is_makeup',
        'makeup_for_session_id',
        'teacher_notes',
    ];

    /**
     * نتيجة الحضور التلقائي ونسبة مستحق المعلم شأن داخلي للأدمن والمستحقات — لا تظهر
     * للطالب/المعلم في أي استجابة تُسلسِل الجلسة كاملة (علاقات sessions داخل الحجز مثلاً).
     * ClassSessionResource يضيفها صراحة للأدمن فقط.
     */
    protected $hidden = [
        'attendance_outcome',
        'teacher_payout_percent',
        'teacher_compensation_amount',
        'teacher_compensation_percent',
        // رمز رابط تقييم الجودة — يُعرض صراحةً عبر ClassSessionResource لمن يحق له فقط
        'quality_rating_token',
        // تقرير BBB (أسماء ومدد حضور ومشاركة كل المشاركين) — للأدمن فقط عبر ClassSessionResource
        'bbb_report_urls',
    ];

    /** دخل المعلم وطالب واحد على الأقل — مستحق كامل */
    public const OUTCOME_ATTENDED = 'attended';

    /** دخل المعلم ولم يدخل أي طالب — تعويض بنسبة الإعداد من قيمتها (teacher_compensation_amount) بدل مستحقها */
    public const OUTCOME_STUDENT_NO_SHOW = 'student_no_show';

    /** لم يدخل المعلم خلال المهلة (student_no_show_after_minutes) — لا مستحق، ولو دخل بعدها */
    public const OUTCOME_TEACHER_ABSENT = 'teacher_absent';

    /** بدأت قبل بدء تسجيل الانضمام (SessionJoinLog::trackingStartedAt) — لا دليل حضور، تُحتسب كاملة */
    public const OUTCOME_UNTRACKED = 'untracked';

    /** لا حاضر باشتراك مدفوع (حجز منتهٍ/ملغى/غير مدفوع) — لا مستحق مهما كان الدخول */
    public const OUTCOME_NO_PAID_ATTENDEE = 'no_paid_attendee';

    protected function casts(): array
    {
        return [
            'teacher_payout_percent' => 'decimal:2',
            'teacher_compensation_amount' => 'decimal:2',
            'teacher_compensation_percent' => 'decimal:2',
            'scheduled_at' => 'datetime',
            'original_scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'is_makeup' => 'boolean',
            'bbb_report_urls' => 'array',
        ];
    }

    /**
     * رمز رابط تقييم جودة الجلسة (عشوائي، 48 حرفاً) — يُنشأ مرة واحدة عند أول حاجة إليه
     * (إرسال الطلب بعد انتهاء الجلسة، أو زر النسخ عند المعلم) ثم يبقى ثابتاً. الإسناد
     * مشروط بأن يكون فارغاً كي لا يولّد طلبان متزامنان رمزين مختلفين.
     */
    public function ensureQualityRatingToken(): string
    {
        if ($this->quality_rating_token) {
            return $this->quality_rating_token;
        }

        static::whereKey($this->id)->whereNull('quality_rating_token')->update(['quality_rating_token' => Str::random(48)]);

        $this->quality_rating_token = static::whereKey($this->id)->value('quality_rating_token');

        return $this->quality_rating_token;
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * منطقة الطالب الزمنية — يُفسَّر بها موعد يُدخله الأدمن ويُعرض له. جلسات الدورات
     * (بلا حجز) وحساب بلا منطقة → Asia/Dubai.
     */
    public function studentTimezone(): string
    {
        return $this->loadMissing('booking.student.user')->booking?->student?->user?->timezone ?? 'Asia/Dubai';
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function attendees()
    {
        return $this->hasMany(SessionAttendee::class);
    }

    public function qualityRatings(): HasMany
    {
        return $this->hasMany(SessionQualityRating::class);
    }

    /** سجل الانضمام (زر "انضم") — للعرض على الأدمن فقط، لا يدخل في أي منطق آخر */
    public function joinLogs()
    {
        return $this->hasMany(SessionJoinLog::class);
    }

    /** تقارير BBB بعد انتهاء كل اجتماع للجلسة — راجع SessionAttendanceReportService */
    public function attendanceReports()
    {
        return $this->hasMany(SessionAttendanceReport::class)->orderBy('started_at');
    }

    public function makeupForSession()
    {
        return $this->belongsTo(ClassSession::class, 'makeup_for_session_id');
    }

    public function makeupSessions()
    {
        return $this->hasMany(ClassSession::class, 'makeup_for_session_id');
    }

    public function rescheduleRequests()
    {
        return $this->hasMany(RescheduleRequest::class, 'class_session_id');
    }

    public function attachments()
    {
        return $this->hasMany(SessionAttachment::class, 'class_session_id');
    }

    /**
     * لا عمود student_id مباشر على الجدول (جلسة المجموعة لها طلاب متعددون) —
     * رؤية الطالب تُحدَّد عبر session_attendees. الأدمن يرى الكل، المعلم بـ teacher_id.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query;
        }

        if ($user->isTeacher()) {
            $teacherId = $user->loadMissing('teacher')->teacher?->id ?? 0;

            // جلسة انتهت صلاحية كل حجوزات/تسجيلات طلابها دون إكمال الدفع لن تُعقد
            // فعلياً — تُخفى من جدول المعلم كما تُخفى من جدول الطالب. تبقى ظاهرة ما
            // دام طالب واحد على الأقل له اشتراك قائم (يغطّي جلسة المجموعة التي دفع
            // بعض طلابها وبطل حجز آخرين)، وكذلك الجلسة التي لا حضور عليها بعد
            // (جلسة دورة قبل أي تسجيل مؤكَّد).
            return $query->where('teacher_id', $teacherId)
                ->where(fn ($q) => $q
                    ->whereDoesntHave('attendees')
                    ->orWhereHas('attendees', fn ($a) => self::constrainToLiveAttendee($a))
                );
        }

        if ($user->isStudent()) {
            $studentId = $user->loadMissing('student')->student?->id ?? 0;

            // جلسة الطالب تُحجب من قائمته فور بطلان حجزه/تسجيله المرتبط بها: انتهت
            // مهلة الدفع المؤقتة دون إكمال الدفع (expired/cancelled) أو أُلغي لاحقاً.
            // سطر الحضور يبقى في القاعدة لكنه لم يعد يمثّل اشتراكاً صالحاً، فلا مكان
            // للجلسة ضمن جلسات الطالب النشطة — الحجز/التسجيل نفسه يظل ظاهراً في
            // سجل الحجوزات. الفحص على حجز/تسجيل هذا الطالب تحديداً عبر سطر حضوره،
            // فلا يتأثر جدول جلسة المجموعة/الدورة المشتركة لبقية الطلاب الذين ما
            // زالت اشتراكاتهم صالحة.
            return $query->whereHas('attendees', function ($a) use ($studentId) {
                $a->where('student_id', $studentId);
                self::constrainToLiveAttendee($a);
            });
        }

        return $query->whereRaw('1 = 0');
    }

    /** حالات العرض لدى الطالب — كل جلسة تقع في واحدة فقط (scopeWhereDisplayStatus ↔ displayStatus) */
    public const DISPLAY_STATUSES = ['upcoming', 'reschedule_pending', 'attended', 'missed'];

    /** نتائج حضور جلسة منعقدة فعلاً — null لبيانات ما قبل تتبع الحضور */
    private const HELD_OUTCOMES = [self::OUTCOME_ATTENDED, self::OUTCOME_UNTRACKED];

    /** حالات خام لجلسة لم تُعقد (تسجيل يدوي قديم/إلغاء) — إلى جانب نتائج الغياب على completed */
    private const MISSED_STATUSES = ['cancelled', 'no_show_student', 'no_show_teacher'];

    /**
     * حالة العرض لدى الطالب، مشتقة من status + attendance_outcome + طلب تغيير موعد معلّق:
     * reschedule_pending: مجدولة وعليها طلب تغيير موعد بانتظار البت (يسبق الوقت).
     * upcoming: مجدولة ولم تنتهِ بعد. attended: انعقدت فعلاً — أو انتهى وقتها قبل أن يحسمها
     * CompleteEndedSessionsJob (دقيقة على الأكثر). missed: غاب المعلم/الطلاب، بلا اشتراك مدفوع، أو ملغاة.
     * طلب تعويض معلّق على جلسة فائتة لا يغيّر حالتها — تبقى missed.
     */
    public function displayStatus(bool $hasPendingRescheduleRequest): string
    {
        if ($this->status === 'scheduled') {
            if ($hasPendingRescheduleRequest) {
                return 'reschedule_pending';
            }

            return $this->scheduled_at?->clone()->addMinutes($this->duration_min)->isFuture() ? 'upcoming' : 'attended';
        }

        if (in_array($this->status, self::MISSED_STATUSES, true)) {
            return 'missed';
        }

        return $this->attendance_outcome === null || in_array($this->attendance_outcome, self::HELD_OUTCOMES, true)
            ? 'attended'
            : 'missed';
    }

    /**
     * سبب عدم انعقاد جلسة missed — شارة "لم تُعقد" لدى المعلم (يحدد مستحقه): teacher_absent،
     * student_no_show، no_paid_attendee، أو cancelled. السبب وحده، لا نسبة المستحق ولا مبلغه.
     */
    public function missedReason(): ?string
    {
        return match (true) {
            $this->status === 'no_show_teacher' => self::OUTCOME_TEACHER_ABSENT,
            $this->status === 'no_show_student' => self::OUTCOME_STUDENT_NO_SHOW,
            $this->status === 'cancelled' => 'cancelled',
            $this->displayStatus(false) === 'missed' => $this->attendance_outcome,
            default => null,
        };
    }

    /** نظير displayStatus على مستوى الاستعلام — فلتر "الجلسات" لدى الطالب والمعلم يطابق شارة كل صف حرفياً */
    public function scopeWhereDisplayStatus(Builder $query, string $displayStatus): Builder
    {
        $pendingRequest = fn ($r) => $r->where('status', 'pending');
        $endsAfterNow = fn ($q) => $q->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) > ?', [now()]);
        $held = fn ($q) => $q->whereNull('attendance_outcome')->orWhereIn('attendance_outcome', self::HELD_OUTCOMES);

        return match ($displayStatus) {
            'reschedule_pending' => $query->where('status', 'scheduled')->whereHas('rescheduleRequests', $pendingRequest),
            'upcoming' => $query->where('status', 'scheduled')->whereDoesntHave('rescheduleRequests', $pendingRequest)->where($endsAfterNow),
            'attended' => $query->where(fn ($q) => $q
                ->where(fn ($c) => $c->where('status', 'completed')->where($held))
                ->orWhere(fn ($s) => $s
                    ->where('status', 'scheduled')
                    ->whereDoesntHave('rescheduleRequests', $pendingRequest)
                    ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) <= ?', [now()]))),
            'missed' => $query->where(fn ($q) => $q
                ->whereIn('status', self::MISSED_STATUSES)
                ->orWhere(fn ($c) => $c->where('status', 'completed')->whereNotNull('attendance_outcome')->whereNotIn('attendance_outcome', self::HELD_OUTCOMES))),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * يقيّد استعلام session_attendees بالسطور التي ما زالت تمثّل اشتراكاً قائماً:
     * الحجز ليس expired/cancelled، والتسجيل ليس cancelled/withdrawn (وأي طرف غير
     * مرتبط أصلاً يُتجاوز). مشترك بين فرعَي الطالب والمعلم في scopeVisibleTo،
     * وبين ClassSessionPolicy::view أيضاً (نفس شرط "اشتراك قائم" بالضبط يحسم من
     * يملك حق مشاهدة/الانضمام لجلسة، لا فقط من يظهر في قائمة الجلسات).
     */
    public static function constrainToLiveAttendee(Builder|HasMany $attendees, bool $excludeLapsedHolds = false): void
    {
        $attendees
            ->where(fn ($q) => $q
                ->whereNull('booking_id')
                ->orWhereHas('booking', fn ($b) => $b->whereNotIn('status', ['expired', 'cancelled'])
                    // فحص التعارض/الأوقات المشغولة: حجز غير مدفوع انقضت مهلته لم يعد يحجز موعده
                    // ولو لم يحوّله المجدول إلى expired بعد (نفس شرط Booking::scopeOpen)
                    ->when($excludeLapsedHolds, fn ($b) => $b->where(fn ($h) => $h
                        ->where('status', '!=', 'pending_payment')
                        ->orWhereNull('hold_expires_at')
                        ->orWhere('hold_expires_at', '>', now()))))
            )
            ->where(fn ($q) => $q
                ->whereNull('enrollment_id')
                ->orWhereHas('enrollment', fn ($e) => $e->whereNotIn('status', ['cancelled', 'withdrawn']))
            );
    }

    /**
     * الحجوزات التي تُحتسب حصتها في مستحق كل جلسة (PayoutService) وعائد المنصة منها (TeacherSessionsReportService).
     * المنضم لاحقاً لمجموعة يُسجَّل في أصلية فاتته وفي تعويضيتها معاً (BookingService::sessionsFor)
     * — حصته تُصرف عن التعويضية وحدها: سطر حضوره في أصلية لها تعويضية، أُنشئ بعد بدئها،
     * لا يُحتسب. فلا يتجاوز مستحق المعلم من حجزه sessions_total جلسة.
     * جلسة لها أسطر حضور لكن لا حاضر محتسب فيها تُرجَع بمجموعة فارغة لا تُحذف — كي لا
     * يرجع المستدعي لحجزها المالك (احتياط الجلسات القديمة بلا أسطر حضور إطلاقاً).
     *
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, int>> [class_session_id => booking ids]
     */
    public static function payableBookingIdsBySession(\Illuminate\Support\Collection $sessions): \Illuminate\Support\Collection
    {
        $sessionsById = $sessions->keyBy('id');
        $hasMakeup = self::whereIn('makeup_for_session_id', $sessionsById->keys())
            ->pluck('makeup_for_session_id')
            ->flip();

        return SessionAttendee::whereIn('class_session_id', $sessionsById->keys())
            ->whereNotNull('booking_id')
            ->get(['class_session_id', 'booking_id', 'created_at'])
            ->groupBy('class_session_id')
            ->map(fn ($rows, $sessionId) => $rows
                ->reject(fn (SessionAttendee $row) => $hasMakeup->has($sessionId)
                    && $row->created_at->gt($sessionsById[$sessionId]->scheduled_at))
                ->pluck('booking_id')
                ->unique()
                ->values());
    }

    public const PAID_BOOKING_STATUSES = ['confirmed', 'active', 'completed'];

    public const PAID_ENROLLMENT_STATUSES = ['confirmed', 'in_progress', 'completed'];

    /**
     * أضيق من constrainToLiveAttendee: الاشتراك القائم يكفي لظهور الجلسة في القوائم،
     * أما الانضمام ورابط BBB والتذكير فتشترط اشتراكاً مدفوعاً فعلاً. حجز pending_payment
     * "قائم" لكنه غير مدفوع — وغرفة جلسة المجموعة تُنشأ فور دفع أي طالب آخر، فلو كفى
     * "القائم" لدخل غير الدافع مجاناً (أو احتفظ بالرابط الخام بعد انتهاء مهلته).
     */
    public static function constrainToPaidAttendee(Builder|HasMany $attendees): void
    {
        $attendees->where(fn ($q) => $q
            ->whereHas('booking', fn ($b) => $b->whereIn('status', self::PAID_BOOKING_STATUSES))
            ->orWhereHas('enrollment', fn ($e) => $e->whereIn('status', self::PAID_ENROLLMENT_STATUSES))
        );
    }

    /**
     * يضيف student_has_paid_access لكل جلسة في استعلام قائمة طالب (exists واحد ضمن
     * نفس الاستعلام) — كي لا يسأل ClassSessionResource عن كل جلسة على حدة.
     */
    public function scopeWithStudentPaidAccess(Builder $query, User $user): Builder
    {
        $studentId = $user->isStudent() ? $user->loadMissing('student')->student?->id : null;

        if ($studentId === null) {
            return $query;
        }

        return $query->withExists(['attendees as student_has_paid_access' => function ($a) use ($studentId) {
            $a->where('student_id', $studentId);
            self::constrainToPaidAttendee($a);
        }]);
    }

    public function studentHasPaidAccess(int $studentId): bool
    {
        if (array_key_exists('student_has_paid_access', $this->attributes)) {
            return (bool) $this->attributes['student_has_paid_access'];
        }

        $query = $this->attendees()->where('student_id', $studentId);
        self::constrainToPaidAttendee($query);

        return $query->exists();
    }
}
