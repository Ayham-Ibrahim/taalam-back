<?php

namespace App\Services;

use App\Models\AccountInvitation;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Enrollment;
use App\Models\LegalPage;
use App\Models\Teacher;
use App\Models\TeacherExperience;
use App\Models\TeacherFaq;
use App\Models\TeacherVideo;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Notifications\AccountCreatedByAdmin;
use App\Notifications\PasswordResetByAdmin;
use App\Notifications\TeacherEmailChangedByAdmin;
use App\Notifications\TeacherInvited;
use App\Notifications\TeacherVerificationReviewed;
use App\Support\PhoneNormalizer;
use App\Traits\LogsAuditEvents;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TeacherService
{
    use LogsAuditEvents;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly NotificationService $notifications,
        private readonly PackageService $packages,
    ) {}

    /**
     * RULE-01: لا تسجيل ذاتي للمعلمين — الأدمن فقط ينشئ الحساب ويدعو صاحبه لتفعيله.
     */
    public function invite(array $data, User $admin, ?int $notificationDelaySeconds = null): Teacher
    {
        return DB::transaction(function () use ($data, $admin, $notificationDelaySeconds) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'role' => 'teacher',
                'password' => null,
                'timezone' => $data['timezone'] ?? 'Asia/Riyadh',
            ]);

            $teacher = Teacher::create([
                'user_id' => $user->id,
                'teacher_type' => $data['teacher_type'],
                'status' => 'invited',
            ]);

            $invitation = AccountInvitation::create([
                'user_id' => $user->id,
                'invited_by' => $admin->id,
                'token' => Str::random(60),
                'expires_at' => now()->addHours((int) $this->settings->get('invitation_link_expiry_hours', 48)),
            ]);

            $this->notifications->send($user, new TeacherInvited($invitation), 'teacher.invited', $notificationDelaySeconds);

            $this->audit('teacher.invited', $teacher, [], [
                'teacher_type' => $teacher->teacher_type,
                'email' => $user->email,
            ]);

            return $teacher;
        });
    }

    /**
     * دخول فوري بلا خطوة قبول دعوة — الأدمن يضع كلمة المرور مباشرة (أو
     * تُولَّد آلياً عند الاستيراد الجماعي، انظر TeacherImportService)، الحساب
     * نشط لحظياً بحالة active_unverified (نفس نقطة انطلاق acceptInvitation)
     * فيرى المعلم عند أول دخول واجهة إكمال الملف + رفع الوثائق. بلا رابط دعوة
     * منتهي الصلاحية إطلاقاً — كلمة المرور تصله بالبريد، يدخل متى شاء.
     */
    public function createByAdmin(array $data, User $admin, ?int $notificationDelaySeconds = null): Teacher
    {
        // الدخول بالهاتف (CreatesAccountByPhone): الرقم وحده بلا بريد ولا كلمة مرور. app() لا حقن:
        // PhoneOtpService تعتمد على AuthService
        $loginPhone = app(PhoneOtpService::class)->adminCreatedLoginPhone($data['phone'] ?? null);

        return DB::transaction(function () use ($data, $admin, $notificationDelaySeconds, $loginPhone) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $loginPhone ?? $data['phone'] ?? null,
                'role' => 'teacher',
                'password' => $data['password'] ?? null,
                'is_active' => true,
                'timezone' => $data['timezone'] ?? 'Asia/Riyadh',
            ]);

            $teacher = Teacher::create([
                'user_id' => $user->id,
                'teacher_type' => $data['teacher_type'],
                'status' => 'active_unverified',
            ]);

            $this->notifications->send(
                $user,
                new AccountCreatedByAdmin('teacher', $loginPhone === null ? $data['password'] : null),
                'teacher.account_created',
                $notificationDelaySeconds,
            );

            $this->audit('teacher.account_created', $teacher, [], [
                'teacher_type' => $teacher->teacher_type,
                'email' => $user->email,
                'phone' => $user->phone,
            ]);

            return $teacher;
        });
    }

    /**
     * يوازي StudentService::resetPasswordByAdmin مع استثناء واحد: الطالب ليس له
     * حالة "invited" (لا خطوة دعوة له أصلاً)، أما المعلم المستورَد/المدعو
     * (invite()) فحسابه بلا كلمة مرور حتى يقبل الدعوة بنفسه؛ لو استخدم الأدمن
     * هذه الدالة عليه مباشرة بدل ذلك (لتفعيله فوراً بلا انتظار قبوله للدعوة)
     * وبقيت الحالة invited، تبقى شاشة "أكمل ملفك الشخصي" (CompleteTeacherProfilePage)
     * تخفي نموذج البيانات الشخصية بالكامل (مقيَّد بـ status === 'active_unverified'
     * فقط) — فيدخل المعلم برقم مرور فعّال لكن بلا أي طريق لرؤية نبذته المستورَدة
     * أو تعديلها أو حتى إرسال طلبه للمراجعة، عالق نهائياً. لذا نطبّق هنا نفس
     * انتقال الحالة الذي تُطبّقه acceptInvitation()/createByAdmin() عند التفعيل.
     */
    public function resetPasswordByAdmin(Teacher $teacher, string $newPassword, User $admin): void
    {
        $teacher->loadMissing('user');
        $user = $teacher->user;

        $user->update(['password' => $newPassword]);
        $user->tokens()->delete();

        if ($teacher->status === 'invited') {
            $teacher->update(['status' => 'active_unverified']);
        }

        $this->notifications->send($user, new PasswordResetByAdmin($newPassword), 'teacher.password_reset_by_admin');

        $this->audit('teacher.password_reset_by_admin', $teacher, [], [], null, $admin->id);
    }

    public function acceptInvitation(string $token, string $password, ?string $timezone = null): array
    {
        $invitation = AccountInvitation::with('user.teacher')->where('token', $token)->first();

        if (! $invitation || $invitation->isAccepted() || $invitation->isExpired()) {
            throw ValidationException::withMessages([
                'token' => ['رابط الدعوة غير صالح أو منتهي الصلاحية'],
            ]);
        }

        return DB::transaction(function () use ($invitation, $password, $timezone) {
            $user = $invitation->user;
            // قبول الدعوة يشترط الموافقة على سياسة المعلم (AcceptInvitationRequest)
            $user->update([
                'password' => $password,
                'is_active' => true,
                // منطقة متصفح المعلم لحظة القبول = مكانه الفعلي، تطغى على ما اختاره الأدمن عند الدعوة
                ...($timezone ? ['timezone' => $timezone] : []),
                ...LegalPage::acceptanceFor(LegalPage::TEACHER_POLICY),
            ]);

            $teacher = $user->teacher;
            // شرطي لا تعيين مباشر: الأدمن قد يكون أكمل ملف هذا المعلم بالكامل
            // نيابة عنه وهو ما زال "invited" (submitForVerification تقبل هذه
            // الحالة أيضاً الآن)، فتقدَّم حتى pending_verification أو verified
            // قبل أن يقبل المعلم دعوته أصلاً. تعيين غير شرطي هنا كان يُرجِعه
            // دائماً إلى active_unverified عند قبوله لاحقاً، ماحياً أي تقدُّم
            // أحرزه الأدمن بصمت.
            if ($teacher->status === 'invited') {
                $teacher->update(['status' => 'active_unverified']);
            }

            $invitation->update(['accepted_at' => now()]);

            $this->audit('teacher.invitation_accepted', $teacher);

            return [
                'user' => $user,
                'teacher' => $teacher,
                'token' => $user->createToken('api')->plainTextToken,
            ];
        });
    }

    /** $actor: من يعدّل — المعلم نفسه يضيف بريداً لحسابه الذي بلا بريد بلا تدقيق ولا إشعار "غيّره الأدمن" */
    public function updateProfile(Teacher $teacher, array $data, ?User $actor = null): Teacher
    {
        $subjectIds = $data['subject_ids'] ?? null;
        $curriculumIds = $data['curriculum_ids'] ?? null;
        $languageIds = $data['language_ids'] ?? null;
        $majorIds = $data['major_ids'] ?? null;
        $name = $data['name'] ?? null;
        $email = $data['email'] ?? null;
        // مفتاح موجود بقيمة null = مسح الرقم (للأدمن فقط — UpdateTeacherProfileRequest)
        $hasPhone = array_key_exists('phone', $data);
        $phone = $data['phone'] ?? null;

        unset($data['subject_ids'], $data['curriculum_ids'], $data['language_ids'], $data['major_ids'], $data['name'], $data['email'], $data['phone']);

        // name/email/phone تعيش على users لا teachers — Teacher::$fillable لا يتضمّنها
        // أصلاً، فمررها عبر fill() كان سيُتجاهَل بصمت دون أي تحديث فعلي.
        if ($name !== null || $email !== null || $hasPhone) {
            $teacher->loadMissing('user');
        }

        if ($name !== null && $name !== '') {
            $teacher->user->update(['name' => $name]);
        }

        // نفس الرقم بصيغة مكافئة ليس تغييراً — والمعلم لا يصل هنا برقم جديد متى كان وسيلة دخوله (PhoneUnchangedWhenLoginByPhone)
        $samePhone = $phone !== null && $teacher->user->normalized_phone !== null
            && PhoneNormalizer::toInternational($phone) === $teacher->user->normalized_phone;

        if ($hasPhone && $phone !== $teacher->user->phone && ! $samePhone) {
            $oldPhone = $teacher->user->phone;
            $teacher->user->update(['phone' => $phone]);

            if ($actor?->isAdmin()) {
                $this->audit('teacher.phone_updated_by_admin', $teacher, ['phone' => $oldPhone], ['phone' => $phone]);
            }
        }

        $addsOwnEmail = $email !== null && $email !== '' && $teacher->user->email === null
            && $actor !== null && $actor->id === $teacher->user_id;

        if ($addsOwnEmail) {
            $teacher->user->update(['email' => $email]);
        }

        // البريد حقل دخول حساس — يُعدَّل من الأدمن فقط (مضمون عبر UpdateTeacherProfileRequest)،
        // فيُسجَّل بسجل التدقيق كأي تعديل حساس آخر، بنفس قاعدة مسح الحقول القديمة: لا تغيير بصمت.
        elseif ($email !== null && $email !== '' && $email !== $teacher->user->email) {
            $oldEmail = $teacher->user->email;
            $teacher->user->update(['email' => $email]);
            $this->audit('teacher.email_updated_by_admin', $teacher, ['email' => $oldEmail], ['email' => $email]);
            $this->notifications->send(
                $teacher->user,
                new TeacherEmailChangedByAdmin($oldEmail, $email),
                'teacher.email_updated_by_admin',
            );
        }

        if (array_key_exists('grades', $data)) {
            $data['grades'] = ! empty($data['grades']) ? collect($data['grades'])->map(fn ($g) => (int) $g)->unique()->sort()->values()->all() : null;
        }

        $teacher->fill($data);

        // الصفوف للمعلم المدرسي فقط — بنفس منطق مسح المناهج أدناه عند تبديل النوع
        if ($teacher->teacher_type !== 'school') {
            $teacher->grades = null;
        }

        // اسم المركز بالإنجليزية والسجل التجاري خاصين بالمركز التدريبي فقط — أي نوع
        // آخر تُمسح هذه الحقول بدل أن تبقى عالقة بقيم قديمة لا تخص النوع الجديد
        // (نفس منطق مسح المناهج/التخصصات أدناه عند تبديل النوع).
        if ($teacher->teacher_type !== 'training_center') {
            $teacher->display_name_en = null;
            $teacher->commercial_register = null;
        }

        $teacher->save();

        if ($subjectIds !== null) {
            $teacher->subjects()->sync($subjectIds);
        }

        // المناهج للمعلم المدرسي فقط — نفس منطق التخصصات الجامعية أدناه بالضبط: أي
        // نوع آخر (جامعي/مركز تدريب) تُمسح مناهجه بدل أن تبقى عالقة فتُسرّب بفلتر
        // "تعليم مدرسي" رغم تغيّر النوع (كانت هذه ثغرة فعلية قبل تبديل النوع أصلاً —
        // المناهج كانت تُحفَظ بلا أي تحقق من النوع).
        if ($teacher->teacher_type !== 'school') {
            $teacher->curricula()->detach();
        } elseif ($curriculumIds !== null) {
            $teacher->curricula()->sync($curriculumIds);
        }

        if ($languageIds !== null) {
            $teacher->languages()->sync($languageIds);
        }

        // التخصص للمعلم الجامعي فقط — أي نوع آخر تُمسح تخصصاته بدل أن تبقى
        // عالقة فيظهر بفلتر "تعليم جامعي" بالخطأ.
        if ($teacher->teacher_type !== 'university') {
            $teacher->majors()->detach();
        } elseif ($majorIds !== null) {
            $teacher->majors()->sync($majorIds);
        }

        return $teacher->fresh(['subjects', 'curricula', 'languages', 'majors', 'user']);
    }

    public function addVideo(Teacher $teacher, array $data): TeacherVideo
    {
        if ($teacher->videos()->count() >= Teacher::MAX_VIDEOS) {
            throw ValidationException::withMessages([
                'videos' => ['لا يمكن إضافة أكثر من '.Teacher::MAX_VIDEOS.' فيديوهات — احذف فيديو قديماً أولاً.'],
            ]);
        }

        $video = $teacher->videos()->create([
            'youtube_id' => $data['youtube_id'],
            'title' => $data['title'] ?? null,
            'sort_order' => ($teacher->videos()->max('sort_order') ?? -1) + 1,
        ]);

        $this->audit('teacher.video_added', $video, [], ['youtube_id' => $video->youtube_id]);

        return $video;
    }

    public function removeVideo(TeacherVideo $video): void
    {
        $this->audit('teacher.video_removed', $video, ['youtube_id' => $video->youtube_id], []);

        $video->delete();
    }

    /** يُرفَض بعد الحد الأقصى (Teacher::MAX_FAQS) — نفس منطق addVideo() تماماً */
    public function addFaq(Teacher $teacher, array $data): TeacherFaq
    {
        if ($teacher->faqs()->count() >= Teacher::MAX_FAQS) {
            throw ValidationException::withMessages([
                'faqs' => ['لا يمكن إضافة أكثر من '.Teacher::MAX_FAQS.' أسئلة — احذف سؤالاً قديماً أولاً.'],
            ]);
        }

        $faq = $teacher->faqs()->create([
            'question' => $data['question'],
            'answer' => $data['answer'],
            'sort_order' => ($teacher->faqs()->max('sort_order') ?? -1) + 1,
        ]);

        $this->audit('teacher.faq_added', $faq, [], ['question' => $faq->question]);

        return $faq;
    }

    public function removeFaq(TeacherFaq $faq): void
    {
        $this->audit('teacher.faq_removed', $faq, ['question' => $faq->question], []);

        $faq->delete();
    }

    public function addExperience(Teacher $teacher, array $data): TeacherExperience
    {
        $kind = $data['kind'] ?? TeacherExperience::KIND_EXPERIENCE;
        $isCourse = $teacher->isTrainingCenter() || $kind === TeacherExperience::KIND_OFFERED_COURSE;

        // الحد لكل قسم على حدة (الخبرات والدورات المتاحة للمدرس الجامعي منفصلان)
        if ($teacher->experiences()->where('kind', $kind)->count() >= Teacher::MAX_EXPERIENCES) {
            throw ValidationException::withMessages([
                'experiences' => [$isCourse
                    ? 'لا يمكن إضافة أكثر من '.Teacher::MAX_EXPERIENCES.' دورات — احذف دورة قديمة أولاً.'
                    : 'لا يمكن إضافة أكثر من '.Teacher::MAX_EXPERIENCES.' خبرات — احذف خبرة قديمة أولاً.'],
            ]);
        }

        $experience = $teacher->experiences()->create([
            'kind' => $kind,
            ...$this->experienceAttributes($isCourse, $data),
            'sort_order' => ($teacher->experiences()->max('sort_order') ?? -1) + 1,
        ]);

        $this->audit('teacher.experience_added', $experience, [], ['title' => $experience->title]);

        return $experience;
    }

    public function updateExperience(TeacherExperience $experience, array $data): TeacherExperience
    {
        $before = ['title' => $experience->title];

        $experience->update($this->experienceAttributes($experience->isOfferedCourse(), $data));

        $this->audit('teacher.experience_updated', $experience, $before, ['title' => $experience->title]);

        return $experience;
    }

    /**
     * "دورة متاحة" (كل مدخلات المركز التدريبي، أو offered_course للمدرس الجامعي): اسم الدورة
     * ووصفها فقط — الجهة والموقع والفترة لا معنى لها فتُفرَّغ (حتى لا تبقى قيم قديمة عند التعديل).
     */
    private function experienceAttributes(bool $isCourse, array $data): array
    {
        return [
            'title' => $data['title'],
            'company' => $isCourse ? null : ($data['company'] ?? null),
            'period' => $isCourse ? null : $data['period'],
            'location' => $isCourse ? null : ($data['location'] ?? null),
            'description' => $data['description'] ?? null,
        ];
    }

    public function removeExperience(TeacherExperience $experience): void
    {
        $this->audit('teacher.experience_removed', $experience, ['title' => $experience->title], []);

        $experience->delete();
    }

    /**
     * "invited" مقبولة هنا أيضاً — لا فقط "active_unverified" — كي يستطيع
     * الأدمن إكمال ملف معلم مستورَد/مدعوّ لم يقبل دعوته بعد (لا كلمة مرور له
     * أصلاً، فلا طريق له لقبولها والوصول لحالة active_unverified بنفسه) وإرسال
     * طلب توثيقه نيابة عنه مباشرة؛ يقبل هو الدعوة لاحقاً بلا أي تأثير على ما
     * أنجزه الأدمن (انظر تعليق acceptInvitation() أدناه).
     */
    public function submitForVerification(Teacher $teacher): Teacher
    {
        if (! in_array($teacher->status, ['invited', 'active_unverified'], true)) {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن إرسال طلب التوثيق من هذه الحالة'],
            ]);
        }

        $missing = $this->missingForVerification($teacher);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'profile' => ['أكمل قبل الإرسال للمراجعة: '.implode('، ', $missing)],
            ]);
        }

        $teacher->update(['status' => 'pending_verification']);

        $this->audit('teacher.submitted_for_verification', $teacher);

        return $teacher;
    }

    /**
     * ما ينقص ملف المعلم قبل إرساله للمراجعة — حسب نوعه: المواد واللغات وسنوات الخبرة للجميع،
     * المؤهل العلمي لغير المركز التدريبي، المنهج والصفوف
     * للمدرسي، التخصصات للجامعي، وأيام التوفّر لمن له باقات فردية (غير المركز التدريبي)
     * لأنها شرط أي باقة فردية بعدها. نفس القائمة تعرضها صفحة إكمال الملف.
     *
     * @return list<string>
     */
    private function missingForVerification(Teacher $teacher): array
    {
        $type = $teacher->teacher_type;
        $missing = [];

        if (! $teacher->bio) {
            $missing[] = 'النبذة';
        }

        // لا مؤهل علمي للمركز التدريبي (لا يظهر له الحقل أصلاً)
        if ($type !== 'training_center' && ! $teacher->qualifications) {
            $missing[] = 'المؤهل العلمي';
        }

        if (! $teacher->experience_years) {
            $missing[] = 'سنوات الخبرة';
        }

        if (! $teacher->subjects()->exists()) {
            $missing[] = 'المواد';
        }

        if (! $teacher->languages()->exists()) {
            $missing[] = 'اللغات';
        }

        if ($type === 'school' && ! $teacher->curricula()->exists()) {
            $missing[] = 'المنهج';
        }

        if ($type === 'school' && empty($teacher->grades)) {
            $missing[] = 'الصفوف التي تدرّسها';
        }

        if ($type === 'university' && ! $teacher->majors()->exists()) {
            $missing[] = 'التخصصات';
        }

        if ($type !== 'training_center' && ! $teacher->availabilitySlots()->exists()) {
            $missing[] = 'أيام العمل';
        }

        $uploadedTypes = $teacher->verificationDocuments()->pluck('type')->unique()->all();

        if (array_diff(Teacher::REQUIRED_DOCUMENT_TYPES, $uploadedTypes) !== []) {
            $missing[] = 'الوثائق المطلوبة (إثبات الهوية، الشهادة الأكاديمية، وشهادة الخبرة)';
        }

        return $missing;
    }

    public function approve(Teacher $teacher, User $admin): Teacher
    {
        if ($teacher->status !== 'pending_verification') {
            throw ValidationException::withMessages([
                'status' => ['يمكن التوثيق فقط من حالة قيد المراجعة'],
            ]);
        }

        $this->assertRequiredDocumentsApproved($teacher);

        // نفس شروط الإرسال — لمعلم أُرسل قبل فرضها، أو فُرّغ حقل من ملفه بعد إرساله
        $missing = $this->missingForVerification($teacher);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'profile' => ['لا يمكن التوثيق قبل إكمال ملف المعلم: '.implode('، ', $missing)],
            ]);
        }

        $old = $teacher->only(['status']);

        $teacher->update([
            'status' => 'verified',
            'verified_at' => now(),
            'verified_by' => $admin->id,
            'rejection_reason' => null,
        ]);

        $teacher->loadMissing('user');
        $this->notifications->send($teacher->user, new TeacherVerificationReviewed(true), 'teacher.verified');

        $this->audit('teacher.verified', $teacher, $old, ['status' => 'verified']);

        // باقات حرة تلقائية لكل مادة (PackageService::createAutoFlexiblePackages) — فشلها
        // (إعداد نسبة خارج النطاق مثلاً) لا يُلغي التوثيق نفسه، يُسجَّل فقط
        try {
            $this->packages->createAutoFlexiblePackages($teacher->fresh(), $admin);
        } catch (\Throwable $e) {
            Log::warning('teacher.auto_flexible_packages_failed', ['teacher_id' => $teacher->id, 'error' => $e->getMessage()]);
        }

        return $teacher;
    }

    public function reject(Teacher $teacher, User $admin, string $reason): Teacher
    {
        $old = $teacher->only(['status']);

        $teacher->update([
            'status' => 'rejected',
            'rejection_reason' => $reason,
        ]);

        $teacher->loadMissing('user');
        // إجراء عقابي — يقطع وصول المعلم فوراً بدل الانتظار حتى ينتهي/يُستخدم
        // التوكن الحالي؛ عليه تسجيل الدخول من جديد ليحصل على توكن جديد.
        $teacher->user?->tokens()->delete();
        $this->notifications->send($teacher->user, new TeacherVerificationReviewed(false, $reason), 'teacher.rejected');

        $this->audit('teacher.rejected', $teacher, $old, ['status' => 'rejected'], $reason);

        return $teacher;
    }

    public function suspend(Teacher $teacher, User $admin, string $reason): Teacher
    {
        $this->assertNoLiveOrImminentSessions($teacher);

        $old = $teacher->only(['status']);

        $teacher->update(['status' => 'suspended', 'suspension_reason' => $reason]);

        // نفس منطق reject(): التعليق إجراء عقابي، يجب أن يقطع الجلسات النشطة
        // فوراً لا أن ينتظر. المعلم لا يزال يستطيع تسجيل الدخول من جديد — لكن
        // AuthService::login() يرفض الدخول طالما الحالة suspended ويعرض له
        // suspension_reason، فلا يحصل على توكن جديد إلا بعد إعادة التفعيل.
        $teacher->loadMissing('user');
        $teacher->user?->tokens()->delete();

        $this->audit('teacher.suspended', $teacher, $old, ['status' => 'suspended'], $reason);

        return $teacher;
    }

    /**
     * التعليق إجراء يقطع وصول المعلم فوراً — تطبيقه على معلم له جلسة جارية الآن
     * أو جلسة وشيكة (خلال ٢٤ ساعة) يترك طلابها بلا معلم في اللحظة الأخيرة دون
     * بديل. يُمنع التعليق حتى تنتهي تلك الجلسات (بطبيعتها أو بإلغائها/إعادة
     * جدولتها). الجلسات الأبعد لا تمنع — للأدمن وقت للترتيب قبلها.
     *
     * نافذة ٢٤ ساعة متدحرجة لا "نهاية اليوم" التقويمية: scheduled_at مخزّنة UTC
     * و app.timezone=UTC، فـ "اليوم" يختلف حسب منطقة المعلم/الطالب — النافذة
     * المتدحرجة تتفادى غموض حدّ منتصف الليل وتغطّي "جلسات اليوم" في كل المناطق.
     * "قائمة" = حالة scheduled/active (نفس تعريف ScheduleConflictService).
     */
    private function assertNoLiveOrImminentSessions(Teacher $teacher): void
    {
        $blocking = ClassSession::query()
            ->where('teacher_id', $teacher->id)
            ->whereIn('status', ['scheduled', 'active'])
            ->where('scheduled_at', '<=', now()->addDay())
            ->get(['id', 'scheduled_at', 'duration_min'])
            ->first(fn (ClassSession $session) => $session->scheduled_at
                ->copy()
                ->addMinutes($session->duration_min)
                ->isAfter(now()));

        if ($blocking) {
            throw ValidationException::withMessages([
                'session' => ['لا يمكن تعليق الحساب لوجود جلسات نشطة أو جلسات ستبدأ خلال ٢٤ ساعة — يجب انتظار انتهائها أو إلغاؤها أولاً.'],
            ]);
        }
    }

    /**
     * التعليق يُطبَّق فقط على معلم موثَّق مسبقاً (status='verified' حصراً) —
     * فإعادة التفعيل تعيده لتلك الحالة تحديداً، لا عبر approve() التي تشترط
     * status='pending_verification' (خطأ سابق: الفرونت إند كان يستدعي approve()
     * كإجراء "إعادة تفعيل" فيُرفض دائماً لمعلم suspended فعلياً).
     */
    public function reactivate(Teacher $teacher, User $admin): Teacher
    {
        if ($teacher->status !== 'suspended') {
            throw ValidationException::withMessages([
                'status' => ['يمكن إعادة التفعيل فقط لحساب موقوف'],
            ]);
        }

        $this->assertRequiredDocumentsApproved($teacher);

        $old = $teacher->only(['status']);

        $teacher->update(['status' => 'verified', 'suspension_reason' => null]);

        $this->audit('teacher.reactivated', $teacher, $old, ['status' => 'verified']);

        return $teacher;
    }

    /**
     * حذف حقيقي (لا تعليق ولا soft delete) — يُسمح به فقط لمعلم status='rejected'
     * تحديداً (RULE، قرار عمل): لم يُوثَّق قط فلا يملك حجوزات/جلسات/مدفوعات/
     * تقييمات حقيقية أصلاً (تلك تتطلب معلماً موثَّقاً ابتداءً)، فحذفه نهائياً
     * آمن. قيود restrictOnDelete على bookings/payments/courses تبقى شبكة أمان
     * أخيرة لو حدث ذلك رغم كل شيء (حالة شاذة غير متوقعة).
     * teachers.user_id → users.id بقيد cascadeOnDelete، فحذف المستخدم وحده
     * يكفي لحذف صف المعلم وكل ما يتفرّع منه (وثائق التوثيق، الشارات، الباقات،
     * جداول subjects/curricula/languages المحورية) تلقائياً على مستوى القاعدة.
     */
    public function deleteTeacher(Teacher $teacher, User $admin): void
    {
        if ($teacher->status !== 'rejected') {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن حذف المعلم إلا إذا كانت حالته "مرفوض"'],
            ]);
        }

        $teacher->loadMissing('user', 'verificationDocuments');
        $user = $teacher->user;
        $filePaths = $teacher->verificationDocuments->pluck('s3_path')->all();
        $oldValues = $teacher->only(['status', 'teacher_type']);

        try {
            DB::transaction(function () use ($user) {
                $user?->tokens()->delete();
                $user?->forceDelete();
            });
        } catch (QueryException $e) {
            throw ValidationException::withMessages([
                'status' => ['لا يمكن حذف هذا المعلم لوجود بيانات مرتبطة به (حجوزات أو مدفوعات سابقة).'],
            ]);
        }

        // بعد النجاح فقط — لا يصح تسجيل حذف لم يحدث فعلاً لو فشلت المعاملة أعلاه
        $this->audit('teacher.deleted', $teacher, $oldValues, [], null, $admin->id);

        foreach ($filePaths as $path) {
            Storage::disk(VerificationDocument::DISK)->delete($path);
        }
    }

    /**
     * لا يُعتمَد المعلم (توثيقاً أولياً أو إعادة تفعيل بعد تعليق) قبل أن تكون
     * كل الوثائق الثبوتية المطلوبة (REQUIRED_DOCUMENT_TYPES) مُعتمَدة فعلياً —
     * لا يكفي مجرد رفعها. لكل نوع، آخر وثيقة رُفعت منه فقط هي المعتمَدة (قد
     * يرفع المعلم أكثر من مرة لنفس النوع بعد رفض سابق)، لا أي وثيقة تاريخية.
     */
    private function assertRequiredDocumentsApproved(Teacher $teacher): void
    {
        $latestPerType = $teacher->verificationDocuments()
            ->whereIn('type', Teacher::REQUIRED_DOCUMENT_TYPES)
            ->latest('id')
            ->get()
            ->unique('type');

        $approvedTypes = $latestPerType->where('status', 'approved')->pluck('type')->all();
        $missingApproval = array_diff(Teacher::REQUIRED_DOCUMENT_TYPES, $approvedTypes);

        if (! empty($missingApproval)) {
            throw ValidationException::withMessages([
                'documents' => ['لا يمكن اعتماد المعلم قبل الموافقة على جميع الوثائق الثبوتية المطلوبة.'],
            ]);
        }
    }

    /**
     * إحصائيات لوحة المعلم/المركز. rating_avg/reviews_count أعمدة محدَّثة تلقائياً
     * (راجع ReviewObserver) — لا تُعاد حسابتهما هنا. teaching_hours وtotal_students
     * محسوبان مباشرة إذ لا عمود مُخزَّن يعكسهما بدقة.
     */
    public function getStats(Teacher $teacher): array
    {
        $completedSessions = ClassSession::where('teacher_id', $teacher->id)
            ->where('status', 'completed');
        $teachingMinutes = (clone $completedSessions)->sum('duration_min');
        $completedSessionsCount = $completedSessions->count();

        $studentIds = Booking::where('teacher_id', $teacher->id)->whereNotNull('student_id')->pluck('student_id')
            ->merge(Enrollment::where('teacher_id', $teacher->id)->whereNotNull('student_id')->pluck('student_id'))
            ->unique();

        return [
            'rating_avg' => (float) $teacher->rating_avg,
            'reviews_count' => $teacher->reviews_count,
            'teaching_hours' => round($teachingMinutes / 60, 1),
            'completed_sessions' => $completedSessionsCount,
            'total_students' => $studentIds->count(),
            // نسبة الرضا المعروضة في ترويسة الملف العام: نسبة إتمام الحصص إن
            // توفّرت، وإلا فمشتقّة من متوسط التقييم (تقييم/5). null إن لا هذا ولا ذاك.
            'satisfaction_rate' => match (true) {
                (float) $teacher->completion_rate > 0 => (int) round((float) $teacher->completion_rate),
                (float) $teacher->rating_avg > 0 => (int) round(((float) $teacher->rating_avg / 5) * 100),
                default => null,
            },
        ];
    }

    public function updateFaq(TeacherFaq $faq, array $data): TeacherFaq
    {
        $old = ['question' => $faq->question, 'answer' => $faq->answer];

        $faq->update([
            'question' => $data['question'],
            'answer' => $data['answer'],
        ]);

        $this->audit('teacher.faq_updated', $faq, $old, ['question' => $faq->question, 'answer' => $faq->answer]);

        return $faq;
    }
}
