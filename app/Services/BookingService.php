<?php

namespace App\Services;

use App\Jobs\CreateBbbRoomJob;
use App\Models\Booking;
use App\Models\Campaign;
use App\Models\ClassSession;
use App\Models\Enrollment;
use App\Models\Package;
use App\Models\Payment;
use App\Models\SessionAttendee;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\BookingExtensionPaymentRequested;
use App\Notifications\GuestTrialBookingStatus;
use App\Notifications\IndividualBookingConfirmed;
use App\Support\EmailNormalizer;
use App\Traits\LogsAuditEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingService
{
    use LogsAuditEvents;

    private const EXPIRED_PENDING_TEACHER_CONFIRMATION_REASON = 'انتهى وقت الجلسة المقترحة دون موافقة المعلم.';

    /** أقصى عدد جلسات في طلب تمديد واحد */
    public const MAX_EXTENSION_SESSIONS = 20;

    /** حالات الحجز الأصلي التي يُقبل تمديدها — مدفوع، قائماً كان أو مكتملاً */
    private const EXTENDABLE_STATUSES = ['confirmed', 'active', 'completed'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ScheduleConflictService $conflicts,
        private readonly CouponService $coupons,
        private readonly NotificationService $notifications,
        private readonly ConversationService $conversations,
        private readonly PackageAvailabilityService $availability,
        private readonly PricingService $pricing,
    ) {}

    /**
     * حجز فردي فوري — بلا موافقة المعلم. الطالب يختار موعداً مستقلاً لكل جلسة ($slots بعدد
     * sessions_count بالضبط، كل عنصر ['date' => 'Y-m-d', 'start_time' => 'H:i'] بمنطقته)
     * من الأوقات المتاحة، فتُنشأ الجلسات وينتقل الحجز للدفع (pending_payment) في نفس الطلب
     * والموعد محجوز له طوال مهلة الدفع. الباقة المجانية تُؤكَّد فوراً.
     *
     * الأوقات المسموحة حسب نوع الباقة:
     * - حملة: النوافذ التي حددها الأدمن.
     * - بأوقات (نطاق/ساعات محددة): أوقات الباقة نفسها (PackageAvailabilityService).
     * - أيام فقط (القديمة): أيام الباقة + ساعات توفّر المعلم العامة.
     *
     * طلبات pending_teacher_confirmation القديمة (قبل الحجز الفوري) تبقى تمر عبر
     * approveIndividualRequest/rejectIndividualRequest حتى تنتهي.
     *
     * $timezone: المنطقة التي اختيرت بها المواعيد صراحةً — بلاها منطقة ملف الطالب.
     */
    public function requestIndividualBooking(Student $student, Package $package, array $slots, ?string $couponCode = null, ?string $timezone = null): Booking
    {
        $this->assertPackageBookable($package);

        if (! $package->isIndividual()) {
            throw ValidationException::withMessages([
                'package' => ['هذه الباقة ليست فردية'],
            ]);
        }

        $this->assertAudienceAllows($student, $package);

        $this->assertSlotsCountMatchesPackage($package, $slots);

        $hasTimedWindows = ! $package->isCampaign() && $this->availability->hasTimedWindows($package);

        // الباقة القديمة (أيام فقط): يوم الطالب المحلي ضمن أيام الباقة. الحملة والباقة بأوقات
        // تُفحصان على اللحظة الفعلية بمنطقة الباقة أدناه
        if (! $package->isCampaign() && ! $hasTimedWindows) {
            foreach ($slots as $slot) {
                $this->assertDateMatchesPackageDays($package, Carbon::parse($slot['date']));
            }
        }

        $this->assertNoOpenBookingForPackage($student, $package);
        $this->assertPendingPaymentsLimit($student);

        $timezone = $timezone && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : $this->studentTimezone($student);
        $durationMinutes = $this->defaultSessionDurationMinutes();

        $anchors = $this->slotsToAnchors($slots, $timezone);
        $this->assertSlotsNotInPast($anchors);
        $this->assertSlotsDontOverlapEachOther($anchors, $durationMinutes);
        $this->availability->assertWithinBookingWindow($anchors);

        if ($package->isCampaign()) {
            $this->assertSlotsWithinCampaignWindows($package, $anchors, $durationMinutes);
        } elseif ($hasTimedWindows) {
            $this->availability->assertSlotsFitTimedWindows($package, $anchors, $durationMinutes);
        } else {
            $this->assertSlotsWithinTeacherAvailabilityHours($package, $anchors, $durationMinutes);
        }

        $this->availability->assertNotInBlackout($package, $anchors, $durationMinutes);

        // فحص مبكّر قبل فتح المعاملة — الملزم يتكرر داخل scheduleIndividualSessions بعد القفل
        $this->conflicts->assertNoConflict($student, $package->teacher_id, $anchors, $durationMinutes);

        // معاملة واحدة: حجز الكوبون والسجل والجلسات والدفع المعلَّق — أي فشل يُلغي الكل
        return DB::transaction(function () use ($student, $package, $slots, $timezone, $couponCode, $anchors) {
            $this->assertOneTimeRightsAvailable($student, $package);

            $booking = $this->createBookingRecord($student, $package, array_merge([
                // العمودان القديمان يبقيان مملوءين بأول جلسة فقط (توافقاً مع أي كود
                // لم يُحدَّث بعد) — requested_slots هو مصدر الحقيقة الكامل والوحيد.
                'requested_date' => $slots[0]['date'],
                'requested_start_time' => $slots[0]['start_time'],
                'requested_slots' => $slots,
                'requested_timezone' => $timezone,
                'hold_expires_at' => null,
            ], $this->resolveCouponOverrides($couponCode, $package, count($slots))), count($slots));

            // قفل صف المعلم: حجزان متزامنان على نفس الموعد يمرّان بالتتابع، فيرى الثاني
            // جلسات الأول في فحص التعارض الملزم داخل scheduleIndividualSessions
            Teacher::whereKey($package->teacher_id)->lockForUpdate()->first();

            $this->scheduleIndividualSessions($booking, $anchors);

            $this->audit($package->isCampaign() ? 'booking.campaign_booked' : 'booking.instant_booked', $booking, [], [], null, $student->user_id);

            return $booking->fresh(['sessions']);
        });
    }

    /**
     * كل حجز غير مدفوع يحجز مواعيد المعلم طوال مهلة الدفع — حدّ لعددها كي لا يعطّل طالب
     * واحد جداول المعلمين بحجوزات لا يدفعها.
     */
    private function assertPendingPaymentsLimit(Student $student): void
    {
        $limit = max(1, (int) $this->settings->get('max_pending_payment_bookings', 3));

        $pending = Booking::where('student_id', $student->id)
            ->where('status', 'pending_payment')
            ->where('hold_expires_at', '>', now())
            ->count();

        if ($pending >= $limit) {
            throw ValidationException::withMessages([
                'package' => ['لديك حجوزات بانتظار الدفع — أكمل دفعها أو انتظر انتهاء مهلتها قبل حجز جديد'],
            ]);
        }
    }

    /**
     * الطالب يمدّد اشتراكه الفردي المدفوع بجلسات إضافية — حجز جديد مربوط بالأصلي (parent_booking_id)
     * بسعر الجلسة الذي دفعه فعلاً فيه (بعد الكوبون إن وُجد)، فحصة المعلم للجلسة لا تتغير ولا
     * يحتاج احتساب المستحقات أي تعديل. فوري كالحجز الفردي (requestIndividualBooking): بلا موافقة
     * المعلم — تُنشأ الجلسات وينتقل للدفع في نفس الطلب، والمعلم يُبلَّغ عند تأكيد الدفع.
     *
     * @param  array<int, array{date: string, start_time: string}>  $slots
     */
    public function requestExtension(Booking $parent, Student $student, array $slots): Booking
    {
        $parent->loadMissing('package');
        $package = $parent->package;

        $this->assertExtendable($parent, $student);
        $this->assertPackageExtendable($package);
        $this->assertExtensionSlotsCount($slots);
        $this->assertPendingPaymentsLimit($student);

        // نفس قواعد مواعيد الحجز الفردي (requestIndividualBooking): أوقات الباقة إن كانت بأوقات،
        // وإلا أيامها + ساعات توفّر المعلم — ثم مهلة التحضير والمدى وإجازات المعلم
        $hasTimedWindows = $this->availability->hasTimedWindows($package);

        if (! $hasTimedWindows) {
            foreach ($slots as $slot) {
                $this->assertDateMatchesPackageDays($package, Carbon::parse($slot['date']));
            }
        }

        $timezone = $this->studentTimezone($student);
        $durationMinutes = $this->defaultSessionDurationMinutes();

        // فحص مبكّر قبل فتح المعاملة — الملزم يتكرر داخل scheduleIndividualSessions بعد القفل
        $anchors = $this->slotsToAnchors($slots, $timezone);
        $this->assertSlotsNotInPast($anchors);
        $this->assertSlotsDontOverlapEachOther($anchors, $durationMinutes);
        $this->availability->assertWithinBookingWindow($anchors);

        if ($hasTimedWindows) {
            $this->availability->assertSlotsFitTimedWindows($package, $anchors, $durationMinutes);
        } else {
            $this->assertSlotsWithinTeacherAvailabilityHours($package, $anchors, $durationMinutes);
        }

        $this->availability->assertNotInBlackout($package, $anchors, $durationMinutes);
        $this->conflicts->assertNoConflict($student, $package->teacher_id, $anchors, $durationMinutes);

        return DB::transaction(function () use ($parent, $package, $student, $slots, $timezone, $anchors) {
            $booking = $this->createExtensionRecord($parent, $slots, $timezone);

            // قفل صف المعلم: حجزان متزامنان على نفس الموعد يمرّان بالتتابع (نفس requestIndividualBooking)
            Teacher::whereKey($package->teacher_id)->lockForUpdate()->first();

            $this->scheduleIndividualSessions($booking, $anchors);

            $this->audit('booking.extension_booked', $booking, [], [
                'parent_booking_id' => $parent->id,
                'sessions' => count($slots),
            ], null, $student->user_id);

            return $booking->fresh(['sessions']);
        });
    }

    /**
     * المعلم (أو الأدمن) يمدّد اشتراك طالبه بمواعيد يحددها هو — بلا موافقة وسيطة (هو صاحب القرار):
     * تُنشأ الجلسات فوراً وينتقل التمديد للدفع (pending_payment بمهلة booking_payment_hold_minutes)،
     * ويُبلَّغ الطالب بطلب الدفع. نفس السعر والأهلية كطلب الطالب (assertExtendable). المواعيد
     * بتوقيت حساب من أنشأها، ولا تُقيَّد بأيام الباقة وساعات التوفّر — المعلم يقرر وقته بنفسه —
     * لكن تخضع لمهلة التحضير والمدى (assertWithinBookingWindow) كي يلحق الطالب الدفع.
     *
     * @param  array<int, array{date: string, start_time: string}>  $slots
     */
    public function createExtensionByTeacher(Booking $parent, User $creator, array $slots): Booking
    {
        $parent->loadMissing(['package', 'student']);

        $this->assertExtendable($parent);
        $this->assertPackageExtendable($parent->package);
        $this->assertExtensionSlotsCount($slots);

        $timezone = $creator->timezone ?? 'UTC';
        $durationMinutes = $this->defaultSessionDurationMinutes();

        $anchors = $this->slotsToAnchors($slots, $timezone);
        $this->assertSlotsNotInPast($anchors);
        $this->assertSlotsDontOverlapEachOther($anchors, $durationMinutes);
        // نفس مهلة التحضير الدنيا للطالب — كي يبقى له وقت للدفع قبل الجلسة
        $this->availability->assertWithinBookingWindow($anchors);

        $booking = DB::transaction(function () use ($parent, $creator, $slots, $timezone, $anchors) {
            $booking = $this->createExtensionRecord($parent, $slots, $timezone);

            // نفس مسار موافقة المعلم على الطلب: فحص التعارض الملزم + الجلسات + الدفع المعلَّق
            $this->scheduleIndividualSessions($booking, $anchors);

            $this->audit('booking.extension_created_by_teacher', $booking, [], [
                'parent_booking_id' => $parent->id,
                'sessions' => count($slots),
            ], null, $creator->id);

            return $booking->fresh(['sessions']);
        });

        $this->notifyStudentOfExtensionPayment($booking);

        return $booking;
    }

    private function assertExtensionSlotsCount(array $slots): void
    {
        if (count($slots) < 1 || count($slots) > self::MAX_EXTENSION_SESSIONS) {
            throw ValidationException::withMessages([
                'slots' => ['يمكن طلب من جلسة واحدة إلى '.self::MAX_EXTENSION_SESSIONS.' جلسة في التمديد الواحد.'],
            ]);
        }
    }

    /**
     * سجل التمديد بسعر الجلسة المدفوع فعلاً في الأصلي — يُستدعى داخل معاملة. القفل على الأصلي:
     * تمديدان متزامنان (من الطالب أو المعلم) لا يُنشآن معاً (assertNoPendingExtension).
     *
     * @param  array<int, array{date: string, start_time: string}>  $slots
     */
    private function createExtensionRecord(Booking $parent, array $slots, string $timezone): Booking
    {
        $locked = Booking::whereKey($parent->id)->lockForUpdate()->firstOrFail();
        $this->assertNoPendingExtension($locked);

        $sessionsCount = count($slots);
        $forSessions = fn ($amount) => round(((float) $amount) / $locked->sessions_total * $sessionsCount, 2);
        $amountPaid = $forSessions($locked->amount_paid);
        $teacherAmount = $forSessions($locked->teacher_amount);

        return Booking::create([
            'reference' => 'BK-'.strtoupper(Str::random(10)),
            'parent_booking_id' => $locked->id,
            'student_id' => $locked->student_id,
            'teacher_id' => $locked->teacher_id,
            'package_id' => $locked->package_id,
            // سعر الجلسة المدفوع فعلاً في الأصلي (الكوبون محسوب فيه) — لا كوبون جديد على التمديد
            'amount_paid' => $amountPaid,
            'teacher_amount' => $teacherAmount,
            // الباقي للمنصة كي يبقى chk_bookings_amounts صحيحاً بعد التقريب
            'platform_amount' => round($amountPaid - $teacherAmount, 2),
            'margin_percent_snapshot' => $locked->margin_percent_snapshot,
            'currency' => $locked->currency,
            'excluded_from_payouts' => $locked->excluded_from_payouts,
            'sessions_total' => $sessionsCount,
            'sessions_used' => 0,
            'sessions_remaining' => $sessionsCount,
            'status' => 'pending_teacher_confirmation',
            'requested_date' => $slots[0]['date'],
            'requested_start_time' => $slots[0]['start_time'],
            'requested_slots' => $slots,
            'requested_timezone' => $timezone,
            'hold_expires_at' => null,
        ]);
    }

    /** الطالب لا يعلم بتمديد أنشأه معلمه إلا من لوحته — والمواعيد محجوزة له طوال مهلة الدفع فقط */
    private function notifyStudentOfExtensionPayment(Booking $booking): void
    {
        $studentUser = $booking->loadMissing(['student.user', 'teacher.user', 'package'])->student?->user;

        if (! $studentUser || $booking->status !== 'pending_payment') {
            return;
        }

        $this->notifications->send($studentUser, new BookingExtensionPaymentRequested(
            $booking->id,
            $booking->teacher?->user?->name ?? '',
            $booking->package?->title ?? '',
            $booking->sessions_total,
            (float) $booking->amount_paid,
            $booking->currency,
            $booking->hold_expires_at,
        ), 'booking.extension_payment_requested');
    }

    /**
     * التمديد على الاشتراك الأصلي فقط، لباقة فردية عادية مدفوعة: الحملة (المعلم براتب ثابت عنها)
     * والمجانية لا تُمدَّد، وما دُفع بلا مبلغ (كوبون 100%) لا سعر جلسة له.
     */
    private function assertExtendable(Booking $parent, ?Student $student = null): void
    {
        $package = $parent->package;

        $error = match (true) {
            $student !== null && $parent->student_id !== $student->id => 'هذا الاشتراك ليس لك',
            $parent->isExtension() => 'التمديد يكون على الاشتراك الأصلي لا على تمديد سابق',
            ! $package?->isIndividual() => 'التمديد متاح للباقات الفردية فقط',
            $package->isCampaign() || $package->is_trial || $parent->excluded_from_payouts => 'لا يمكن تمديد هذه الباقة',
            ! in_array($parent->status, self::EXTENDABLE_STATUSES, true) => 'يمكن تمديد الاشتراك المدفوع فقط',
            $parent->sessions_total < 1 || (float) $parent->amount_paid <= 0 => 'لا يمكن تمديد اشتراك لم يُدفع له مبلغ',
            ($deadline = $this->extensionDeadline($parent)) !== null && $deadline->isPast() => 'انتهت مهلة تمديد هذا الاشتراك — يمكنك الاشتراك في الباقة من جديد',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['booking' => [$error]]);
        }
    }

    /** نفس قواعد assertExtendable بلا استثناء — لاختيار رابط التجديد في رسائل التذكير */
    public function canExtend(Booking $parent): bool
    {
        try {
            $this->assertExtendable($parent->loadMissing('package'));

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * آخر لحظة يُقبل فيها تمديد الاشتراك: نهاية آخر جلسة غير ملغاة في السلسلة (الأصلي وتمديداته
     * المدفوعة) + booking_extension_window_days. null = بلا جلسات بعد (لا مهلة تُحسب).
     */
    public function extensionDeadline(Booking $booking): ?Carbon
    {
        $rootId = $booking->parent_booking_id ?? $booking->id;

        $lastEnd = ClassSession::query()
            ->where('status', '!=', 'cancelled')
            ->whereHas('attendees', fn ($a) => $a->whereHas('booking', fn ($b) => $b
                ->whereIn('status', self::EXTENDABLE_STATUSES)
                ->where(fn ($chain) => $chain->whereKey($rootId)->orWhere('parent_booking_id', $rootId))))
            ->selectRaw('MAX(DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE)) as last_end')
            ->value('last_end');

        if ($lastEnd === null) {
            return null;
        }

        return Carbon::parse($lastEnd)->addDays((int) $this->settings->get('booking_extension_window_days', 30));
    }

    /**
     * تعطيل الباقة يمنع الاشتراكات الجديدة فقط — المشترك يكمل مع معلمه. المؤرشفة أو المحذوفة
     * (علاقة package فارغة بعد الحذف الناعم) لا تُمدَّد.
     */
    private function assertPackageExtendable(?Package $package): void
    {
        if (! $package || $package->status === 'archived') {
            throw ValidationException::withMessages([
                'package' => ['هذه الباقة لم تعد متاحة للتمديد'],
            ]);
        }
    }

    /** طلب تمديد واحد معلَّق في كل مرة — بانتظار المعلم، أو بانتظار دفع لم تنقضِ مهلته */
    private function assertNoPendingExtension(Booking $parent): void
    {
        $pending = $parent->extensions()
            ->where(fn ($q) => $q->where('status', 'pending_teacher_confirmation')
                ->orWhere(fn ($p) => $p->where('status', 'pending_payment')
                    ->where(fn ($h) => $h->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))))
            ->get();

        // الطلب الذي مضى أقرب موعد فيه دون رد باطل فعلاً — يُبطَل هنا ولا يمنع طلباً جديداً
        $stillPending = $pending->reject(fn (Booking $extension) => $this->expirePendingTeacherConfirmationIfNeeded($extension));

        if ($stillPending->isNotEmpty()) {
            throw ValidationException::withMessages([
                'booking' => ['لديك طلب تمديد معلَّق لهذا الاشتراك — أكمله أو انتظر رد المعلم أولاً'],
            ]);
        }
    }

    /**
     * المعلم يوافق على طلب حجز فردي — عندها فقط تُنشأ الجلسات (من requested_slots،
     * موعد مستقل لكل جلسة) ويُنشأ الدفع المعلَّق. الطالب يكمل الدفع بعدها عبر
     * BookingController::checkout. الباقة المجانية تُؤكَّد فوراً بلا دفع.
     */
    public function approveIndividualRequest(Booking $booking, User $teacher): Booking
    {
        $booking->loadMissing(['package', 'student']);

        if ($this->expirePendingTeacherConfirmationIfNeeded($booking)) {
            throw ValidationException::withMessages([
                'status' => [self::EXPIRED_PENDING_TEACHER_CONFIRMATION_REASON],
            ]);
        }

        if ($booking->status !== 'pending_teacher_confirmation') {
            throw ValidationException::withMessages([
                'status' => ['هذا الطلب لم يعد بانتظار الموافقة'],
            ]);
        }

        // التمديد لاشتراك قائم: تعطيل الباقة لا يمنعه (assertPackageExtendable)
        if ($booking->isExtension()) {
            $this->assertPackageExtendable($booking->package);
        } else {
            $this->assertPackageBookable($booking->package);
        }

        $approved = DB::transaction(function () use ($booking, $teacher) {
            // requested_slots أُدخِلت كوقت حائط محلي لدى الطالب — slotsToAnchors
            // تفسّرها كذلك وتحوّلها فعلياً لتوقيت النظام (UTC) قبل إنشاء الجلسات.
            $anchors = $this->slotsToAnchors($this->requestedSlots($booking), $booking->requested_timezone ?? 'UTC');

            $this->scheduleIndividualSessions($booking, $anchors);

            $this->audit('booking.request_approved', $booking, [], [], null, $teacher->id);

            return $booking->fresh(['sessions']);
        });

        $this->notifyGuestOfDecision($approved, approved: true);

        return $approved;
    }

    /**
     * تُنشئ جلسات الحجز الفردي من مواعيده وتنقله للدفع — فوراً عند الحجز، أو عند موافقة المعلم
     * على طلب قديم (pending_teacher_confirmation). يُستدعى داخل معاملة.
     */
    private function scheduleIndividualSessions(Booking $booking, Collection $anchors): void
    {
        $booking->loadMissing(['package', 'student']);
        $durationMinutes = $this->defaultSessionDurationMinutes();

        // الفحص الملزم فعلياً — الجلسات الحقيقية تُنشأ خلال ثوانٍ من هنا، فأي
        // تعارض (بما فيه حجز آخر تسارع للموافقة عليه بين طلب هذا الطالب
        // ولحظة موافقة المعلم) يجب أن يمنع إنشاءها نهائياً، لا فقط تحذيراً.
        $this->conflicts->assertNoConflict($booking->student, $booking->package->teacher_id, $anchors, $durationMinutes);

        $sessions = $this->sessionsFromSlots($booking->package, $booking, $anchors);

        foreach ($sessions as $session) {
            $this->registerAttendee($session, $booking->student, booking: $booking);
        }

        // باقة فردية مجانية (student_price = 0): لا شيء يُدفع، وStripe يرفض جلسة دفع بمبلغ
        // صفر — فالحجز يُؤكَّد مباشرة عبر confirmBooking (نفس ما يفعله webhook
        // الدفع: confirmed + غرف BBB) بلا Payment معلَّق ولا مهلة دفع.
        $isFree = (float) $booking->package->student_price <= 0;

        // المهلة لا تتجاوز بداية أول جلسة — وإلا تمر الجلسة والحجز ما زال بانتظار الدفع
        $holdExpiresAt = $isFree ? null : now()
            ->addMinutes((int) $this->settings->get('booking_payment_hold_minutes', 15))
            ->min($anchors->first()->copy()); // slotsToAnchors مرتبة تصاعدياً

        $booking->update([
            'status' => 'pending_payment',
            'hold_expires_at' => $holdExpiresAt,
        ]);

        if ($isFree) {
            $this->confirmBooking($booking);
        } else {
            $this->createPendingPayment($booking);
        }
    }

    /** المعلم يرفض طلب الحجز — لا جلسات أُنشئت ولا دفع تم، فلا شيء لاسترداده. */
    public function rejectIndividualRequest(Booking $booking, User $teacher, ?string $reason): Booking
    {
        if ($this->expirePendingTeacherConfirmationIfNeeded($booking)) {
            throw ValidationException::withMessages([
                'status' => [self::EXPIRED_PENDING_TEACHER_CONFIRMATION_REASON],
            ]);
        }

        if ($booking->status !== 'pending_teacher_confirmation') {
            throw ValidationException::withMessages([
                'status' => ['هذا الطلب لم يعد بانتظار الموافقة'],
            ]);
        }

        $booking->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ]);

        // لا دفع حدث على طلب مرفوض — أي استخدام كوبون حُجز عند تقديم الطلب يُعاد فوراً
        $this->coupons->release($booking->coupon_id);

        $this->audit('booking.request_rejected', $booking, [], [], $reason, $teacher->id);

        $this->notifyGuestOfDecision($booking, approved: false);

        return $booking;
    }

    /**
     * الزائر (حساب ظل بلا دخول) لا يرى قرار المعلم في المنصة — يصله بالبريد. الحساب العادي
     * يراه في صفحة حجوزاته كالمعتاد. رابط الانضمام نفسه يصله لاحقاً مع تذكير الجلسة
     * (SendSessionRemindersJob) كأي طالب.
     */
    private function notifyGuestOfDecision(Booking $booking, bool $approved): void
    {
        $user = $booking->loadMissing('student.user')->student?->user;

        if (! $user?->isGuestAccount()) {
            return;
        }

        $status = $approved ? GuestTrialBookingStatus::APPROVED : GuestTrialBookingStatus::REJECTED;

        $this->notifications->send($user, new GuestTrialBookingStatus($booking, $status), 'guest_trial.'.$status);
    }

    /**
     * حذف إداري لحجز لم يُدفع ثمنه بعد — لا استرداد مالي في هذا النظام أصلاً
     * (راجع تعليق هجرة جدول payments)، فالحذف مسموح فقط طالما لا صف Payment
     * بحالة paid مرتبط بهذا الحجز (Booking::hasPaidPayment). حجز مدفوع يُرفض
     * حذفه نهائياً — لا مسار آخر لإلغائه حالياً.
     *
     * نفس نمط rejectIndividualRequest/expireStalePendingPayments تماماً: تحويل
     * الحالة إلى cancelled أولاً (فتصبح الجلسات المرتبطة "غير قائمة" تلقائياً
     * عبر ClassSession::constrainToLiveAttendee في كل مكان، دون حاجة لمسّها
     * مباشرة)، ثم حذف ناعم (SoftDeletes) يُخفي السطر عن قوائم الحجوزات.
     * لا يُعاد ضبط cancelled_at/السبب إن كان الحجز ملغى/منتهياً أصلاً — يُحافَظ
     * على السبب الأصلي لإلغائه.
     */
    public function delete(Booking $booking, User $admin, ?string $reason): void
    {
        if ($booking->hasPaidPayment()) {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن حذف حجز تم دفعه بالفعل'],
            ]);
        }

        if (! in_array($booking->status, ['cancelled', 'expired'], true)) {
            $booking->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $this->coupons->release($booking->coupon_id);
        }

        $this->audit('booking.deleted', $booking, [], [], $reason, $admin->id);

        $booking->delete();
    }

    public function expireStalePendingTeacherConfirmations(): int
    {
        $updated = 0;

        Booking::query()
            ->where('status', 'pending_teacher_confirmation')
            ->whereNotNull('requested_date')
            ->whereNotNull('requested_start_time')
            ->lazyById()
            ->each(function (Booking $booking) use (&$updated): void {
                if ($this->expirePendingTeacherConfirmationIfNeeded($booking)) {
                    $updated++;
                }
            });

        return $updated;
    }

    public function pendingTeacherConfirmationExpiredMessage(): string
    {
        return self::EXPIRED_PENDING_TEACHER_CONFIRMATION_REASON;
    }

    /**
     * تطبيق كوبون على حجز قائم بانتظار الدفع (من صفحة "أكمل الدفع") — نفس
     * EnrollmentService::applyCoupon تماماً؛ $beforeApply يغلق جلسة Stripe القديمة.
     */
    public function applyCoupon(Booking $booking, string $couponCode, ?callable $beforeApply = null): Booking
    {
        return DB::transaction(function () use ($booking, $couponCode, $beforeApply) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($booking->status !== 'pending_payment' || ($booking->hold_expires_at && $booking->hold_expires_at->isPast())) {
                throw ValidationException::withMessages(['coupon_code' => ['هذا الحجز لم يعد بانتظار الدفع.']]);
            }

            if ($booking->coupon_id !== null) {
                throw ValidationException::withMessages(['coupon_code' => ['تم تطبيق كوبون على هذا الحجز مسبقاً.']]);
            }

            // سعر التمديد = سعر الجلسة المدفوع في الأصلي (خصمه محسوب فيه) — والكوبون يُعيد التسعير من سعر الباقة كاملاً
            if ($booking->isExtension()) {
                throw ValidationException::withMessages(['coupon_code' => ['لا يمكن تطبيق كود خصم على تمديد الاشتراك.']]);
            }

            $payment = $booking->payments()->where('status', 'pending')->latest()->firstOrFail();
            $overrides = $this->resolveCouponOverrides($couponCode, $booking->package);

            if ($beforeApply) {
                $beforeApply($payment);
            }

            $booking->update($overrides);
            $payment->update([
                'amount' => $booking->amount_paid,
                'provider_amount' => $booking->teacher_amount,
                'platform_amount' => $booking->platform_amount,
            ]);

            return $booking->fresh();
        });
    }

    /**
     * الحجوزات/التسجيلات المعلَّقة للدفع التي انقضت مهلتها المؤقتة (hold_expires_at)
     * دون إتمام الدفع — تُحوَّل نهائياً إلى expired (وللتسجيلات cancelled لغياب قيمة
     * expired في enum الخاص بها). مستخرَجة من ExpireStaleBookingsJob كي تُستدعى
     * أيضاً كسْلاً عند القراءة (نفس نمط expireStalePendingTeacherConfirmations)،
     * فلا تعتمد صحة ما يُعرَض للطالب على لحاق المجدول الدوري بها.
     */
    public function expireStalePendingPayments(): int
    {
        $staleCouponIds = Booking::where('status', 'pending_payment')
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<', now())
            ->whereNotNull('coupon_id')
            ->pluck('coupon_id')
            ->all();

        $expired = Booking::where('status', 'pending_payment')
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<', now())
            ->update(['status' => 'expired', 'cancelled_at' => now()]);

        // لا دفع اكتمل لهذه الحجوزات — أي كوبونات حُجزت عند إنشائها تُعاد دفعة واحدة
        $this->coupons->releaseMany($staleCouponIds);

        $staleEnrollmentCouponIds = Enrollment::where('status', 'pending_payment')
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<', now())
            ->whereNotNull('coupon_id')
            ->pluck('coupon_id')
            ->all();

        // enrollments.status لا تملك قيمة 'expired' — أقرب حالة متاحة لدفع لم يكتمل هي 'cancelled'
        Enrollment::where('status', 'pending_payment')
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<', now())
            ->update(['status' => 'cancelled']);

        // نفس إعادة كوبونات الحجوزات أعلاه — كوبون أدمن متعدد الباقات قد يكون حُجز لتسجيل دورة
        $this->coupons->releaseMany($staleEnrollmentCouponIds);

        return $expired;
    }

    private function expirePendingTeacherConfirmationIfNeeded(Booking $booking): bool
    {
        if ($booking->status !== 'pending_teacher_confirmation') {
            return false;
        }

        if (! $this->requestedSlotAt($booking)->lte(now())) {
            return false;
        }

        $booking->update([
            'status' => 'expired',
            'cancelled_at' => now(),
            'cancellation_reason' => self::EXPIRED_PENDING_TEACHER_CONFIRMATION_REASON,
        ]);

        $this->coupons->release($booking->coupon_id);

        $this->audit('booking.request_expired', $booking, ['status' => 'pending_teacher_confirmation'], ['status' => 'expired'], self::EXPIRED_PENDING_TEACHER_CONFIRMATION_REASON);

        return true;
    }

    /**
     * أقرب جلسة مطلوبة زمنياً — إن انقضى وقتها دون موافقة المعلم يصبح الطلب كله باطلاً بصرف النظر
     * عن باقي الجلسات. عامة: هي مهلة رد المعلم المعروضة في "مطلوب منك" (PendingActionsController).
     */
    public function requestedSlotAt(Booking $booking): Carbon
    {
        return $this->slotsToAnchors($this->requestedSlots($booking), $booking->requested_timezone ?? 'UTC')->min();
    }

    /**
     * requested_slots هو مصدر الحقيقة؛ الحجوزات المُنشأة قبل إضافة هذا العمود
     * (أو أي مسار قديم لم يُحدَّث) تُعاد بناؤها من requested_date/requested_start_time
     * كعنصر وحيد، فلا ينكسر شيء بأثر رجعي.
     *
     * @return array<int, array{date: string, start_time: string}>
     */
    public function requestedSlots(Booking $booking): array
    {
        if (! empty($booking->requested_slots)) {
            return $booking->requested_slots;
        }

        return [[
            'date' => $this->dateString($booking->requested_date),
            'start_time' => (string) $booking->requested_start_time,
        ]];
    }

    private function dateString(mixed $value): string
    {
        return $value instanceof Carbon ? $value->toDateString() : (string) $value;
    }

    /**
     * @param  array<int, array{date: string, start_time: string}>  $slots
     * @return Collection<int, Carbon> لحظات البداية بتوقيت النظام (UTC)، مرتَّبة زمنياً
     */
    private function slotsToAnchors(array $slots, string $timezone): Collection
    {
        return collect($slots)
            ->map(fn (array $slot) => Carbon::parse($slot['date'], $timezone)
                ->setTimeFromTimeString($slot['start_time'])
                ->setTimezone(config('app.timezone')))
            ->sort()
            ->values();
    }

    /** الثابتة: موعد لكل جلسة من جلساتها بالضبط. الحرة: عدد يختاره الطالب بين حدّيها */
    private function assertSlotsCountMatchesPackage(Package $package, array $slots): void
    {
        if ($package->allowsSessionsCount(count($slots))) {
            return;
        }

        throw ValidationException::withMessages([
            'slots' => [$package->isFlexible()
                ? "اختر من {$package->sessions_count} إلى {$package->max_sessions} جلسة، بموعد لكل جلسة."
                : "يجب اختيار موعد لكل جلسة من جلسات الباقة ({$package->sessions_count} جلسة بالضبط)."],
        ]);
    }

    /**
     * يمنع اختيار موعد قد مضى وقته فعلاً — بعد تحويله للحظة UTC كاملة حسب
     * منطقة الطالب الزمنية الفعلية (slotsToAnchors)، لا بمقارنة نص التاريخ
     * وحده بتاريخ اليوم بتوقيت السيرفر (كانت هذه هي القاعدة القديمة
     * "after_or_equal:today" في الـ FormRequest، وكانت تخطئ لأي طالب في
     * منطقة زمنية غير UTC: "اليوم" عندها قد يكون بالفعل "أمس" أو "غداً"
     * بتوقيت UTC وقت الإرسال، فتُرفض بالخطأ مواعيد اليوم نفسه الصالحة تماماً).
     */
    private function assertSlotsNotInPast(Collection $anchors): void
    {
        if ($anchors->contains(fn (Carbon $anchor) => $anchor->lte(now()))) {
            throw ValidationException::withMessages([
                'slots' => ['لا يمكن اختيار موعد قد مضى وقته.'],
            ]);
        }
    }

    /** يمنع اختيار نفس الموعد (أو موعدين متقاطعين) لأكثر من جلسة ضمن نفس الطلب. */
    private function assertSlotsDontOverlapEachOther(Collection $anchors, int $durationMinutes): void
    {
        $anchors->values()->each(function (Carbon $start, int $i) use ($anchors, $durationMinutes) {
            $end = $start->copy()->addMinutes($durationMinutes);
            $overlapsAnother = $anchors->some(function (Carbon $other, int $j) use ($i, $start, $end, $durationMinutes) {
                if ($j === $i) {
                    return false;
                }
                $otherEnd = $other->copy()->addMinutes($durationMinutes);

                return $other->lt($end) && $start->lt($otherEnd);
            });

            if ($overlapsAnother) {
                throw ValidationException::withMessages([
                    'slots' => ['لا يمكن اختيار نفس الموعد لأكثر من جلسة واحدة.'],
                ]);
            }
        });
    }

    /**
     * باقة الحملة: كل جلسة (بدايتها ونهايتها) يجب أن تقع داخل إحدى النوافذ التي حددها الأدمن —
     * بعد تحويلها لمنطقة الباقة (schedule_timezone) التي أُدخلت بها الساعات. نافذة بلا ساعات
     * تغطي اليوم كله.
     */
    private function assertSlotsWithinCampaignWindows(Package $package, Collection $anchors, int $durationMinutes): void
    {
        $windows = $package->schedules()->get(['day_of_week', 'start_time', 'end_time']);
        $timezone = $package->schedule_timezone ?? 'UTC';

        foreach ($anchors as $anchor) {
            $start = $anchor->copy()->setTimezone($timezone);
            $end = $start->copy()->addMinutes($durationMinutes);

            $fits = $windows->contains(function ($window) use ($start, $end) {
                if ((int) $window->day_of_week !== $start->dayOfWeek) {
                    return false;
                }

                $windowStart = $start->copy()->setTimeFromTimeString((string) ($window->start_time ?? '00:00'));
                $windowEnd = $window->end_time
                    ? $start->copy()->setTimeFromTimeString((string) $window->end_time)
                    : $start->copy()->startOfDay()->addDay();

                return $start->gte($windowStart) && $end->lte($windowEnd);
            });

            if (! $fits) {
                throw ValidationException::withMessages([
                    'slots' => ['أحد المواعيد المختارة خارج الأوقات المتاحة لهذه الباقة'],
                ]);
            }
        }
    }

    /**
     * ساعات توفّر المعلم الأسبوعية (teacher_availability_times) — اختيارية صراحة: يوم بلا
     * أي نافذة ساعات يبقى متاحاً طوال اليوم (الافتراضي)، ويوم له نافذة واحدة أو أكثر يُقيَّد
     * الحجز بها حصراً. تُفحص بمنطقة المعلم (لا الطالب) لأن الساعات أُدخلت بتوقيته هو.
     * باقة الحملة لا تمر هنا إطلاقاً — نوافذها الخاصة بها فقط (أعلاه).
     */
    private function assertSlotsWithinTeacherAvailabilityHours(Package $package, Collection $anchors, int $durationMinutes): void
    {
        $teacher = $package->teacher()->with('user')->first();
        $windows = $teacher->availabilityTimes()->get(['day_of_week', 'start_time', 'end_time']);

        if ($windows->isEmpty()) {
            return;
        }

        $timezone = $teacher->user->timezone ?? 'UTC';

        foreach ($anchors as $anchor) {
            $start = $anchor->copy()->setTimezone($timezone);
            $end = $start->copy()->addMinutes($durationMinutes);
            $dayWindows = $windows->where('day_of_week', $start->dayOfWeek);

            if ($dayWindows->isEmpty()) {
                continue;
            }

            $fits = $dayWindows->contains(function ($window) use ($start, $end) {
                $windowStart = $start->copy()->setTimeFromTimeString((string) $window->start_time);
                $windowEnd = $start->copy()->setTimeFromTimeString((string) $window->end_time);

                return $start->gte($windowStart) && $end->lte($windowEnd);
            });

            if (! $fits) {
                throw ValidationException::withMessages([
                    'slots' => ['أحد المواعيد المختارة خارج ساعات توفّر المعلم بهذا اليوم'],
                ]);
            }
        }
    }

    private function assertDateMatchesPackageDays(Package $package, Carbon $date): void
    {
        $availableDays = $package->schedules()->pluck('day_of_week')->all();

        if (! in_array($date->dayOfWeek, $availableDays, true)) {
            throw ValidationException::withMessages([
                'requested_date' => ['هذا اليوم ليس ضمن الأيام المتاحة لهذه الباقة'],
            ]);
        }
    }

    /**
     * مجموعة: الطالب ينضم لجدول ثابت مشترك. أول حجز يُنشئ جلسات المجموعة
     * (بعدد sessions_count بدءاً من تاريخ package_schedules الذي حدده المعلم)،
     * وكل انضمام لاحق يُسجَّل كحاضر على نفس الجلسات الموجودة.
     */
    public function joinGroupPackage(Student $student, Package $package, ?string $couponCode = null): Booking
    {
        $this->assertPackageBookable($package);

        if ($package->isIndividual()) {
            throw ValidationException::withMessages([
                'package' => ['هذه الباقة فردية وليست جماعية'],
            ]);
        }

        $this->assertAudienceAllows($student, $package);

        if ($package->enrolled_count >= $package->capacity) {
            throw ValidationException::withMessages([
                'package' => ['اكتمل نصاب هذه المجموعة'],
            ]);
        }

        // لم يكن هناك أي منع سابقاً لنفس الطالب من إنشاء أكثر من سطر حجز لنفس
        // الباقة الجماعية (كل ضغطة "انضمام" تُنشئ Booking جديداً) — هذا لا يمنع
        // طلاباً آخرين من الانضمام، فالفحص مقيَّد بـ student_id+package_id معاً.
        $this->assertNoOpenBookingForPackage($student, $package);

        return DB::transaction(function () use ($student, $package, $couponCode) {
            $this->assertOneTimeRightsAvailable($student, $package);

            $booking = $this->createBookingRecord($student, $package, $this->resolveCouponOverrides($couponCode, $package));

            // sessionsFor() قد تكون هذه أول عملية انضمام (تُنشئ جلسات المجموعة
            // فعلياً) أو انضماماً لاحقاً (تُعيد الموجودة) — إما حال، الجلسات نفسها
            // مملوكة للباقة لا لهذا الطالب تحديداً، فإنشاؤها هنا غير خطير. الخطر
            // الفعلي هو تسجيل الطالب حاضراً (registerAttendee) في وقت متعارض —
            // لذا الفحص يسبق ذلك مباشرة، وأي تعارض يُلغي كامل المعاملة (rollback
            // تلقائي عبر DB::transaction) فلا يبقى حجز ولا سطر حضور جديد.
            $sessions = $this->sessionsFor($package, $booking);
            // $sessions قد تكون موجودة مسبقاً (انضمام ثانٍ فما فوق لنفس المجموعة) —
            // استبعادها من فحص تعارض المعلم، وإلا تُرفَض بحجة "تعارضها" مع نفسها.
            // تعارض جدول الطالب نفسه لا يمنع الانضمام هنا (تحذير في الواجهة فقط) — جدول المعلم يبقى مفحوصاً.
            $this->conflicts->assertNoConflict($student, $package->teacher_id, $sessions->pluck('scheduled_at'), $this->defaultSessionDurationMinutes(), $sessions->pluck('id')->all(), checkStudentSchedule: false);

            foreach ($sessions as $session) {
                $this->registerAttendee($session, $student, booking: $booking);
            }

            $this->createPendingPayment($booking);

            return $booking->fresh(['sessions']);
        });
    }

    /**
     * حجز يدوي من الأدمن نيابةً عن طالب — بدون Stripe، ومؤكّد فوراً.
     * جماعية: تستخدم جدول الباقة الثابت مباشرة (لا موعد مخصّص يحدده الأدمن).
     * فردية: لا جدول زمني على مستوى الباقة إطلاقاً (أيام فقط) — الأدمن يجب أن
     *   يمرر $slots (موعد مستقل لكل جلسة، بعدد يساوي sessions_count) ضمن أيامها
     *   المتاحة، تماماً كطلب الطالب لكن مؤكَّد فوراً.
     * created_by_admin_id و manual_reason إلزاميان (مفروضان أيضاً عبر chk_bookings_manual).
     */
    public function createManualBooking(Student $student, Package $package, User $admin, string $reason, ?array $slots = null, ?string $couponCode = null): Booking
    {
        $this->assertPackageBookable($package);

        if ($package->isIndividual() && ! $slots) {
            throw ValidationException::withMessages([
                'slots' => ['هذه باقة فردية — يجب تحديد موعد لكل جلسة ضمن أيامها المتاحة'],
            ]);
        }

        if ($package->isIndividual()) {
            $this->assertSlotsCountMatchesPackage($package, $slots);
            foreach ($slots as $slot) {
                $this->assertDateMatchesPackageDays($package, Carbon::parse($slot['date']));
            }
        }

        // نفس القيد المفروض على الحجز الذاتي — الأدمن لا يُستثنى منه، فالمقصود
        // منع الطالب من امتلاك أكثر من اشتراك قائم بنفس الباقة بصرف النظر عمّن ينشئه.
        $this->assertNoOpenBookingForPackage($student, $package);

        return DB::transaction(function () use ($student, $package, $admin, $reason, $slots, $couponCode) {
            $booking = $this->createBookingRecord($student, $package, array_merge([
                'is_manual' => true,
                'created_by_admin_id' => $admin->id,
                'manual_reason' => $reason,
                'status' => 'confirmed',
                'confirmed_at' => now(),
                'hold_expires_at' => null,
            ], $this->resolveCouponOverrides($couponCode, $package, $slots ? count($slots) : null)), $slots ? count($slots) : null);

            // الحجز اليدوي مؤكَّد فوراً بلا مرحلة موافقة وسيطة، فهو الفرصة
            // الوحيدة لمنع التعارض هنا — لا فرق عن الحجز الذاتي من ناحية
            // الالتزام الفعلي بالجلسة.
            if ($package->isIndividual()) {
                // نفس منطقة الطالب المستهدَف — الأدمن يحجز نيابةً عنه فالوقت المقصود هو وقته المحلي هو، لا وقت الأدمن
                $anchors = $this->slotsToAnchors($slots, $this->studentTimezone($student));
                $durationMinutes = $this->defaultSessionDurationMinutes();

                $this->assertSlotsNotInPast($anchors);
                $this->assertSlotsDontOverlapEachOther($anchors, $durationMinutes);
                $this->conflicts->assertNoConflict($student, $package->teacher_id, $anchors, $durationMinutes);

                $sessions = $this->sessionsFromSlots($package, $booking, $anchors);
            } else {
                $sessions = $this->sessionsFor($package, $booking);

                $this->conflicts->assertNoConflict($student, $package->teacher_id, $sessions->pluck('scheduled_at'), $this->defaultSessionDurationMinutes(), $sessions->pluck('id')->all());
            }

            foreach ($sessions as $session) {
                $this->registerAttendee($session, $student, booking: $booking);
                // الحجز اليدوي مؤكَّد فوراً فلا يمر أبداً بـ confirmBooking (مسار
                // webhook الدفع) — وهو المكان الوحيد الذي كان يُنشئ غرفة BBB، فبقيت
                // جلسات كل حجز يدوي بلا رابط انضمام إطلاقاً. afterCommit: لا تُنفَّذ
                // الـ Job قبل حفظ المعاملة فعلاً (وإلا قد لا تجد الجلسة بعد).
                CreateBbbRoomJob::dispatch($session->id)->afterCommit();
            }

            $this->createManualPayment($booking);
            $this->incrementEnrolledCount($package);

            $this->audit('booking.manual_created', $booking, [], [
                'student_id' => $student->id,
                'package_id' => $package->id,
            ], $reason, $admin->id);

            $this->conversations->openForBooking($booking);

            return $booking->fresh(['sessions']);
        });
    }

    /**
     * يُستدعى بعد نجاح الدفع (من PaymentService عبر webhook Stripe). عملية idempotent —
     * استدعاؤها لحجز مؤكَّد مسبقاً لا يُحدث شيئاً.
     */
    public function confirmBooking(Booking $booking): Booking
    {
        if ($booking->status !== 'pending_payment') {
            return $booking;
        }

        if ($this->slotsTakenAfterHoldExpired($booking)) {
            return $booking;
        }

        $booking->update([
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'hold_expires_at' => null,
        ]);

        $booking->loadMissing(['package', 'sessions', 'attendedSessions']);

        // التمديد ليس مشتركاً جديداً في الباقة
        if (! $booking->isExtension()) {
            $this->incrementEnrolledCount($booking->package);
        }

        // sessions وحدها (class_sessions.booking_id) تخص فقط حجز أول طالب انضمّ
        // للباقة الجماعية — حجز أي طالب لاحق لا "يملك" جلساتها، فكان دفعه لا يُنشئ
        // أي غرفة. إن لم يدفع الأول أبداً (انتهت مهلته) تبقى جلسات المجموعة كلها بلا
        // رابط. attendedSessions (عبر session_attendees) تغطي جلسات هذا الحجز فعلاً
        // أياً كان مالكها؛ createBbbRoom آمن التكرار لجلسة لها غرفة مسبقاً.
        $booking->sessions
            ->merge($booking->attendedSessions)
            ->unique('id')
            ->each(fn (ClassSession $session) => CreateBbbRoomJob::dispatch($session->id));

        $this->conversations->openForBooking($booking);

        $this->notifyTeacherOfConfirmedBooking($booking);

        return $booking;
    }

    /**
     * دفعٌ وصل بعد انقضاء مهلة الحجز وقبل أن يحوّله المجدول إلى expired: مواعيده لم تعد
     * محجوزة له (constrainToLiveAttendee يتجاهلها)، فربما حجزها غيره. إن تعارضت يُبطَل
     * الحجز ويُترك المال للإدارة كأي دفع متأخر (PaymentService)، وإلا يُؤكَّد كالمعتاد.
     */
    private function slotsTakenAfterHoldExpired(Booking $booking): bool
    {
        $booking->loadMissing(['package', 'student', 'sessions']);

        if (! $booking->hold_expires_at?->isPast() || ! $booking->package?->isIndividual() || $booking->sessions->isEmpty()) {
            return false;
        }

        try {
            $this->conflicts->assertNoConflict(
                $booking->student,
                $booking->teacher_id,
                $booking->sessions->pluck('scheduled_at'),
                $this->defaultSessionDurationMinutes(),
                $booking->sessions->pluck('id')->all(),
            );

            return false;
        } catch (ValidationException) {
            $booking->update(['status' => 'expired', 'cancelled_at' => now()]);
            $this->coupons->release($booking->coupon_id);

            Log::error('Paid booking expired: its slots were taken after the payment hold lapsed', ['booking_id' => $booking->id]);

            return true;
        }
    }

    /** المعلم لا يوافق على الحجز الفردي بعد الآن — يُبلَّغ به فور تأكيده (دفع أو باقة مجانية) */
    private function notifyTeacherOfConfirmedBooking(Booking $booking): void
    {
        if ($booking->is_manual || ! $booking->package?->isIndividual()) {
            return;
        }

        $teacherUser = $booking->loadMissing('teacher.user')->teacher?->user;

        if (! $teacherUser) {
            return;
        }

        $firstSession = $booking->sessions->sortBy('scheduled_at')->first();

        $this->notifications->send($teacherUser, new IndividualBookingConfirmed(
            $booking->id,
            $booking->loadMissing('student.user')->student?->user?->name ?? '',
            $booking->package->title,
            $booking->sessions_total,
            $firstSession?->scheduled_at,
            $booking->isExtension(),
        ), $booking->isExtension() ? 'booking.extension_confirmed_for_teacher' : 'booking.confirmed_for_teacher');
    }

    private function assertPackageBookable(Package $package): void
    {
        // isBookable() يشمل status='active' + (للجماعية) وجود موعد جلسة لم يمضِ بعد،
        // فالباقة الجماعية التي مرّت كل تواريخ جدولها تُرفض هنا قبل أي فحص تعارض.
        if (! $package->isBookable()) {
            throw ValidationException::withMessages([
                'package' => ['هذه الباقة غير متاحة للحجز'],
            ]);
        }
    }

    /**
     * "قائم لم ينتهِ" = طلب/حجز بحالة pending_teacher_confirmation أو
     * pending_payment أو confirmed أو active — أي شيء لم يُلغَ/يُرفض/ينتهِ/يكتمل
     * بعد. مُطبَّق على كل مسارات إنشاء الحجز (ذاتي فردي/جماعي ويدوي من الأدمن)
     * بلا استثناء، فالقيد على الطالب لا على من يُنشئ الحجز نيابةً عنه.
     *
     * "انتهى" لا يُشتَرط فيها اكتمال sessions_used فعلياً (SessionService يضبطها
     * completed عندها، لكن ذلك يتطلب تسجيل حضور/غياب صريحاً) — فمعيار الانتهاء
     * الحاسم هنا هو الوقت: انقضاء موعد آخر جلسة من جلسات الحجز (بدايتها + مدتها)،
     * بصرف النظر عمّا إذا حضر الطالب فعلياً أم لا. هذا يمنع بقاء حجز "قائم" للأبد
     * لطالب اشترك ولم يحضر أياً من جلساته في وقتها.
     */
    private function assertNoOpenBookingForPackage(Student $student, Package $package): void
    {
        $hasOpenBooking = Booking::where('student_id', $student->id)
            ->where('package_id', $package->id)
            ->open()
            ->exists();

        if ($hasOpenBooking) {
            throw ValidationException::withMessages([
                'package' => ['لا يمكن الاشتراك في هذه الباقة لأن لديك اشتراكًا قائمًا لم ينتهِ بعد.'],
            ]);
        }
    }

    /**
     * من يحق له حجز الباقة حسب جمهورها (الحجز الذاتي فقط — الأدمن يحجز يدوياً لمن يشاء):
     * باقة الحملة لحملة سارية تقبل الحساب (Campaign::admits — العامة لأي حساب، والخاصة لمن
     * سجّل من رابطها ولو حوّل حسابه)، وحساب الحملة قبل تحويله لا يحجز الباقات العادية
     * المدفوعة — يراها فقط. الباقة المجانية مستثناة: لا شيء يُدفع فيها.
     */
    private function assertAudienceAllows(Student $student, Package $package): void
    {
        $user = $student->loadMissing('user')->user;

        if ($package->isCampaign()) {
            $campaign = $package->loadMissing('campaign')->campaign;

            if (! $campaign?->isOpen()) {
                throw ValidationException::withMessages([
                    'package' => ['هذا العرض غير متاح للحجز حالياً'],
                ]);
            }

            if (! $campaign->admits($user)) {
                throw ValidationException::withMessages([
                    'package' => ['هذا العرض متاح للحسابات الجديدة المسجلة من رابط الحملة فقط'],
                ]);
            }

            return;
        }

        if ($user?->isUnconvertedCampaignAccount() && ! $package->is_trial) {
            throw ValidationException::withMessages([
                'account' => ['حوّل حسابك إلى حساب طبيعي لتتمكن من حجز هذه الباقة'],
            ]);
        }
    }

    /**
     * حقوق "مرة واحدة" — داخل معاملة الحجز نفسها وبعد قفل، فلا ينجح طلبان متزامنان معاً.
     * الطلب المرفوض/المنتهي (cancelled/expired) أو المحذوف لا يستهلك الحق.
     *
     * - الباقة المجانية: مرة لكل بريد مع كل معلم — البريد بعد التوحيد (EmailNormalizer)،
     *   وحساب الأخ (بلا بريد) يُحسب على بريد الحساب الأساسي، والزائر والمسجّل يتشاركان الحد.
     *   والحساب نفسه (وعائلته) يُفحص أيضاً — من سجّل برقمه بلا بريد لا يتكرر حقه.
     *   القفل على صف المعلم: كل طلبات تجربته تمر بالتتابع.
     * - باقة الحملة: max_uses_per_user حجزاً لكل حساب على كل باقات حملتها مجتمعة (null = بلا
     *   حد). القفل على صف الطالب.
     */
    private function assertOneTimeRightsAvailable(Student $student, Package $package): void
    {
        if ($package->is_trial) {
            Teacher::whereKey($package->teacher_id)->lockForUpdate()->first();

            if ($this->trialUsedByStudent($student, $package->teacher_id)) {
                throw ValidationException::withMessages([
                    'package' => ['استخدمت الجلسة المجانية مع هذا المعلم مسبقاً — يحق لكل حساب جلسة مجانية واحدة مع كل معلم'],
                ]);
            }
        }

        if ($package->isCampaign()) {
            Student::whereKey($student->id)->lockForUpdate()->first();

            $campaign = $package->loadMissing('campaign')->campaign;

            if ($this->campaignUsesLeft($student, $campaign) === 0) {
                throw ValidationException::withMessages([
                    'package' => [$campaign->max_uses_per_user === 1
                        ? 'يحق لك حجز باقة واحدة فقط من باقات هذه الحملة وقد استخدمت هذا الحق'
                        : "يحق لك حجز {$campaign->max_uses_per_user} باقات من هذه الحملة وقد استنفدتها"],
                ]);
            }
        }
    }

    /**
     * @param  int|null  $familyUserId  الحساب الأساسي للعائلة (primary_user_id ?? id) — يغطي من سجّل برقمه بلا
     *                                  بريد، فلا يتجاوز الحد لمجرد غياب البريد
     */
    public function trialUsedWithTeacher(?string $normalizedEmail, int $teacherId, ?int $familyUserId = null): bool
    {
        if ($normalizedEmail === null && $familyUserId === null) {
            return false;
        }

        return Booking::query()
            ->where('teacher_id', $teacherId)
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->whereHas('package', fn ($q) => $q->where('is_trial', true))
            ->whereHas('student.user', fn ($u) => $u->where(function ($w) use ($normalizedEmail, $familyUserId) {
                if ($familyUserId !== null) {
                    $w->orWhere('id', $familyUserId)->orWhere('primary_user_id', $familyUserId);
                }

                if ($normalizedEmail !== null) {
                    $w->orWhere('normalized_email', $normalizedEmail)
                        ->orWhereHas('primaryAccount', fn ($p) => $p->where('normalized_email', $normalizedEmail));
                }
            }))
            ->exists();
    }

    /**
     * الحجوزات المتبقية للحساب من باقات الحملة — null = بلا حد. الطلب الملغى/المنتهي لا يُحسب.
     * للفحص الملزم (assertOneTimeRightsAvailable) وللعرض في صفحة الحملة وملف المعلم.
     */
    public function campaignUsesLeft(Student $student, Campaign $campaign): ?int
    {
        if ($campaign->max_uses_per_user === null) {
            return null;
        }

        $used = Booking::where('student_id', $student->id)
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->whereHas('package', fn ($q) => $q->where('packages.campaign_id', $campaign->id))
            ->count();

        return max(0, $campaign->max_uses_per_user - $used);
    }

    /** فحص الباقة المجانية لطالب مسجّل — بريده وحساب عائلته معاً (assertOneTimeRightsAvailable، وللعرض في ملف المعلم) */
    public function trialUsedByStudent(Student $student, int $teacherId): bool
    {
        $user = $student->loadMissing('user.primaryAccount')->user;

        return $this->trialUsedWithTeacher(
            EmailNormalizer::normalize($user?->contactEmail()),
            $teacherId,
            $user ? ($user->primary_user_id ?? $user->id) : null,
        );
    }

    /**
     * حجوزات الطالب القائمة (Booking::open) على هذه الباقات، أحدثها لكل باقة — لعرض
     * حالته على بطاقات ملف المعلم. الطلب الفردي الذي مضى موعده دون رد يُبطَل كسْلاً
     * أولاً (حجوزات هذا الطالب فقط)، وإلا يظهر "بانتظار موافقة المعلم" على طلب باطل.
     *
     * @param  array<int>  $packageIds
     * @return Collection<int, Booking> مفهرسة بـ package_id
     */
    public function openBookingsForPackages(Student $student, array $packageIds): Collection
    {
        if ($packageIds === []) {
            return collect();
        }

        $query = fn () => Booking::where('student_id', $student->id)
            ->whereIn('package_id', $packageIds)
            ->open();

        $query()->where('status', 'pending_teacher_confirmation')->get()
            ->each(fn (Booking $booking) => $this->expirePendingTeacherConfirmationIfNeeded($booking));

        // الأصلي أولاً — تمديده المعلَّق (بانتظار المعلم/الدفع) لا يحل محله في حالة البطاقة
        return $query()
            ->orderByRaw('parent_booking_id IS NULL DESC')
            ->orderByDesc('id')
            ->get(['id', 'package_id', 'parent_booking_id', 'status', 'hold_expires_at', 'requested_date', 'requested_start_time', 'requested_slots', 'requested_timezone', 'sessions_remaining'])
            ->unique('package_id')
            ->keyBy('package_id');
    }

    private function studentTimezone(Student $student): string
    {
        return $student->loadMissing('user')->user->timezone ?? 'UTC';
    }

    /**
     * عمداً update() وليس increment() — increment() ينفّذ UPDATE مباشراً في قاعدة
     * البيانات متجاوزاً حدث saving، فلا يعمل PackageObserver (الإغلاق التلقائي عند full).
     *
     * الباقة الفردية لا نصاب لها (راجع PackageObserver) — capacity=1 فيها، وقيد
     * chk_packages_enrolled (enrolled_count <= capacity) كان يُفشل تأكيد ثاني حجز
     * على نفس الباقة (موافقة المعلم على المجانية، أو webhook الدفع على المدفوعة).
     */
    private function incrementEnrolledCount(Package $package): void
    {
        // الفردية: capacity=1 تعني "طالب واحد لكل جلسة" لا للباقة كلها (راجع PackageObserver) — العدّاد
        // يقف عند السعة (يكفي لعرض "عليها حجوزات")، وإلا يكسر ثاني حجز مؤكَّد قيد chk_packages_enrolled
        if ($package->isIndividual() && $package->enrolled_count >= $package->capacity) {
            return;
        }

        $package->update(['enrolled_count' => $package->enrolled_count + 1]);
    }

    /**
     * سعر الحجز: بعدد الباقة نفسه هو سعرها المعتمد المخزَّن، والحرة بعدد آخر سعر الجلسة × العدد
     * (PricingService::calculatePackagePrice) بسعر الساعة ونسبة المنصة المعتمدين.
     *
     * @return array{student_price: float, platform_revenue: float}
     */
    private function priceFor(Package $package, int $sessionsCount): array
    {
        if ($sessionsCount === $package->sessions_count) {
            return [
                'student_price' => (float) $package->student_price,
                'platform_revenue' => (float) $package->platform_revenue,
            ];
        }

        return $this->pricing->calculatePackagePrice($package, (float) $package->teacher_price, (float) $package->platform_margin_percent, $sessionsCount);
    }

    /**
     * $sessionsCount: عدد جلسات الباقة الحرة الذي اختاره الطالب (عدد مواعيده) — بلاه عدد الباقة.
     */
    private function createBookingRecord(Student $student, Package $package, array $overrides = [], ?int $sessionsCount = null): Booking
    {
        $sessionsCount ??= $package->sessions_count;
        $price = $this->priceFor($package, $sessionsCount);

        return Booking::create(array_merge([
            'reference' => 'BK-'.strtoupper(Str::random(10)),
            'student_id' => $student->id,
            'teacher_id' => $package->teacher_id,
            'package_id' => $package->id,
            'amount_paid' => $price['student_price'],
            // صافي المعلم = ما دفعه الطالب − حصة المنصة (الهامش يُخصم من سعر المعلم، لا يُضاف فوقه)
            'teacher_amount' => round($price['student_price'] - $price['platform_revenue'], 2),
            'platform_amount' => $price['platform_revenue'],
            'margin_percent_snapshot' => $package->platform_margin_percent,
            'currency' => $package->currency,
            // باقة الحملة: المعلم يأخذ راتباً ثابتاً عنها — الحجز خارج المستحقات وتعويض الغياب
            'excluded_from_payouts' => $package->isCampaign(),
            'sessions_total' => $sessionsCount,
            'sessions_used' => 0,
            'sessions_remaining' => $sessionsCount,
            'expires_at' => $package->validity_days ? now()->addDays($package->validity_days)->toDateString() : null,
            'status' => 'pending_payment',
            'hold_expires_at' => now()->addMinutes((int) $this->settings->get('booking_payment_hold_minutes', 15)),
        ], $overrides));
    }

    /**
     * بلا كود، تُعاد مصفوفة فارغة فلا يتغيّر شيء في createBookingRecord. بكود،
     * تحجز استخدام الكوبون فوراً (CouponService::validateAndReserve، داخل نفس
     * معاملة إنشاء الحجز الحالية) وتُرجع القيم المعدَّلة لتجاوز القيم الافتراضية
     * المشتقة من الباقة مباشرة. الفشل (كود غير صالح/منتهٍ/مستنفَد) يرمي
     * ValidationException فيُلغي المعاملة كلها تلقائياً — لا حجز بلا كود صالح.
     *
     * @return array<string, mixed>
     */
    private function resolveCouponOverrides(?string $couponCode, Package $package, ?int $sessionsCount = null): array
    {
        if (! $couponCode) {
            return [];
        }

        $result = $this->coupons->validateAndReserve($couponCode, $package, $this->priceFor($package, $sessionsCount ?? $package->sessions_count));

        return [
            'coupon_id' => $result['coupon']->id,
            'discount_amount' => $result['discountAmount'],
            'amount_paid' => $result['amountPaid'],
            'teacher_amount' => $result['teacherAmount'],
            'platform_amount' => $result['platformAmount'],
        ];
    }

    /**
     * updateOrCreate لا create: الحجز الملغى/المنتهي (مهلة دفع انقضت) لا يحذف صف حضوره،
     * فكانت إعادة الانضمام لنفس المجموعة تصطدم بقيد (class_session_id, student_id) الفريد
     * بخطأ 500. assertNoOpenBookingForPackage يضمن مسبقاً أن الحجز القديم غير قائم.
     */
    private function registerAttendee(ClassSession $session, Student $student, Booking $booking): SessionAttendee
    {
        return SessionAttendee::updateOrCreate(
            ['class_session_id' => $session->id, 'student_id' => $student->id],
            ['booking_id' => $booking->id, 'attendance' => 'registered'],
        );
    }

    private function createPendingPayment(Booking $booking): Payment
    {
        return Payment::create([
            'booking_id' => $booking->id,
            'student_id' => $booking->student_id,
            'amount' => $booking->amount_paid,
            'provider_amount' => $booking->teacher_amount,
            'platform_amount' => $booking->platform_amount,
            'currency' => $booking->currency,
            'method' => 'stripe',
            'status' => 'pending',
        ]);
    }

    private function createManualPayment(Booking $booking): Payment
    {
        return Payment::create([
            'booking_id' => $booking->id,
            'student_id' => $booking->student_id,
            'amount' => $booking->amount_paid,
            'provider_amount' => $booking->teacher_amount,
            'platform_amount' => $booking->platform_amount,
            'currency' => $booking->currency,
            'method' => 'manual',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    /**
     * جماعية فقط الآن (والحجز اليدوي لباقة جماعية) — تُرجع جلسات الباقة الموجودة
     * أو تُنشئها لأول مرة. كل صف في package_schedules هو تاريخ جلسة فعلي اختاره
     * المعلم صراحةً من روزنامة (لا تكرار أسبوعي تلقائي) — PackageService يضمن
     * أن عدد الصفوف يساوي sessions_count بالضبط، فكل صف يصبح جلسة واحدة مرتّبة
     * زمنياً. الفردية لا تملك جدولاً زمنياً على الإطلاق — انظر sessionsFromSlots.
     *
     * المنضم لاحقاً لا يُسجَّل في الملغاة (لا تُعقد)، ويُسجَّل في التعويضية كبقية
     * المجموعة — حصته تُصرف عنها بدل أصليتها التي فاتته (ClassSession::payableBookingIdsBySession)،
     * فلا يتجاوز مستحقه منه sessions_total. الفحص على وجود الجلسات يسبق الفلترة عمداً كي
     * لا يُعاد توليدها من الجدول إن لم يبقَ منها شيء صالح.
     */
    private function sessionsFor(Package $package, Booking $ownerBooking): Collection
    {
        $existing = ClassSession::whereHas('booking', fn ($q) => $q->where('package_id', $package->id))
            ->orderBy('sequence_no')
            ->get();

        if ($existing->isNotEmpty()) {
            return $existing
                ->reject(fn (ClassSession $session) => $session->status === 'cancelled')
                ->values();
        }

        $schedules = $package->schedules()->orderBy('date')->orderBy('start_time')->get();

        if ($schedules->isEmpty()) {
            throw ValidationException::withMessages([
                'package' => ['لا يوجد جدول محدد لهذه الباقة بعد — تواصل مع المعلم'],
            ]);
        }

        $durationMinutes = $this->defaultSessionDurationMinutes();

        return $schedules->values()->map(function ($schedule, int $index) use ($ownerBooking, $package, $durationMinutes) {
            // نفس اللحظة التي يعرضها StudentPackageResource للطالب (starts_at) — مصدر واحد
            $scheduledAt = $schedule->startsAt($package->schedule_timezone);

            return $ownerBooking->sessions()->create([
                'teacher_id' => $package->teacher_id,
                'sequence_no' => $index + 1,
                'scheduled_at' => $scheduledAt,
                'duration_min' => $durationMinutes,
                'status' => 'scheduled',
            ]);
        });
    }

    /**
     * فردية فقط — جلسة واحدة لكل لحظة في $anchors (موعد مستقل اختاره الطالب/الأدمن
     * لكل جلسة على حدة)، مرتَّبة زمنياً بحيث sequence_no يطابق ترتيب حدوثها الفعلي.
     */
    private function sessionsFromSlots(Package $package, Booking $ownerBooking, Collection $anchors): Collection
    {
        $durationMinutes = $this->defaultSessionDurationMinutes();
        $firstSequence = $this->nextSequenceNo($ownerBooking);

        return $anchors->values()->map(function (Carbon $anchor, int $i) use ($ownerBooking, $package, $durationMinutes, $firstSequence) {
            return $ownerBooking->sessions()->create([
                'teacher_id' => $package->teacher_id,
                'sequence_no' => $firstSequence + $i,
                'scheduled_at' => $anchor,
                'duration_min' => $durationMinutes,
                'status' => 'scheduled',
            ]);
        });
    }

    /**
     * جلسات التمديد تكمل ترقيم الاشتراك (الأصلي وتمديداته السابقة): باقة من 4 → التمديد يبدأ بالجلسة 5.
     */
    private function nextSequenceNo(Booking $booking): int
    {
        if (! $booking->isExtension()) {
            return 1;
        }

        $chainIds = Booking::query()
            ->where(fn ($q) => $q->whereKey($booking->parent_booking_id)
                ->orWhere('parent_booking_id', $booking->parent_booking_id))
            ->whereKeyNot($booking->id)
            // تمديد سابق انتهت مهلة دفعه تبقى جلساته في الجدول — لا تُحسب في الترقيم
            ->whereIn('status', self::EXTENDABLE_STATUSES)
            ->pluck('id');

        return (int) ClassSession::whereIn('booking_id', $chainIds)->max('sequence_no') + 1;
    }

    /**
     * كل الجلسات مدتها ثابتة (session_duration_minutes) — سياسة منصة، لا يتحكم
     * بها المعلم إطلاقاً ولا تُشتق من end_time الجدول (end_time نفسه محسوب من
     * هذا الإعداد عند حفظ الجدول في PackageService::syncSchedules).
     */
    private function defaultSessionDurationMinutes(): int
    {
        return (int) $this->settings->get('session_duration_minutes', 60);
    }
}
