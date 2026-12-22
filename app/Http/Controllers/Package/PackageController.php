<?php

namespace App\Http\Controllers\Package;

use App\Http\Controllers\Controller;
use App\Http\Requests\Package\ApprovePackagePriceChangeRequest;
use App\Http\Requests\Package\ApprovePackageRequest;
use App\Http\Requests\Package\CreatePackageRequest;
use App\Http\Requests\Package\CreateTeacherFlexiblePackageRequest;
use App\Http\Requests\Package\RejectPackageRequest;
use App\Http\Requests\Package\UpdateApprovedPackageRequest;
use App\Http\Requests\Package\UpdatePackageRequest;
use App\Http\Requests\Package\UpdatePackageSchedulesRequest;
use App\Http\Resources\Package\AdminPackageResource;
use App\Http\Resources\Package\StudentPackageResource;
use App\Http\Resources\Package\TeacherPackageResource;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Package;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PackageApprovalService;
use App\Services\PackageAvailabilityService;
use App\Services\PackageService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class PackageController extends Controller
{
    public function __construct(
        private readonly PackageService $packageService,
        private readonly PackageApprovalService $approvalService,
        private readonly BookingService $bookingService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Package::class);

        $user = $request->user();

        $packages = Package::query()
            ->select([
                'id', 'teacher_id', 'title', 'subject_id', 'session_format', 'is_flexible', 'is_trial', 'capacity',
                'enrolled_count', 'sessions_count', 'max_sessions',
                'teacher_price', 'platform_margin_percent', 'student_price', 'platform_revenue',
                'currency', 'discount_percent', 'grades', 'status', 'teacher_deleted_at', 'submitted_at', 'approved_at',
                'approved_by', 'rejection_reason', 'created_at', 'audience', 'schedule_timezone',
                'pending_teacher_price', 'price_change_requested_at', 'price_change_rejection_reason',
            ])
            ->with(['teacher:id,user_id,teacher_type', 'teacher.user:id,name', 'subject:id,name_ar', 'curricula:id,name_ar', 'schedules'])
            // can_delete بالـ Resource — نفس شرط PackageService::delete (حتى الحجوزات المحذوفة ناعماً)
            ->withExists(['bookings as has_bookings' => fn ($q) => $q->withTrashed()])
            ->when(! $user->isAdmin(), fn ($q) => $q->whereHas('teacher', fn ($t) => $t->where('user_id', $user->id)))
            // حذفها المعلم وعليها حجوزات (PackageService::delete) — تختفي من قائمته، والأدمن يراها
            ->when(! $user->isAdmin(), fn ($q) => $q->whereNull('teacher_deleted_at'))
            ->when(
                $user->isAdmin() && $request->filled('owner'),
                fn ($q) => $q->where('teacher_id', $request->integer('owner'))
            )
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('audience'), fn ($q) => $q->where('audience', $request->string('audience')))
            ->when($request->filled('subject_id'), fn ($q) => $q->where('subject_id', $request->integer('subject_id')))
            // بحث نصي (لوحة الأدمن): عنوان الباقة أو اسم المعلم أو المادة — على مستوى القاعدة لا الصفحة المحمّلة
            ->when($request->filled('q'), function ($q) use ($request) {
                $needle = '%'.trim($request->string('q')).'%';
                $q->where(fn ($w) => $w->where('title', 'like', $needle)
                    ->orWhereHas('teacher.user', fn ($u) => $u->where('name', 'like', $needle))
                    ->orWhereHas('subject', fn ($s) => $s->where('name_ar', 'like', $needle)));
            })
            // طلبات تغيير السعر بانتظار موافقة الأدمن
            ->when($request->boolean('pending_price_change'), fn ($q) => $q->whereNotNull('pending_teacher_price'))
            // منتقي باقات نمط "عرض خاص" بالهيرو (لوحة الأدمن) — يستثني الباقات
            // الجماعية التي خلصت كل مواعيدها (لا معنى لعرضها كـ"عرض خاص" حين
            // تنتهي)، الباقات الفردية تبقى كما هي دائماً
            ->when($request->boolean('bookable_only'), fn ($q) => $q->bookable())
            // منتقي باقات نمط "عرض خاص" بالهيرو (لوحة الأدمن) — يحتاج ترتيب بالسعر
            ->when($request->string('sort')->toString() === 'price_asc', fn ($q) => $q->orderBy('student_price'))
            ->when($request->string('sort')->toString() !== 'price_asc', fn ($q) => $q->latest())
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($packages->through(fn (Package $package) => $this->resourceFor($package, $user)));
    }

    /** الأدمن يضيف باقة حرة معتمدة باسم معلم (PackageService::createFlexibleForTeacher) */
    public function storeFlexibleForTeacher(CreateTeacherFlexiblePackageRequest $request, Teacher $teacher)
    {
        $package = $this->packageService->createFlexibleForTeacher($teacher, $request->user(), $request->validated());

        return $this->success(new AdminPackageResource($package), 'تمت إضافة الباقة الحرة وإبلاغ المعلم', 201);
    }

    public function store(CreatePackageRequest $request)
    {
        $teacher = $request->user()->loadMissing('teacher')->teacher;

        $package = $this->packageService->createDraft($teacher, $request->validated());

        return $this->success($this->resourceFor($package, $request->user()), 'تم إنشاء مسودة الباقة بنجاح', 201);
    }

    /**
     * تصفح عام لباقات معلم موثّق النشطة فقط (للحجز) — بيانات غير حساسة، بلا Policy
     * خاص، بنفس منطق TeacherSearchController العام. المعلم غير الموثّق لا تظهر باقاته.
     */
    /**
     * scopeBookable() — باقة جماعية انتهت كل جلساتها (لا موعد مستقبلي) تختفي
     * كلياً من قائمة الطالب العامة بدل أن تبقى ظاهرة موسومة "منتهية"، نفس
     * منطق استثناء الباقات المنتهية بمنتقي ويدجت "عرض خاص" بالهيرو تماماً.
     * الباقات الفردية تبقى كما هي دائماً (bookable() لا تستثنيها إطلاقاً).
     */
    public function indexForTeacher(Request $request, Teacher $teacher)
    {
        abort_unless($teacher->isVerified(), 404);

        $packages = Package::query()
            ->where('teacher_id', $teacher->id)
            ->bookable()
            // مسار عام بلا auth:sanctum — التوكن (إن أُرسل) يُقرأ يدوياً: باقات الحملة لحسابات الحملة فقط
            ->visibleTo($request->user('sanctum'))
            ->with(['subject:id,name_ar', 'curricula:id,name_ar', 'stages', 'schedules'])
            ->latest()
            // الفرونت (packageService.getByTeacher) بيلف على كل الصفحات حتى
            // آخرها فيضمن عرض كل باقات المعلم بلا سقف ثابت — افتراضي 20 هون
            // بس لو ما انبعت per_page صراحة (توافق مع أي مستهلك قديم للـAPI)
            ->paginate($request->integer('per_page', 20));

        $viewer = $this->viewerContext($request, $teacher, $packages->getCollection());

        return $this->paginate($packages->through(fn (Package $package) => (new StudentPackageResource($package))
            ->forViewer($viewer ? $viewer($package) : null)));
    }

    /**
     * وضع الطالب الحالي مع كل باقة (طلب قائم/اشتراك/حق مستهلك) — كي تعرض البطاقة
     * حالته بدل زر حجز ينتهي بخطأ "اشتراك قائم". null للزائر ولغير الطالب.
     *
     * @return (callable(Package): array)|null
     */
    private function viewerContext(Request $request, Teacher $teacher, Collection $packages): ?callable
    {
        $student = $request->user('sanctum')?->loadMissing('student')->student;

        if (! $student || $packages->isEmpty()) {
            return null;
        }

        $bookings = $this->bookingService->openBookingsForPackages($student, $packages->pluck('id')->all());
        $trialUsed = $packages->contains('is_trial', true) && $this->bookingService->trialUsedByStudent($student, $teacher->id);
        $campaignRightUsed = $packages->contains(fn (Package $p) => $p->isCampaign()) && $this->bookingService->campaignRightUsed($student);

        return function (Package $package) use ($bookings, $trialUsed, $campaignRightUsed) {
            $booking = $bookings->get($package->id);

            return [
                'booking' => $booking,
                // أقرب موعد طلبه الطالب — بعده يبطل الطلب إن لم يرد المعلم
                'requested_at' => $booking?->status === 'pending_teacher_confirmation'
                    ? $this->bookingService->requestedSlotAt($booking)
                    : null,
                'trial_used' => $package->is_trial && $trialUsed,
                'campaign_right_used' => $package->isCampaign() && $campaignRightUsed,
            ];
        };
    }

    public function show(Request $request, Package $package)
    {
        $this->authorize('view', $package);

        $package->load(['curricula', 'stages', 'schedules', 'teacher:id,user_id,teacher_type', 'teacher.user:id,name', 'subject:id,name_ar']);

        return $this->success($this->resourceFor($package, $request->user()));
    }

    /**
     * الأوقات المشغولة فعلاً على جدول معلم هذه الباقة ليوم معيّن — تغذّي عرض
     * "غير متاح" في واجهة الحجز قبل الإرسال، وليست الفحص الملزم (ذاك يبقى في
     * BookingService::conflicts وقت الحجز/الموافقة الفعلي، وقد يتغير الوضع
     * بين لحظة عرض هذا الـ endpoint ولحظة الإرسال الفعلية بسباق واقعي).
     *
     * $date يوم بتقويم الطالب هو (لا خادم UTC ساذج) — نحسب حدود ذلك اليوم
     * بمنطقته الزمنية الفعلية ثم نحوّلها لتوقيت النظام قبل الاستعلام، وإلا
     * تُفلَت جلسة تقع فعلياً ضمن هذا اليوم عند الطالب لكنها تعبر حدود اليوم
     * بتوقيت UTC (نفس ملاحظة BookingService::slotsToAnchors تماماً).
     */
    /**
     * أوقات البداية المتاحة للحجز الفوري بين from وto (تاريخان شاملان بمنطقة timezone) — جاهزة
     * بعد استبعاد المشغول وإجازات المعلم ومهلة التحضير، فلا تعيد الواجهة حساب قواعد الحجز.
     * date/start_time بالمنطقة المطلوبة: ما يُرسَل كما هو في slots عند الحجز إن طابقت منطقة
     * ملف الطالب (BookingService::studentTimezone). عام كـ busySlots لأن الزائر يحجز التجريبية.
     */
    public function availableSlots(Request $request, Package $package, PackageAvailabilityService $availability)
    {
        abort_unless($package->isBookable() && $package->isIndividual(), 404);

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'timezone' => ['nullable', 'timezone:all'],
        ]);

        $timezone = $validated['timezone'] ?? ($request->user('sanctum')?->timezone ?? 'UTC');

        if (Carbon::parse($validated['from'])->diffInDays(Carbon::parse($validated['to'])) >= PackageAvailabilityService::MAX_RANGE_DAYS) {
            return $this->error('المدى المطلوب يجب ألا يتجاوز '.PackageAvailabilityService::MAX_RANGE_DAYS.' يوماً', 422);
        }

        return $this->success([
            'timezone' => $timezone,
            'session_duration_minutes' => $availability->durationMinutes(),
            'min_notice_hours' => round($availability->minNoticeMinutes() / 60, 1),
            'max_advance_days' => $availability->maxAdvanceDays(),
            'slots' => $availability->availableStarts($package, $validated['from'], $validated['to'], $timezone),
        ]);
    }

    /**
     * الباقة المعطّلة غير قابلة للحجز لكنها قابلة للتمديد (BookingService::assertPackageExtendable) —
     * فيبقى عرض أوقات معلمها المشغولة لمن له علاقة فعلية بها: طالب له اشتراك مدفوع فيها، معلمها،
     * أو الأدمن. المؤرشفة لا تُمدَّد فلا استثناء لها.
     */
    private function mayExtendOnPackage(Request $request, Package $package): bool
    {
        $user = $request->user('sanctum');

        if (! $user || $package->status === 'archived') {
            return false;
        }

        if ($user->isAdmin() || $user->loadMissing('teacher')->teacher?->id === $package->teacher_id) {
            return true;
        }

        $studentId = $user->loadMissing('student')->student?->id;

        return $studentId !== null && $package->bookings()
            ->where('student_id', $studentId)
            ->whereIn('status', ['confirmed', 'active', 'completed'])
            ->exists();
    }

    /**
     * student_id (اختياري): المعلم يمدّد اشتراك طالبه بمواعيد يختارها (BookingService::createExtensionByTeacher)
     * فيحتاج انشغال الطالب أيضاً (جلساته مع أي معلم) كي لا يختار وقتاً يرفضه فحص التعارض. أوقات فقط
     * بلا تفاصيل، ولمعلم الباقة أو الأدمن فقط، ولطالب له حجز مع هذا المعلم — لا كشف لجدول أي طالب.
     *
     * @return Collection<int, ClassSession>
     */
    private function studentBusySessions(Request $request, Package $package, Carbon $dayStart, Carbon $dayEnd): Collection
    {
        $studentId = $request->integer('student_id');
        $user = $request->user('sanctum');

        if (! $studentId || ! $user) {
            return collect();
        }

        $isPackageTeacher = $user->isAdmin() || $user->loadMissing('teacher')->teacher?->id === $package->teacher_id;
        $isTheirStudent = Booking::where('student_id', $studentId)->where('teacher_id', $package->teacher_id)->exists();

        if (! $isPackageTeacher || ! $isTheirStudent) {
            return collect();
        }

        return ClassSession::query()
            ->whereIn('status', ['scheduled', 'active'])
            ->where('scheduled_at', '<', $dayEnd)
            ->where('scheduled_at', '>', $dayStart->copy()->subDay())
            ->whereHas('attendees', function ($attendees) use ($studentId) {
                $attendees->where('student_id', $studentId);
                ClassSession::constrainToLiveAttendee($attendees, excludeLapsedHolds: true);
            })
            ->get(['scheduled_at', 'duration_min']);
    }

    public function busySlots(Request $request, Package $package)
    {
        // عمداً بلا PackagePolicy::view (تلك تقصر الرؤية على المعلم المالك/الأدمن
        // فقط، بينما هذه المعلومة يحتاجها أي طالب يستكشف الحجز — نفس منطق
        // indexForTeacher العام: أي مستخدم موثَّق قد يحجز هذه الباقة يحتاج معرفة
        // متى معلمها مشغول فعلاً، بصرف النظر عن ملكيته لها).
        abort_unless($package->isBookable() || $this->mayExtendOnPackage($request, $package), 404);

        $date = $request->string('date')->value();
        abort_if(! $date, 422, 'التاريخ مطلوب');

        // timezone (اختياري): منطقة المتصفح التي حسبت فيها الواجهة $date فعلاً — قد تختلف
        // عن منطقة الملف الشخصي، وإلا يُجلَب يوم غير الذي تقارن به الواجهة.
        $timezone = $request->string('timezone')->value();
        abort_if($timezone && ! in_array($timezone, timezone_identifiers_list(), true), 422, 'المنطقة الزمنية غير صالحة');
        $timezone = $timezone ?: ($request->user('sanctum')?->timezone ?? 'UTC');

        $dayStart = Carbon::parse($date, $timezone)->startOfDay()->setTimezone(config('app.timezone'));
        $dayEnd = Carbon::parse($date, $timezone)->startOfDay()->addDay()->setTimezone(config('app.timezone'));

        /**
         * كان الاستعلام يعتمد على status=scheduled/active وحدها — صف class_sessions
         * يبقى بهذه الحالة إلى الأبد حتى بعد انتهاء مهلة دفع حجزه (expired) أو
         * إلغائه، فتظهر "جلسات شبح" غير حقيقية كأوقات مشغولة (أوقات مكررة/غير
         * موجودة فعلياً في جدول المعلم). نفس شرط "التزام قائم فعلاً" المستخدَم في
         * ClassSession::visibleTo وScheduleConflictService بالضبط — راجعهما.
         */
        $sessions = ClassSession::where('teacher_id', $package->teacher_id)
            ->whereIn('status', ['scheduled', 'active'])
            // تداخل مع اليوم لا بداية داخله: جلسة بدأت قبل منتصف الليل وتمتد بعده تشغل
            // هذا اليوم أيضاً. يوم سابق كامل هامش آمن لأي مدة جلسة، والتداخل الدقيق في filter أدناه.
            ->where('scheduled_at', '<', $dayEnd)
            ->where('scheduled_at', '>', $dayStart->copy()->subDay())
            ->where(fn ($q) => $q->whereDoesntHave('attendees')
                ->orWhereHas('attendees', fn ($a) => ClassSession::constrainToLiveAttendee($a, excludeLapsedHolds: true)))
            // جلسات هذه الباقة الجماعية نفسها (أنشأها أول منضم) ليست "انشغالاً" لمن
            // ينضم إليها لاحقاً — سيحضرها هو نفسه. نفس استثناء excludeSessionIds في
            // BookingService::joinGroupPackage، وإلا تظهر الباقة متعارضة مع نفسها.
            ->when($package->session_format === 'group', fn ($q) => $q->where(fn ($q2) => $q2
                ->whereNull('booking_id')
                ->orWhereDoesntHave('booking', fn ($b) => $b->where('package_id', $package->id))))
            ->get(['scheduled_at', 'duration_min'])
            ->concat($this->studentBusySessions($request, $package, $dayStart, $dayEnd))
            ->filter(function (ClassSession $session) use ($dayStart) {
                $end = $session->scheduled_at->copy()->addMinutes($session->duration_min);

                return $end->gt(now()) && $end->gt($dayStart);
            })
            ->values();

        return $this->success($sessions->map(fn (ClassSession $session) => [
            'start' => $session->scheduled_at->toIso8601String(),
            'end' => $session->scheduled_at->copy()->addMinutes($session->duration_min)->toIso8601String(),
        ])->values());
    }

    public function update(UpdatePackageRequest $request, Package $package)
    {
        $package = $this->packageService->updateDraft($package, $request->validated());

        return $this->success($this->resourceFor($package, $request->user()), 'تم تحديث الباقة بنجاح');
    }

    /** تعديل باقة معتمدة — تغيير السعر ينتظر موافقة الأدمن (PackageService::updateApproved) */
    public function updateApproved(UpdateApprovedPackageRequest $request, Package $package)
    {
        $package = $this->packageService->updateApproved($package, $request->validated(), $request->user());

        $message = $package->hasPendingPriceChange()
            ? 'تم حفظ التعديلات — السعر الجديد بانتظار موافقة الإدارة، والباقة متاحة بسعرها الحالي حتى ذلك'
            : 'تم تحديث الباقة — الحجوزات السابقة لا تتأثر';

        return $this->success($this->resourceFor($package, $request->user()), $message);
    }

    public function approvePriceChange(ApprovePackagePriceChangeRequest $request, Package $package)
    {
        $margin = $request->validated('platform_margin_percent');

        $package = $this->approvalService->approvePriceChange($package, $request->user(), $margin !== null ? (float) $margin : null);

        return $this->success($this->resourceFor($package, $request->user()), 'تم اعتماد السعر الجديد للباقة');
    }

    public function rejectPriceChange(RejectPackageRequest $request, Package $package)
    {
        $package = $this->approvalService->rejectPriceChange($package, $request->user(), $request->validated('reason'));

        return $this->success($this->resourceFor($package, $request->user()), 'تم رفض السعر الجديد — يبقى السعر الحالي');
    }

    /** سقف الباقات الحرة للمعلم وما استهلكه منه — PackageService::flexibleQuota */
    public function flexibleQuota(Request $request)
    {
        $teacher = $request->user()->loadMissing('teacher')->teacher;
        abort_unless($teacher !== null, 403);

        return $this->success($this->packageService->flexibleQuota($teacher));
    }

    /** يضبط كل باقات المعلم الفردية على أوقات توفّره في ملفه الشخصي — PackageService::applyAvailabilityToAllPackages */
    public function applyAvailabilityToAll(Request $request)
    {
        $user = $request->user();
        $teacher = $user->loadMissing('teacher')->teacher;
        abort_unless($teacher !== null, 403);

        $count = $this->packageService->applyAvailabilityToAllPackages($teacher, $user);

        return $this->success(['updated' => $count], "تم ضبط أوقات {$count} باقة على أوقات توفّرك — الحجوزات السابقة لا تتأثر");
    }

    /** أوقات باقة فردية معتمدة فقط — PackageService::updateIndividualSchedules */
    public function updateSchedules(UpdatePackageSchedulesRequest $request, Package $package)
    {
        $package = $this->packageService->updateIndividualSchedules($package, $request->validated('schedules'), $request->user());

        return $this->success($this->resourceFor($package, $request->user()), 'تم تحديث أوقات الباقة — الحجوزات السابقة لا تتأثر');
    }

    public function submit(Request $request, Package $package)
    {
        $this->authorize('submit', $package);

        $package = $this->packageService->submitForApproval($package);

        return $this->success($this->resourceFor($package, $request->user()), 'تم إرسال الباقة للمراجعة');
    }

    public function disable(Request $request, Package $package)
    {
        $this->authorize('disable', $package);

        $package = $this->packageService->disable($package);

        return $this->success($this->resourceFor($package, $request->user()), 'تم تعطيل الباقة');
    }

    public function enable(Request $request, Package $package)
    {
        $this->authorize('enable', $package);

        $package = $this->packageService->enable($package);

        return $this->success($this->resourceFor($package, $request->user()), 'تمت إعادة تفعيل الباقة');
    }

    public function destroy(Request $request, Package $package)
    {
        $this->authorize('delete', $package);

        $this->packageService->delete($package, $request->user());

        return $this->success(null, 'تم حذف الباقة');
    }

    public function approve(ApprovePackageRequest $request, Package $package)
    {
        $package = $this->approvalService->approve(
            $package,
            $request->user(),
            (float) $request->validated('platform_margin_percent'),
        );

        return $this->success($this->resourceFor($package, $request->user()), 'تمت الموافقة على الباقة');
    }

    public function reject(RejectPackageRequest $request, Package $package)
    {
        $package = $this->approvalService->reject($package, $request->user(), $request->validated('reason'));

        return $this->success($this->resourceFor($package, $request->user()), 'تم رفض الباقة');
    }

    /** وسم "مميزة" بصري بحت — متاح فقط على باقة معتمدة أصلاً (active/full)، بلا أي أثر على السعر */
    public function toggleFeatured(Request $request, Package $package)
    {
        $this->authorize('feature', Package::class);
        abort_unless(in_array($package->status, ['active', 'full'], true), 422, 'الباقة يجب أن تكون معتمدة أولاً');

        $package->update(['is_featured' => ! $package->is_featured]);

        return $this->success(
            $this->resourceFor($package, $request->user()),
            $package->is_featured ? 'تم تمييز الباقة' : 'تم إلغاء تمييز الباقة',
        );
    }

    private function resourceFor(Package $package, User $user): AdminPackageResource|TeacherPackageResource|StudentPackageResource
    {
        if ($user->isAdmin()) {
            return new AdminPackageResource($package);
        }

        if ($user->loadMissing('teacher')->teacher?->id === $package->teacher_id) {
            return new TeacherPackageResource($package);
        }

        return new StudentPackageResource($package);
    }
}
