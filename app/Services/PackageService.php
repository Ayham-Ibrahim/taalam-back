<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackageSchedule;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\CampaignPackageAssigned;
use App\Notifications\FlexiblePackageAddedByAdmin;
use App\Support\CurriculumStageGrades;
use App\Traits\LogsAuditEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PackageService
{
    use LogsAuditEvents;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly NotificationService $notifications,
        private readonly PricingService $pricing,
        private readonly PackageApprovalService $approval,
    ) {}

    /**
     * باقة حرة يضيفها الأدمن باسم معلم — باقة عامة عادية بكل شيء (المعلم يأخذ سعر ساعته
     * ويعدّلها لاحقاً كأي باقة معتمدة عبر updateApproved)، لكنها تُعتمد فوراً بنسبة المنصة
     * التي يحددها الأدمن بدل دورة مسودة→مراجعة. أيامها أيام توفّر المعلم بلا ساعات (ساعات
     * توفّره العامة). قرار الأدمن يتجاوز سقف الحرة (assertFlexibleQuota) لكنها تُحسب منه بعدها.
     */
    public function createFlexibleForTeacher(Teacher $teacher, User $admin, array $data, bool $notify = true): Package
    {
        if ($teacher->isTrainingCenter() || ! $teacher->isVerified()) {
            throw ValidationException::withMessages([
                'teacher' => ['يجب أن يكون المعلم موثّقاً وليس مركزاً تدريبياً'],
            ]);
        }

        $days = $teacher->availabilitySlots()->pluck('day_of_week')->map(fn ($d) => (int) $d)->unique()->sort()->values();

        if ($days->isEmpty()) {
            throw ValidationException::withMessages([
                'schedules' => ['المعلم لم يحدد أيام توفّره بعد — الباقة الحرة تُتاح في أيام توفّره'],
            ]);
        }

        $this->assertFlexibleRange((int) $data['sessions_count'], (int) $data['max_sessions']);

        return DB::transaction(function () use ($teacher, $admin, $data, $days, $notify) {
            $package = Package::create([
                'teacher_id' => $teacher->id,
                'schedule_timezone' => $teacher->loadMissing('user')->user->timezone ?? 'UTC',
                'title' => $data['title'],
                'grades' => ! empty($data['grades']) ? array_values($data['grades']) : null,
                'description' => $data['description'] ?? null,
                'subject_id' => $data['subject_id'],
                'session_format' => 'individual',
                'is_trial' => false,
                'is_flexible' => true,
                'capacity' => 1,
                'sessions_count' => $data['sessions_count'],
                'max_sessions' => $data['max_sessions'],
                'teacher_price' => $data['teacher_price'],
                'status' => 'pending_approval',
                'submitted_at' => now(),
            ]);

            if (! empty($data['curriculum_ids'])) {
                $package->curricula()->sync($data['curriculum_ids']);
            }

            $this->syncStages($package, null);

            foreach ($days as $day) {
                $package->schedules()->create(['day_of_week' => $day]);
            }

            $this->audit('package.flexible_created_by_admin', $package, [], [
                'teacher_id' => $teacher->id,
                'teacher_price' => (float) $package->teacher_price,
                'sessions_count' => $package->sessions_count,
                'max_sessions' => $package->max_sessions,
            ], null, $admin->id);

            // نفس اعتماد الباقات العادية: فحص نطاق النسبة وحساب سعر الطالب وعائد المنصة
            $this->approval->approve($package, $admin, (float) $data['platform_margin_percent']);

            if ($notify) {
                DB::afterCommit(fn () => $this->notifications->send(
                    $teacher->user,
                    new FlexiblePackageAddedByAdmin($package),
                    'package.flexible_added_by_admin',
                ));
            }

            return $package->fresh(['curricula', 'stages', 'schedules', 'teacher.user:id,name', 'subject:id,name_ar']);
        });
    }

    /**
     * باقات حرة تلقائية عند توثيق المعلم (TeacherService::approve) — باقة لكل مادة من مواد
     * ملفه، بالإعدادات: سعر المعلم للجلسة (افتراضياً 10) ونسبة المنصة (150% → 25 للطالب)
     * والجلسات بين حد أدنى وأعلى (1–10). تحترم سقف الحرة لكل معلم (max_flexible_packages_per_teacher):
     * لا تتجاوز المتبقي منه، والمادة التي لها باقة حرة عامة أصلاً تُتخطّى. بلا إشعار منفصل —
     * إشعار التوثيق نفسه يصل المعلم.
     *
     * @return list<Package>
     */
    public function createAutoFlexiblePackages(Teacher $teacher, User $admin): array
    {
        if ($teacher->isTrainingCenter()) {
            return [];
        }

        $remaining = $this->flexibleQuota($teacher)['remaining'];

        $coveredSubjectIds = $teacher->packages()
            ->where('is_flexible', true)
            ->where('audience', Package::AUDIENCE_PUBLIC)
            ->whereNull('teacher_deleted_at')
            ->pluck('subject_id')
            ->all();

        $subjects = $teacher->subjects()->orderBy('subjects.id')->get()
            ->reject(fn ($subject) => in_array($subject->id, $coveredSubjectIds))
            ->take($remaining);

        $data = [
            'description' => 'باقة فردية مرنة — اختر عدد الجلسات الذي يناسبك ضمن الحدود المتاحة، وادفع سعر الجلسة × العدد.',
            'sessions_count' => (int) $this->settings->get('auto_flexible_min_sessions', 1),
            'max_sessions' => (int) $this->settings->get('auto_flexible_max_sessions', 10),
            'teacher_price' => (float) $this->settings->get('auto_flexible_teacher_price', 10),
            'platform_margin_percent' => (float) $this->settings->get('auto_flexible_margin_percent', 150),
            'curriculum_ids' => $teacher->teacher_type === 'school' ? $teacher->curricula()->pluck('curricula.id')->all() : [],
            'grades' => $teacher->teacher_type === 'school' ? ($teacher->grades ?? []) : [],
        ];

        return $subjects->map(fn ($subject) => $this->createFlexibleForTeacher($teacher, $admin, [
            ...$data,
            'title' => "باقة حرة – {$subject->name_ar}",
            'subject_id' => $subject->id,
        ], notify: false))->values()->all();
    }

    /**
     * باقة حملة مخفضة ينشئها الأدمن باسم معلم — فردية دائماً، نشطة فوراً بلا دورة مراجعة
     * وهامش: السعر الذي يحدده الأدمن هو سعر الطالب، ومبلغه كله للمنصة (teacher_price = 0،
     * platform_revenue = السعر) لأن المعلم يأخذ عنها راتباً شهرياً ثابتاً. حجزها ينتقل
     * إلى الدفع مباشرة بلا موافقة المعلم (BookingService::requestIndividualBooking)، وتظهر
     * لحسابات الحملة فقط. أوقاتها نوافذ يحددها الأدمن (syncCampaignSchedules) لا أيام توفّر المعلم.
     */
    public function createCampaignPackage(Teacher $teacher, User $admin, array $data): Package
    {
        if ($teacher->isTrainingCenter() || ! $teacher->isVerified()) {
            throw ValidationException::withMessages([
                'teacher_id' => ['يجب أن يكون المعلم موثّقاً وليس مركزاً تدريبياً'],
            ]);
        }

        return DB::transaction(function () use ($teacher, $admin, $data) {
            $price = round((float) $data['price'], 2);

            $package = Package::create([
                'teacher_id' => $teacher->id,
                // الأدمن يُدخل ساعات النوافذ بمنطقته هو (أو المحددة صراحةً) لا منطقة المعلم
                'schedule_timezone' => $data['schedule_timezone'] ?? $admin->timezone ?? 'UTC',
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'subject_id' => $data['subject_id'] ?? null,
                'session_format' => 'individual',
                'is_trial' => false,
                'audience' => Package::AUDIENCE_CAMPAIGN,
                'campaign_id' => $data['campaign_id'],
                'capacity' => 1,
                'sessions_count' => $data['sessions_count'],
                'teacher_price' => 0,
                'platform_margin_percent' => 100,
                'student_price' => $price,
                'original_price' => $data['original_price'] ?? null,
                'platform_revenue' => $price,
                'grades' => ! empty($data['grades']) ? array_values($data['grades']) : null,
                'status' => 'active',
                'submitted_at' => now(),
                'approved_at' => now(),
                'approved_by' => $admin->id,
            ]);

            if (! empty($data['curriculum_ids'])) {
                $package->curricula()->sync($data['curriculum_ids']);
            }

            $this->syncStages($package, $data['stage_ids'] ?? null);

            $this->syncCampaignSchedules($package, $data['schedules']);

            $this->audit('package.campaign_created', $package, [], [
                'teacher_id' => $teacher->id,
                'campaign_id' => $package->campaign_id,
                'student_price' => $price,
                'sessions_count' => $package->sessions_count,
            ], null, $admin->id);

            DB::afterCommit(fn () => $this->notifications->send(
                $teacher->user,
                new CampaignPackageAssigned($package),
                'package.campaign_assigned',
            ));

            return $package->fresh(['curricula', 'stages', 'schedules', 'teacher.user:id,name', 'subject:id,name_ar', 'campaign:id,name,slug']);
        });
    }

    /** ربط باقة حملة بحملة (أو نقلها) — الحجوزات القائمة تبقى محسوبة على الحملة التي تتبعها الباقة الآن */
    public function assignCampaign(Package $package, User $admin, int $campaignId): Package
    {
        $old = $package->campaign_id;

        $package->update(['campaign_id' => $campaignId]);

        $this->audit('package.campaign_linked', $package, ['campaign_id' => $old], ['campaign_id' => $campaignId], null, $admin->id);

        return $package->fresh(['curricula', 'stages', 'schedules', 'teacher.user:id,name', 'subject:id,name_ar', 'campaign:id,name,slug']);
    }

    /**
     * تعديل باقة حملة من الأدمن — بلا دورة موافقة (هو من يحدد سعرها أصلاً). كل الحقول تُستبدل
     * بما فيها النوافذ والمناهج والصفوف (المراحل تُشتق منها — syncStages). الحجوزات القائمة لا
     * تتأثر: مبلغها وعدد جلساتها ومواعيدها لقطة وقت الحجز، والتعديل يسري على الحجوزات الجديدة.
     */
    public function updateCampaignPackage(Package $package, User $admin, array $data): Package
    {
        if (! $package->isCampaign()) {
            throw ValidationException::withMessages([
                'package' => ['هذه ليست باقة حملة'],
            ]);
        }

        return DB::transaction(function () use ($package, $admin, $data) {
            $price = round((float) $data['price'], 2);
            $previous = $this->stageSource($package);
            $old = $package->only(['title', 'campaign_id', 'sessions_count', 'student_price', 'original_price', 'grades']);

            $package->update([
                'campaign_id' => $data['campaign_id'],
                'schedule_timezone' => $data['schedule_timezone'] ?? $package->schedule_timezone,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'subject_id' => $data['subject_id'] ?? null,
                'sessions_count' => $data['sessions_count'],
                'student_price' => $price,
                'original_price' => $data['original_price'] ?? null,
                'platform_revenue' => $price,
                'grades' => ! empty($data['grades']) ? array_values($data['grades']) : null,
            ]);

            $package->curricula()->sync($data['curriculum_ids'] ?? []);
            $this->syncStages($package, $data['stage_ids'] ?? null, $previous);

            $package->schedules()->delete();
            $this->syncCampaignSchedules($package, $data['schedules']);

            $this->audit('package.campaign_updated', $package, $old, $package->only(array_keys($old)), null, $admin->id);

            return $package->fresh(['curricula', 'stages', 'schedules', 'teacher.user:id,name', 'subject:id,name_ar', 'campaign:id,name,slug']);
        });
    }

    public function createDraft(Teacher $teacher, array $data): Package
    {
        if ($teacher->isTrainingCenter()) {
            throw ValidationException::withMessages([
                'teacher_type' => ['المراكز التدريبية لا يمكنها إنشاء باقات — الدورات التدريبية فقط'],
            ]);
        }

        if (! $teacher->isVerified()) {
            throw ValidationException::withMessages([
                'teacher_status' => ['يجب توثيق الحساب أولاً قبل إنشاء باقة'],
            ]);
        }

        $data = $this->applyFlexibleValues($this->applyTrialPackageValues($data, false), $teacher);

        $curriculumIds = $data['curriculum_ids'] ?? [];
        $stageIds = $data['stage_ids'] ?? [];
        $schedules = $data['schedules'] ?? [];
        unset($data['curriculum_ids'], $data['stage_ids'], $data['schedules']);

        // أرقام صفوف صِرفة (1-12) بلا جدول تصنيف — عمود JSON مباشر على الباقة
        // لا علاقة pivot تحتاج sync()، بعكس stage_ids/curriculum_ids.
        $data['grades'] = ! empty($data['grades']) ? array_values($data['grades']) : null;

        $package = Package::create(array_merge($data, [
            'teacher_id' => $teacher->id,
            'status' => 'draft',
            // منطقة المعلم وقت إنشاء الجدول — تُستخدَم لاحقاً لتحويل أوقات package_schedules
            // الخام (start_time) إلى UTC بدقة بدل افتراضها UTC ساذجاً (BookingService::sessionsFor)
            'schedule_timezone' => $teacher->loadMissing('user')->user->timezone ?? 'UTC',
        ]));

        if ($curriculumIds) {
            $package->curricula()->sync($curriculumIds);
        }

        $this->syncStages($package, $stageIds);

        if ($schedules) {
            $this->syncSchedules($package, $schedules, $teacher);
        }

        return $package->fresh(['curricula', 'stages', 'schedules']);
    }

    /**
     * المسودة والمرفوضة — تعديل المرفوضة يعيدها مسودة ليُصلحها المعلم ويرسلها من جديد،
     * ويبقى rejection_reason ظاهراً له حتى إعادة الإرسال (submitForApproval يمسحه).
     */
    public function updateDraft(Package $package, array $data): Package
    {
        if (! in_array($package->status, ['draft', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => ['هذا النموذج للمسودة فقط — الباقة المعتمدة يُعدَّل عنوانها ووصفها وسعرها وعدد جلساتها من تعديل الباقة المعتمدة'],
            ]);
        }

        $wasRejected = $package->status === 'rejected';

        $data = $this->applyFlexibleValues($this->applyTrialPackageValues($data, $package->is_trial), $package->teacher, $package);

        // المرفوضة لا تُحسب من سقف الحرة — عودتها مسودة حرة تستهلك منه من جديد
        // (applyFlexibleValues لا يفحصه لباقة حرة أصلاً)
        if ($wasRejected && $data['is_flexible'] && $package->is_flexible) {
            $this->assertFlexibleQuota($package->teacher);
        }

        if ($wasRejected) {
            $data['status'] = 'draft';
        }

        $curriculumIds = $data['curriculum_ids'] ?? null;
        $stageIds = $data['stage_ids'] ?? null;
        $schedules = $data['schedules'] ?? null;
        unset($data['curriculum_ids'], $data['stage_ids'], $data['schedules']);

        if (array_key_exists('grades', $data) && empty($data['grades'])) {
            $data['grades'] = null;
        }

        $previous = $this->stageSource($package);

        $package->fill($data);
        $package->save();

        if ($curriculumIds !== null) {
            $package->curricula()->sync($curriculumIds);
        }

        $this->syncStages($package, $stageIds, $previous);

        if ($schedules !== null) {
            // الساعات تُعاد إدخالها الآن — بمنطقة المعلم الحالية لا منطقته وقت إنشاء المسودة
            $package->update(['schedule_timezone' => $package->teacher->loadMissing('user')->user->timezone ?? $package->schedule_timezone]);
            $this->syncSchedules($package, $schedules, $package->teacher);
        }

        return $package->fresh(['curricula', 'stages', 'schedules']);
    }

    /**
     * تعديل باقة معتمدة (نشطة/ممتلئة/معطّلة) بلا إعادتها للمراجعة — الحجوزات القائمة لا تتأثر
     * بأي شيء هنا: مبلغها وعدد جلساتها نسخة وقت الحجز (createBookingRecord)، والتمديد يُسعَّر
     * من الاشتراك الأصلي لا من الباقة.
     *
     * - العنوان والوصف والمادة والمناهج والمراحل والصفوف: فوراً.
     * - سعر الساعة: يُحفظ في pending_teacher_price وتبقى الباقة قابلة للحجز بسعرها الحالي حتى
     *   يعتمده الأدمن (PackageApprovalService::approvePriceChange). إرسال السعر الحالي نفسه
     *   يلغي طلب تغيير معلّق.
     * - عدد الجلسات: فوراً، ويُعاد حساب سعر الطالب بنفس سعر الساعة ونسبة المنصة المعتمدين.
     *   الجماعية جلساتها مشتركة بين كل المنضمين وتتولّد من جدولها عند أول انضمام
     *   (BookingService::sessionsFor) — فلا يتغير عددها إلا قبل أي حجز، ومع تواريخ جديدة
     *   بعدد الجلسات الجديد.
     * - الحرة: عدد الجلسات حدها الأدنى (بنفس قاعدة العدد أعلاه)، وحدها الأعلى (max_sessions) فوراً.
     * - المجانية: جلسة واحدة بسعر صفر وبلا تصنيف دائماً، فالعنوان والوصف فقط.
     */
    public function updateApproved(Package $package, array $data, User $user): Package
    {
        if (! in_array($package->status, ['active', 'full', 'disabled'], true)) {
            throw ValidationException::withMessages([
                'status' => ['هذا التعديل للباقات المعتمدة فقط — المسودة تُعدَّل من نموذج الباقة نفسه'],
            ]);
        }

        $priceChanged = array_key_exists('teacher_price', $data)
            && round((float) $data['teacher_price'], 2) !== round((float) ($package->pending_teacher_price ?? $package->teacher_price), 2);
        $countChanged = array_key_exists('sessions_count', $data)
            && (int) $data['sessions_count'] !== $package->sessions_count;
        $maxChanged = array_key_exists('max_sessions', $data)
            && (int) $data['max_sessions'] !== $package->max_sessions;

        if ($maxChanged && ! $package->isFlexible()) {
            throw ValidationException::withMessages([
                'max_sessions' => ['الحد الأعلى للجلسات خاص بالباقة الحرة'],
            ]);
        }

        if ($package->isFlexible() && ($countChanged || $maxChanged)) {
            $this->assertFlexibleRange(
                (int) ($data['sessions_count'] ?? $package->sessions_count),
                (int) ($data['max_sessions'] ?? $package->max_sessions),
            );
        }

        $taxonomyFields = array_intersect_key($data, array_flip(['subject_id', 'curriculum_ids', 'stage_ids', 'grades']));

        if ($package->is_trial && ($priceChanged || $countChanged || $taxonomyFields)) {
            throw ValidationException::withMessages([
                'package' => ['الباقة المجانية جلسة واحدة بسعر صفر — يمكن تعديل عنوانها ووصفها فقط'],
            ]);
        }

        if ($countChanged && ! $package->isIndividual()) {
            if ($package->bookings()->exists()) {
                throw ValidationException::withMessages([
                    'sessions_count' => ['لا يمكن تغيير عدد جلسات باقة جماعية عليها حجوزات — جلساتها مشتركة بين المنضمين'],
                ]);
            }

            if (empty($data['schedules'])) {
                throw ValidationException::withMessages([
                    'schedules' => ['حدّد تاريخاً لكل جلسة من جلسات الباقة الجديدة'],
                ]);
            }
        }

        return DB::transaction(function () use ($package, $data, $user, $priceChanged, $countChanged, $maxChanged) {
            $snapshot = fn () => $package->only(['title', 'description', 'subject_id', 'grades', 'sessions_count', 'max_sessions', 'student_price', 'platform_revenue', 'pending_teacher_price']) + [
                'curriculum_ids' => $package->curricula()->pluck('curricula.id')->sort()->values()->all(),
                'stage_ids' => $package->stages()->pluck('stages.id')->sort()->values()->all(),
            ];
            $old = $snapshot();
            $previous = $this->stageSource($package);

            $package->fill(array_intersect_key($data, array_flip(['title', 'description', 'subject_id'])));

            if (array_key_exists('grades', $data)) {
                $package->grades = ! empty($data['grades']) ? array_values($data['grades']) : null;
            }

            if (array_key_exists('curriculum_ids', $data)) {
                $package->curricula()->sync($data['curriculum_ids'] ?? []);
            }

            $this->syncStages($package, array_key_exists('stage_ids', $data) ? ($data['stage_ids'] ?? []) : null, $previous);

            // الحد الأعلى للحرة لا يمس السعر (سعر الجلسة ثابت) — فوراً كالعنوان
            if ($maxChanged) {
                $package->max_sessions = (int) $data['max_sessions'];
            }

            if ($countChanged) {
                $package->sessions_count = (int) $data['sessions_count'];
                $computed = $this->pricing->calculatePackagePrice(
                    $package,
                    (float) $package->teacher_price,
                    (float) $package->platform_margin_percent,
                );
                $package->student_price = $computed['student_price'];
                $package->platform_revenue = $computed['platform_revenue'];
            }

            if ($priceChanged) {
                $newPrice = round((float) $data['teacher_price'], 2);
                $backToCurrent = $newPrice === round((float) $package->teacher_price, 2);

                $package->pending_teacher_price = $backToCurrent ? null : $newPrice;
                $package->price_change_requested_at = $backToCurrent ? null : now();
                $package->price_change_rejection_reason = null;
            }

            $package->save();

            if ($countChanged && ! $package->isIndividual()) {
                // التواريخ تُدخل الآن بمنطقة المعلم الحالية (نفس updateDraft)
                $package->update(['schedule_timezone' => $package->teacher->loadMissing('user')->user->timezone ?? $package->schedule_timezone]);
                $this->syncSchedules($package, $data['schedules'], $package->teacher);
            }

            $this->audit('package.updated_after_approval', $package, $old, $snapshot(), null, $user->id);

            return $package->fresh(['curricula', 'stages', 'schedules', 'subject:id,name_ar']);
        });
    }

    /** ما تُشتق منه المراحل — لمعرفة إن غيّره هذا الحفظ فعلاً */
    private function stageSource(Package $package): array
    {
        return [
            collect($package->grades)->map(fn ($g) => (int) $g)->sort()->values()->all(),
            $package->curricula()->pluck('curricula.id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        ];
    }

    /**
     * المراحل تُشتق من الصفوف والمناهج هنا لا من الواجهة. $previous (عند التعديل):
     * إن لم تتغير الصفوف ولا المناهج تبقى المراحل المحفوظة كما هي حرفياً — تعديل
     * عنوان باقة قديمة لا يمس بياناتها. بلا صفوف، أو صفوف لا مرحلة تغطيها: المُرسَل.
     */
    private function syncStages(Package $package, ?array $requestedIds, ?array $previous = null): void
    {
        $current = $this->stageSource($package);
        [$grades, $curriculumIds] = $current;

        if ($grades !== [] && $current === $previous) {
            return;
        }

        $derivedIds = CurriculumStageGrades::stagesForSelection($curriculumIds, $grades)->pluck('id')->all();

        if ($derivedIds !== []) {
            $package->stages()->sync($derivedIds);
        } elseif ($requestedIds !== null) {
            $package->stages()->sync($requestedIds);
        }
    }

    /**
     * باقة التجربة المجانية: جلسة واحدة فردية بسعر صفر — تُفرض هنا لا في الطلب وحده، ومعها
     * تُمسح المادة والمناهج والمراحل والصفوف والخصم (تحويل مسودة عادية إلى مجانية لا يُبقي
     * بيانات مضللة منها). الموافقة تمر كالمعتاد: teacher_price=0 يعطي student_price=0 أياً كانت
     * نسبة المنصة.
     */
    private function applyTrialPackageValues(array $data, bool $currentlyTrial): array
    {
        if (! ($data['is_trial'] ?? $currentlyTrial)) {
            return $data;
        }

        return array_merge($data, [
            'is_trial' => true,
            'session_format' => 'individual',
            'is_flexible' => false,
            'capacity' => 1,
            'sessions_count' => 1,
            'teacher_price' => 0,
            'subject_id' => null,
            'discount_percent' => null,
            'grades' => null,
            'curriculum_ids' => [],
            'stage_ids' => [],
        ]);
    }

    /**
     * الباقة الحرة فردية وغير مجانية فقط: sessions_count حدها الأدنى وmax_sessions حدها الأعلى،
     * وكلاهما يحدده المعلم. غيرها لا حد أعلى لها — تحويل مسودة حرة إلى ثابتة أو جماعية يمسحه.
     */
    private function applyFlexibleValues(array $data, Teacher $teacher, ?Package $current = null): array
    {
        $flexible = (bool) ($data['is_flexible'] ?? $current?->is_flexible ?? false)
            && ($data['session_format'] ?? $current?->session_format) === 'individual'
            && ! ($data['is_trial'] ?? $current?->is_trial ?? false);

        if (! $flexible) {
            return array_merge($data, ['is_flexible' => false, 'max_sessions' => null]);
        }

        // التحويل إلى حرة فقط يستهلك من السقف — مسودة حرة أصلاً تبقى كما هي ولو خُفّض السقف بعدها
        if (! $current?->is_flexible) {
            $this->assertFlexibleQuota($teacher);
        }

        $min = (int) ($data['sessions_count'] ?? $current?->sessions_count);
        $max = (int) ($data['max_sessions'] ?? $current?->max_sessions);
        $this->assertFlexibleRange($min, $max);

        return array_merge($data, ['is_flexible' => true, 'max_sessions' => $max]);
    }

    /** حالات تُحسب من سقف الباقات الحرة — المرفوضة خارجه حتى يعدّلها المعلم فتعود مسودة، والمؤرشفة انتهت */
    private const FLEXIBLE_QUOTA_STATUSES = ['draft', 'pending_approval', 'active', 'full', 'disabled'];

    /**
     * سقف الأدمن لعدد باقات المعلم الحرة (max_flexible_packages_per_teacher) وما استُهلك منه —
     * تعرضه الواجهة للمعلم مسبقاً، ويفرضه assertFlexibleQuota. صفر يمنعها كلياً.
     *
     * @return array{limit: int, used: int, remaining: int}
     */
    public function flexibleQuota(Teacher $teacher): array
    {
        $limit = max(0, (int) $this->settings->get('max_flexible_packages_per_teacher', 1));

        $used = $teacher->packages()
            ->where('is_flexible', true)
            ->whereIn('status', self::FLEXIBLE_QUOTA_STATUSES)
            ->whereNull('teacher_deleted_at') // حذفها المعلم — معطّلة لكنها لا تستهلك من سقفه
            ->count();

        return ['limit' => $limit, 'used' => $used, 'remaining' => max(0, $limit - $used)];
    }

    private function assertFlexibleQuota(Teacher $teacher): void
    {
        ['limit' => $limit, 'remaining' => $remaining] = $this->flexibleQuota($teacher);

        if ($remaining === 0) {
            throw ValidationException::withMessages([
                'is_flexible' => [$limit === 0
                    ? 'الباقات الحرة غير متاحة حالياً'
                    : "وصلت للحد الأقصى من الباقات الحرة ({$limit}) — احذف أو أرشف باقة حرة أو حوّلها لباقة ثابتة لإضافة غيرها"],
            ]);
        }
    }

    private function assertFlexibleRange(int $min, int $max): void
    {
        if ($max < $min) {
            throw ValidationException::withMessages([
                'max_sessions' => ['الحد الأعلى للجلسات يجب ألا يقل عن الحد الأدنى'],
            ]);
        }
    }

    /**
     * أوقات باقة فردية معتمدة (نشطة/ممتلئة/معطّلة) — دون باقي حقولها ودون إعادة مراجعة: الأوقات
     * لا تمس السعر ولا المستحقات، وتُقرأ فقط عند عرض الأوقات المتاحة وفحص الحجز الجديد.
     * الجلسات المحجوزة سابقاً مواعيدها ثابتة في class_sessions فلا تتأثر. المسودة تُعدَّل
     * عبر updateDraft، والجماعية مواعيدها تواريخ جلسات فعلية فلا تُعدَّل هنا.
     */
    public function updateIndividualSchedules(Package $package, array $schedules, User $user): Package
    {
        if (! $package->isIndividual() || $package->isCampaign()) {
            throw ValidationException::withMessages([
                'package' => ['تعديل الأوقات متاح للباقات الفردية فقط'],
            ]);
        }

        if (! in_array($package->status, ['active', 'full', 'disabled'], true)) {
            throw ValidationException::withMessages([
                'status' => ['تُعدَّل أوقات المسودة من نموذج الباقة نفسه — هذا للباقات المعتمدة فقط'],
            ]);
        }

        return DB::transaction(function () use ($package, $schedules, $user) {
            $package->load('teacher.user');
            $before = $package->schedules()->get(['day_of_week', 'start_time', 'end_time'])->toArray();

            // الساعات تُدخل الآن بمنطقة المعلم الحالية
            $package->update(['schedule_timezone' => $package->teacher->user->timezone ?? $package->schedule_timezone]);
            $package->schedules()->delete();
            $this->syncIndividualSchedules($package, $schedules, $package->teacher);

            $after = $package->schedules()->get(['day_of_week', 'start_time', 'end_time'])->toArray();
            $this->audit('package.schedules_updated', $package, ['schedules' => $before], ['schedules' => $after], null, $user->id);

            return $package->fresh(['curricula', 'stages', 'schedules']);
        });
    }

    /**
     * يضبط أوقات كل باقات المعلم الفردية (مسودة/نشطة/ممتلئة/معطّلة، لا الحملة ولا قيد المراجعة)
     * على أوقات توفّره في ملفه الشخصي — في معاملة واحدة: إما كلها أو لا شيء. كتعديل باقة
     * واحدة (updateIndividualSchedules): الحجوزات السابقة لا تتأثر، ولا إعادة مراجعة.
     *
     * @return int عدد الباقات التي ضُبطت
     */
    public function applyAvailabilityToAllPackages(Teacher $teacher, User $user): int
    {
        $rows = $this->availabilityScheduleRows($teacher);

        if ($rows === []) {
            throw ValidationException::withMessages([
                'availability' => ['لم تحدد أيام وساعات توفّرك في ملفك الشخصي بعد — أضفها من الإعدادات أولاً'],
            ]);
        }

        $packages = $teacher->packages()
            ->where('session_format', 'individual')
            ->where('audience', Package::AUDIENCE_PUBLIC)
            ->whereIn('status', ['draft', 'active', 'full', 'disabled'])
            ->get();

        if ($packages->isEmpty()) {
            throw ValidationException::withMessages([
                'packages' => ['لا توجد باقات فردية يمكن ضبط أوقاتها'],
            ]);
        }

        DB::transaction(function () use ($packages, $rows, $teacher, $user) {
            $timezone = $teacher->loadMissing('user')->user->timezone;

            foreach ($packages as $package) {
                $before = $package->schedules()->get(['day_of_week', 'start_time', 'end_time'])->toArray();

                $package->update(['schedule_timezone' => $timezone ?? $package->schedule_timezone]);
                $package->schedules()->delete();
                $this->syncIndividualSchedules($package, $rows, $teacher);

                $after = $package->schedules()->get(['day_of_week', 'start_time', 'end_time'])->toArray();
                $this->audit('package.schedules_updated', $package, ['schedules' => $before], ['schedules' => $after], 'ضبط جماعي على أوقات التوفّر', $user->id);
            }
        });

        return $packages->count();
    }

    /**
     * أوقات توفّر الملف الشخصي → صفوف أوقات باقة، بنفس منطق شبكة الساعات في الواجهة
     * (PackageTimesBuilder): الساعات الكاملة الواقعة داخل كل نافذة فقط، ويوم توفّر بلا نافذة
     * متاح طوال اليوم. ساعات متتالية = نطاق، وساعة منفردة = ساعة محددة، و24:00 ليست H:i
     * صالحة فكتلة تنتهي بمنتصف الليل تصبح نطاقاً حتى 23:00 + ساعة 23:00.
     */
    private function availabilityScheduleRows(Teacher $teacher): array
    {
        $windows = $teacher->availabilityTimes()->get(['day_of_week', 'start_time', 'end_time']);
        $rows = [];

        foreach ($teacher->availabilitySlots()->pluck('day_of_week')->map(fn ($d) => (int) $d)->unique()->sort() as $day) {
            $dayWindows = $windows->where('day_of_week', $day);
            $hours = [];

            if ($dayWindows->isEmpty()) {
                $hours = range(0, 23);
            } else {
                foreach ($dayWindows as $window) {
                    $from = (int) ceil($this->minutesOfDay(substr((string) $window->start_time, 0, 5)) / 60);
                    $to = intdiv($this->minutesOfDay(substr((string) $window->end_time, 0, 5)), 60);
                    $hours = array_merge($hours, $from < $to ? range($from, $to - 1) : []);
                }
            }

            $hours = array_values(array_unique($hours));
            sort($hours);

            for ($i = 0; $i < count($hours); $i = $j + 1) {
                for ($j = $i; $j + 1 < count($hours) && $hours[$j + 1] === $hours[$j] + 1; $j++);

                $first = $hours[$i];
                $last = $hours[$j];
                $hh = fn (int $h) => sprintf('%02d:00', $h);

                if ($first === $last) {
                    $rows[] = ['day_of_week' => $day, 'type' => PackageSchedule::SLOT_FIXED, 'start_time' => $hh($first)];
                } elseif ($last === 23) {
                    $rows[] = ['day_of_week' => $day, 'type' => PackageSchedule::SLOT_RANGE, 'start_time' => $hh($first), 'end_time' => $hh(23)];
                    $rows[] = ['day_of_week' => $day, 'type' => PackageSchedule::SLOT_FIXED, 'start_time' => $hh(23)];
                } else {
                    $rows[] = ['day_of_week' => $day, 'type' => PackageSchedule::SLOT_RANGE, 'start_time' => $hh($first), 'end_time' => $hh($last + 1)];
                }
            }
        }

        return $rows;
    }

    public function submitForApproval(Package $package): Package
    {
        // المرفوضة لا تُرسل كما هي — تعديلها أولاً يعيدها مسودة (updateDraft)
        if ($package->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => [$package->status === 'rejected'
                    ? 'عدّل الباقة المرفوضة أولاً ثم أرسلها للمراجعة'
                    : 'لا يمكن إرسال الباقة للمراجعة من هذه الحالة'],
            ]);
        }

        // سبب رفض سابق (مرفوضة عُدّلت فعادت مسودة) يبقى ظاهراً حتى هنا
        $package->update(['status' => 'pending_approval', 'submitted_at' => now(), 'rejection_reason' => null]);

        $this->audit('package.submitted', $package);

        return $package;
    }

    public function disable(Package $package): Package
    {
        if (! in_array($package->status, ['active', 'full'], true)) {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن تعطيل الباقة من هذه الحالة'],
            ]);
        }

        if ($package->hasLiveOrImminentSessions()) {
            throw ValidationException::withMessages([
                'session' => ['لا يمكن تعطيل الباقة لوجود جلسات نشطة أو ستبدأ خلال ٢٤ ساعة — يجب انتظار انتهائها أو إلغاؤها أولاً.'],
            ]);
        }

        $package->update(['status' => 'disabled']);

        $this->audit('package.disabled', $package);

        return $package;
    }

    /**
     * حذف من شاشة المالك — بطريقتين حسب وجود حجوزات:
     * - بلا أي حجز قط (ولا حتى محذوف ناعماً): حذف ناعم.
     * - عليها حجوزات: لا حذف، لأن علاقة Booking::package() لا تحمل withTrashed فالحذف
     *   يكسر الجلسات والمستحقات والتقارير — بل تعطيل (active/full → disabled) مع
     *   teacher_deleted_at فتختفي من قائمة المعلم. تبقى كأي معطّلة: لا حجوزات جديدة،
     *   والمشترك الحالي يكمل جلساته ويمكنه التمديد. بلا شرط الجلسات الوشيكة الذي على disable()
     *   (قرار عمل): الحذف لا يلغي أي جلسة، فالجارية والقريبة تُعقد كالمعتاد.
     */
    public function delete(Package $package, User $user): void
    {
        if (! $package->bookings()->withTrashed()->exists()) {
            $package->delete();

            $this->audit('package.deleted', $package, $package->only(['title', 'status']), [], null, $user->id);

            return;
        }

        if ($package->teacher_deleted_at !== null) {
            throw ValidationException::withMessages([
                'package' => ['هذه الباقة محذوفة مسبقاً'],
            ]);
        }

        $old = $package->only(['status', 'teacher_deleted_at']);

        $package->update([
            'status' => in_array($package->status, ['active', 'full'], true) ? 'disabled' : $package->status,
            'teacher_deleted_at' => now(),
        ]);

        $this->audit('package.deleted_by_teacher', $package, $old, $package->only(['status', 'teacher_deleted_at']), null, $user->id);
    }

    /**
     * عكس disable() — لا حاجة لفحص جلسات هنا: الباقة المعطّلة أصلاً غير قابلة
     * للحجز (isBookable/scopeBookable يشترطان status='active')، فلا جلسات
     * جديدة قد تنشأ عليها وهي معطّلة لتُفحَص.
     */
    public function enable(Package $package): Package
    {
        if ($package->status !== 'disabled') {
            throw ValidationException::withMessages([
                'status' => ['يمكن إعادة التفعيل فقط لباقة معطّلة'],
            ]);
        }

        // حذفها المعلم (PackageService::delete) — تفعيلها يجعلها نشطة وهي مخفية من قائمته
        if ($package->teacher_deleted_at !== null) {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن إعادة تفعيل باقة حذفها المعلم'],
            ]);
        }

        $package->update(['status' => 'active']);

        $this->audit('package.enabled', $package);

        return $package;
    }

    /**
     * نوافذ باقة الحملة — بلا ربط بأيام توفّر المعلم (الأدمن يحددها). كل صف يوم أسبوع مع
     * ساعات اختيارية (بلا ساعات = اليوم كله)، ويجب أن تتسع النافذة لجلسة كاملة على الأقل.
     */
    private function syncCampaignSchedules(Package $package, array $schedules): void
    {
        $durationMinutes = (int) $this->settings->get('session_duration_minutes', 60);

        foreach ($schedules as $schedule) {
            $start = $schedule['start_time'] ?? null;
            $end = $schedule['end_time'] ?? null;

            if ($start && $end && Carbon::parse($start)->diffInMinutes(Carbon::parse($end)) < $durationMinutes) {
                throw ValidationException::withMessages([
                    'schedules' => ["كل وقت متاح يجب أن يتسع لجلسة كاملة ({$durationMinutes} دقيقة) على الأقل"],
                ]);
            }

            $package->schedules()->create([
                'day_of_week' => (int) $schedule['day_of_week'],
                'start_time' => $start,
                'end_time' => $end,
            ]);
        }
    }

    /**
     * الجدول الثابت — يُستبدل بالكامل مع كل تحديث، وليس تعديلاً تراكمياً.
     *
     * جماعية: كل صف هو تاريخ جلسة فعلي يختاره المعلم صراحةً من روزنامة — لا تكرار
     *   أسبوعي تلقائي إطلاقاً، فيجب أن يساوي عدد الصفوف sessions_count بالضبط.
     *   day_of_week يُشتق من كل تاريخ، وend_time من إعداد session_duration_minutes
     *   (ثابتة، غير قابلة لتحكم المعلم).
     * فردية: أوقات أسبوعية يحجز الطالب منها فوراً (syncIndividualSchedules).
     */
    private function syncSchedules(Package $package, array $schedules, Teacher $teacher): void
    {
        $package->schedules()->delete();

        if ($package->session_format === 'individual') {
            $this->syncIndividualSchedules($package, $schedules, $teacher);

            return;
        }

        if (count($schedules) !== $package->sessions_count) {
            throw ValidationException::withMessages([
                'schedules' => ["يجب تحديد تاريخ لكل جلسة من جلسات الباقة ({$package->sessions_count}) — لا تكرار تلقائي"],
            ]);
        }

        $durationMinutes = (int) $this->settings->get('session_duration_minutes', 60);

        foreach ($schedules as $schedule) {
            $date = Carbon::parse($schedule['date']);
            $endTime = Carbon::parse($schedule['start_time'])->addMinutes($durationMinutes)->format('H:i');

            $package->schedules()->create([
                'date' => $date->toDateString(),
                'day_of_week' => $date->dayOfWeek,
                'start_time' => $schedule['start_time'],
                'end_time' => $endTime,
            ]);
        }
    }

    /**
     * أوقات الباقة الفردية — بطريقتين أو بكلتيهما معاً، كل صف يوم أسبوع:
     * - نطاق (type=range): start_time–end_time، والطالب يبدأ في أي خطوة منه ما دامت الجلسة
     *   كلها داخله، فيجب أن يتسع لجلسة كاملة على الأقل.
     * - ساعة محددة (type=fixed): start_time بالضبط (end_time فارغ)، والجلسة تنتهي قبل منتصف الليل.
     * الساعات بمنطقة المعلم (schedule_timezone) وتحل محل ساعات توفّره العامة لهذه الباقة.
     *
     * بلا أي ساعات (أيام فقط) يبقى المنطق القديم: كل يوم ضمن أيام توفّره العامة
     * (availability_slots) والساعات من teacher_availability_times. الخلط بين يوم بساعات
     * ويوم بلا ساعات ممنوع — وإلا يختلف مصدر الساعات بين أيام الباقة نفسها.
     */
    private function syncIndividualSchedules(Package $package, array $schedules, Teacher $teacher): void
    {
        $timed = array_filter($schedules, fn (array $s) => filled($s['start_time'] ?? null));

        if ($timed === []) {
            $availableDays = $teacher->availabilitySlots()->pluck('day_of_week')->all();

            foreach (array_unique(array_map(fn (array $s) => (int) $s['day_of_week'], $schedules)) as $day) {
                if (! in_array($day, $availableDays, true)) {
                    throw ValidationException::withMessages([
                        'schedules' => ['اليوم المحدد ليس ضمن أيام توفّرك — أضِفه أولاً من إعدادات التوفر'],
                    ]);
                }

                $package->schedules()->create(['day_of_week' => $day]);
            }

            return;
        }

        if (count($timed) !== count($schedules)) {
            throw ValidationException::withMessages([
                'schedules' => ['حدّد نطاقاً أو ساعة لكل يوم مختار، أو اترك كل الأيام بلا ساعات لتُستخدم ساعات توفّرك العامة'],
            ]);
        }

        $durationMinutes = (int) $this->settings->get('session_duration_minutes', 60);
        $seen = [];

        foreach ($schedules as $schedule) {
            $day = (int) $schedule['day_of_week'];
            $start = Carbon::parse($schedule['start_time'])->format('H:i');
            $isRange = ($schedule['type'] ?? null) === PackageSchedule::SLOT_RANGE
                || (! isset($schedule['type']) && filled($schedule['end_time'] ?? null));
            $end = $isRange ? Carbon::parse($schedule['end_time'])->format('H:i') : null;
            $startMinutes = $this->minutesOfDay($start);

            // حدود النطاق بأنصاف الساعات فقط — فتقع كل بدايات الجلسات داخله على :00/:30 أيضاً
            if ($isRange && ($startMinutes % 30 !== 0 || $this->minutesOfDay($end) % 30 !== 0)) {
                throw ValidationException::withMessages([
                    'schedules' => ['بداية النطاق ونهايته يجب أن تكونا على رأس الساعة أو نصفها'],
                ]);
            }

            if ($isRange && $this->minutesOfDay($end) - $startMinutes < $durationMinutes) {
                throw ValidationException::withMessages([
                    'schedules' => ["كل نطاق يجب أن يتسع لجلسة كاملة ({$durationMinutes} دقيقة) على الأقل"],
                ]);
            }

            if (! $isRange && $startMinutes + $durationMinutes > 24 * 60) {
                throw ValidationException::withMessages([
                    'schedules' => ['الساعة المحددة يجب أن تسمح بانتهاء الجلسة قبل منتصف الليل'],
                ]);
            }

            $key = "{$day}|{$start}|{$end}";

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $package->schedules()->create([
                'day_of_week' => $day,
                'start_time' => $start,
                'end_time' => $end,
            ]);
        }
    }

    private function minutesOfDay(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
