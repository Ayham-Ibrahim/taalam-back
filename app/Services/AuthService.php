<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\LegalPage;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Support\PhoneNormalizer;
use App\Traits\LogsAuditEvents;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthService
{
    use LogsAuditEvents;

    public function __construct(private readonly SiblingAccountService $siblings) {}

    /**
     * timezone (إن أُرسلت) = منطقة متصفح الطالب الفعلية وقت إنشاء الحساب —
     * تُلتقَط مرة واحدة هنا فقط، لا تُعاد مزامنتها تلقائياً بعد ذلك في أي جلسة
     * لاحقة (لا مسار آخر يكتب فوق users.timezone تلقائياً — فقط هذا الالتقاط
     * الأولي أو تعديل الطالب اليدوي من الإعدادات لاحقاً).
     */
    public function registerStudent(array $data): array
    {
        $data = $this->verifyPhoneRegistration($data);

        return DB::transaction(function () use ($data) {
            [$user, $student] = $this->createOrUpgradeGuestStudent([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'whatsapp' => $data['whatsapp'] ?? null,
                'gender' => $data['gender'] ?? null,
                'role' => 'student',
                'account_type' => User::ACCOUNT_REGULAR,
                'password' => $data['password'] ?? null,
                'timezone' => $data['timezone'] ?? 'Asia/Riyadh',
                ...LegalPage::acceptanceFor(LegalPage::STUDENT_POLICY),
            ], [
                'education_type' => $data['education_type'] ?? null,
                'curriculum_id' => $data['curriculum_id'] ?? null,
                'stage_id' => $data['stage_id'] ?? null,
                'grade' => $data['grade'] ?? null,
                'university_id' => $data['university_id'] ?? null,
                'major_id' => $data['major_id'] ?? null,
                'academic_level' => $data['academic_level'] ?? null,
                'course_field_id' => $data['course_field_id'] ?? null,
                'level' => $data['level'] ?? null,
                'birth_date' => $data['birth_date'] ?? null,
                'guardian_name' => $data['guardian_name'] ?? null,
                'guardian_phone' => $data['guardian_phone'] ?? null,
                'country_id' => $data['country_id'] ?? null,
                'region_id' => $data['region_id'] ?? null,
            ]);

            $user->setRelation('student', $student);

            return [
                'user' => $user,
                'token' => $user->createToken('api')->plainTextToken,
            ];
        });
    }

    /**
     * تسجيل من رابط حملة: الاسم والبريد والهاتف وكلمة المرور فقط — حساب campaign مرتبط
     * بالحملة دائماً (campaign_id)، يرى الباقات العادية ولا يحجزها حتى يحوّل حسابه.
     * بيانات التعليم (education_type...) تبقى فارغة ويكملها من ملفه لاحقاً.
     */
    public function registerCampaignStudent(Campaign $campaign, array $data): array
    {
        if (! $campaign->isOpen()) {
            throw ValidationException::withMessages([
                'campaign' => ['هذه الحملة غير متاحة للتسجيل حالياً'],
            ]);
        }

        $data = $this->verifyPhoneRegistration($data);

        return DB::transaction(function () use ($campaign, $data) {
            [$user, $student] = $this->createOrUpgradeGuestStudent([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'],
                'role' => 'student',
                'account_type' => User::ACCOUNT_CAMPAIGN,
                'campaign_id' => $campaign->id,
                'password' => $data['password'] ?? null,
                'timezone' => $data['timezone'] ?? 'Asia/Riyadh',
                ...LegalPage::acceptanceFor(LegalPage::STUDENT_POLICY),
            ], ['country_id' => $data['country_id'] ?? null, 'region_id' => $data['region_id'] ?? null]);

            $user->setRelation('student', $student);

            return [
                'user' => $user,
                'token' => $user->createToken('api')->plainTextToken,
            ];
        });
    }

    /**
     * التسجيل بالهاتف (RegistersStudentByPhone، وRegisterTeacherRequest): الطلب يحمل code بدل كلمة المرور — يُستهلك
     * الرمز هنا خارج معاملة الإنشاء، ويُخزَّن الرقم بصيغته الدولية الموحّدة. app() لا حقن: PhoneOtpService
     * نفسها تعتمد على AuthService.
     */
    private function verifyPhoneRegistration(array $data): array
    {
        if (! isset($data['code'])) {
            return $data;
        }

        $data['phone'] = app(PhoneOtpService::class)->verifyRegisterCode($data['phone'], $data['code']);

        return $data;
    }

    /** حساب الحملة يتحول لحساب طبيعي: يحجز كل الباقات، ويبقى حقه في باقة الحملة (campaign_id دائم) */
    public function convertCampaignAccount(User $user): User
    {
        if (! $user->isUnconvertedCampaignAccount()) {
            throw ValidationException::withMessages([
                'account' => ['هذا الحساب ليس حساب حملة بانتظار التحويل'],
            ]);
        }

        $user->update([
            'account_type' => User::ACCOUNT_REGULAR,
            'converted_at' => now(),
        ]);

        $this->audit('user.campaign_account_converted', $user);

        return $user;
    }

    /**
     * زائر حجز الباقة المجانية ببريده فقط، أو زائر اشترى باقة دعم برقم هاتفه فقط
     * (GuestSupportPackagePurchaseService)، له حساب ظل (guest) بنفس البريد أو الرقم —
     * تسجيله لاحقاً يحوّل ذلك الحساب نفسه (ومعه حجوزاته ومشترياته) بدل رفض البريد/الرقم
     * كمستخدم، أو ترك حساب الظل يتيماً بلا طريقة دخول (حسابات الظل ممنوعة من الدخول
     * المباشر عمداً، راجع PhoneOtpService::loginCandidates). غير ذلك حساب جديد.
     *
     * @return array{0: User, 1: Student}
     */
    public function createOrUpgradeGuestStudent(array $userAttributes, array $studentAttributes): array
    {
        $normalizedPhone = isset($userAttributes['phone']) ? PhoneNormalizer::toInternational($userAttributes['phone']) : null;

        // لا بريد صالح ولا رقم صالح للمطابقة — لا حساب ظل يُطابَق (where('email', null) كانت ستصير whereNull)
        $guest = ($userAttributes['email'] === null && $normalizedPhone === null) ? null : User::where('account_type', User::ACCOUNT_GUEST)
            ->where(function ($q) use ($userAttributes, $normalizedPhone) {
                $q->when($userAttributes['email'] !== null, fn ($q2) => $q2->orWhere('email', $userAttributes['email']))
                    ->when($normalizedPhone !== null, fn ($q2) => $q2->orWhere('normalized_phone', $normalizedPhone));
            })
            ->lockForUpdate()
            ->first();

        if (! $guest) {
            $user = User::create($userAttributes);
            $student = Student::create(['user_id' => $user->id, ...$studentAttributes]);

            return [$user, $student];
        }

        $guest->update($userAttributes);

        $student = $guest->student()->first();

        if ($student) {
            $student->update($studentAttributes);
        } else {
            $student = Student::create(['user_id' => $guest->id, ...$studentAttributes]);
        }

        $this->audit('user.guest_account_upgraded', $guest, [], ['account_type' => $guest->account_type]);

        return [$guest, $student];
    }

    /**
     * تسجيل ذاتي للمعلم (يشمل مراكز التدريب كنوع ثالث — ليست كياناً منفصلاً،
     * راجع تعليق هجرة جدول teachers). نفس نقطة النهاية التي ينتجها
     * TeacherService::createByAdmin() (status='active_unverified'، دخول فوري)
     * لكن بلا تدخل أدمن — لا يستبدل invite()/createByAdmin() بل يضيف باباً
     * ثانياً. ProtectedRoute على الفرونت إند يحوّل أي معلم بهذه الحالة تلقائياً
     * لشاشة إكمال الملف، بصرف النظر عن طريقة إنشاء حسابه.
     */
    public function registerTeacher(array $data): array
    {
        $data = $this->verifyPhoneRegistration($data);

        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'role' => 'teacher',
                'password' => $data['password'] ?? null,
                'is_active' => true,
                'timezone' => $data['timezone'] ?? 'Asia/Riyadh',
                ...LegalPage::acceptanceFor(LegalPage::TEACHER_POLICY),
            ]);

            $teacher = Teacher::create([
                'user_id' => $user->id,
                'teacher_type' => $data['teacher_type'],
                'status' => 'active_unverified',
            ]);

            $user->setRelation('teacher', $teacher);

            return [
                'user' => $user,
                'token' => $user->createToken('api')->plainTextToken,
            ];
        });
    }

    public function login(string $email, string $password): array
    {
        [$user, $account] = $this->verifyCredentials($email, $password);

        // بعد التحقق من كلمة المرور لا قبله — كي لا تكشف الرسالة أن البريد لطالب أو معلم.
        // app() لا حقن: PhoneOtpService نفسها تعتمد على AuthService
        if (app(PhoneOtpService::class)->requiresPhoneLogin($user)) {
            throw ValidationException::withMessages([
                'email' => ['سجّل الدخول برقم هاتفك من صفحة تسجيل الدخول وأدخل الرمز الذي يصلك على واتساب'],
            ]);
        }

        return $this->issueLogin($user, $account);
    }

    /**
     * البريد وكلمة المرور فقط، بلا فحص حالة الحساب — مشتركة بين login وربط رقم بحساب قديم
     * (PhoneOtpService::linkPhone).
     *
     * @return array{0: User, 1: User} [الحساب الذي يُدخَل إليه، الحساب صاحب البريد]
     */
    public function verifyCredentials(string $email, string $password): array
    {
        $account = User::where('email', $email)->first();
        $user = $account ? $this->matchFamilyAccount($account, $password) : null;

        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['بيانات الدخول غير صحيحة'],
            ]);
        }

        return [$user, $account];
    }

    /**
     * ما بعد إثبات الهوية — مشترك بين الدخول بالبريد وكلمة المرور والدخول بالهاتف ورمز واتساب
     * (PhoneOtpService): فحوص الحساب المعطّل والمعلم المعلَّق ثم إصدار التوكن.
     *
     * @param  User  $account  الحساب الذي ثبتت به الهوية: الحساب الأساسي لأخ دخل ببريده
     * @param  string  $field  الحقل الذي تُنسب له رسائل الرفض في الاستجابة
     */
    public function issueLogin(User $user, User $account, string $field = 'email'): array
    {
        // حساب أخ يُمنع إن عُطّل هو أو الحساب الأساسي (كـ SiblingAccountService::switchTo)
        if (! $user->is_active || ($user->isSiblingAccount() && ! $account->is_active)) {
            throw ValidationException::withMessages([
                $field => ['هذا الحساب معطّل، يرجى التواصل مع الإدارة'],
            ]);
        }

        // حساب المعلم المعلَّق يُمنع من الدخول صراحةً ويُعرَض له سبب التعليق —
        // بعكس reject() حيث يبقى المعلم قادراً على الدخول ليرى سبب الرفض ويعيد التقديم
        if ($user->isTeacher()) {
            $teacher = $user->teacher()->first(['status', 'suspension_reason']);
            if ($teacher?->status === 'suspended') {
                $reason = $teacher->suspension_reason;
                throw ValidationException::withMessages([
                    $field => [$reason ? "تم تعليق حسابك. السبب: {$reason}" : 'تم تعليق حسابك، يرجى التواصل مع الإدارة'],
                ]);
            }
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $this->loadRoleRelation($user);

        return [
            'user' => $user,
            'token' => $user->createToken('api')->plainTextToken,
        ];
    }

    /**
     * صاحب البريد أولاً، ثم (لطالب أساسي) إخوته بلا إيميل — كل أخ يدخل ببريد
     * الأساسي وكلمة مروره الخاصة، وتفرّد كلمات مرور العائلة يضمن تطابقاً واحداً
     * (SiblingAccountService::ensurePasswordFreeInFamily).
     */
    private function matchFamilyAccount(User $account, string $password): ?User
    {
        $candidates = collect([$account]);

        if ($account->isStudent() && ! $account->isSiblingAccount()) {
            $candidates = $candidates->merge($account->siblingAccounts()->where('role', 'student')->orderBy('id')->get());
        }

        return $candidates->first(fn (User $user) => $user->password && Hash::check($password, $user->password));
    }

    /** يحمّل علاقة teacher أو student أو academicSupporter فقط حسب دور المستخدم — لا داعي لتحميل الكل */
    public function loadRoleRelation(User $user): User
    {
        if ($user->isTeacher()) {
            $user->load(['teacher:id,user_id,teacher_type,status']);
        } elseif ($user->isStudent()) {
            $user->load(['student:id,user_id,education_type,stage_id,university_id,country_id,region_id']);
        } elseif ($user->isAcademicSupport()) {
            $user->load(['academicSupporter:id,user_id,status']);
        }

        return $user;
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /**
     * يستبدل الصورة السابقة (إن وُجدت) بدل تركها يتيمة على القرص العام —
     * ينشئ نسخة مصغَّرة (160px) إضافة للكاملة (640px)، فأي كارد صغير (نتائج
     * بحث، معلمون مميزون...) يحمّل النسخة الصغيرة فقط بدل الكاملة.
     */
    public function updateAvatar(User $user, UploadedFile $file): User
    {
        $oldPath = $user->avatar_path ? Str::after($user->avatar_path, '/storage/') : null;
        $oldThumbPath = $user->avatar_thumb_path ? Str::after($user->avatar_thumb_path, '/storage/') : null;

        $url = FileStorage::storeFile($file, 'avatars', 'img');
        $thumbUrl = FileStorage::storeFile($file, 'avatars', 'img', 'public', 160);

        if ($oldPath) {
            Storage::disk('public')->delete($oldPath);
        }
        if ($oldThumbPath) {
            Storage::disk('public')->delete($oldThumbPath);
        }

        $user->update(['avatar_path' => $url, 'avatar_thumb_path' => $thumbUrl]);

        return $user;
    }

    /**
     * يحذف الصورة الحالية فقط (إن وُجدت) ويعيد المستخدم للصورة الافتراضية —
     * الأحرف الأولى من الاسم في الواجهة (نفس مبدأ فيسبوك)، لا حاجة لتخزين أي
     * "صورة افتراضية" فعلية هنا. عملية آمنة التكرار: بلا أي أثر إن لم تكن هناك
     * صورة أصلاً.
     */
    public function deleteAvatar(User $user): User
    {
        if ($user->avatar_path) {
            Storage::disk('public')->delete(Str::after($user->avatar_path, '/storage/'));
        }
        if ($user->avatar_thumb_path) {
            Storage::disk('public')->delete(Str::after($user->avatar_thumb_path, '/storage/'));
        }
        if ($user->avatar_path || $user->avatar_thumb_path) {
            $user->update(['avatar_path' => null, 'avatar_thumb_path' => null]);
        }

        return $user;
    }

    /** بيانات الحساب الأساسية فقط (اسم/هاتف/واتساب/جنس) — بصرف النظر عن الدور */
    public function updateProfile(User $user, array $data): User
    {
        $updates = [
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'whatsapp' => $data['whatsapp'] ?? null,
            'gender' => $data['gender'] ?? null,
        ];

        // رقم الطالب المقفل (الدخول بالهاتف) يتغير فقط عبر PhoneOtpService — راجع ProfileController
        if (! array_key_exists('phone', $data)) {
            unset($updates['phone']);
        }

        // إعدادات الطالب لم تعد تُرسل واتساب — غيابه لا يمسح القيمة المحفوظة
        if (! array_key_exists('whatsapp', $data)) {
            unset($updates['whatsapp']);
        }

        // يصل فقط لمن يدخل برقمه (UpdateMyProfileRequest) — فراغه لا يمسح البريد القائم
        if (filled($data['email'] ?? null)) {
            $updates['email'] = $data['email'];
        }

        // اختيار يدوي صريح لتفعيل/تعطيل الاكتشاف التلقائي من الإعدادات
        if (array_key_exists('timezone_auto', $data) && $data['timezone_auto'] !== null) {
            $updates['timezone_auto'] = (bool) $data['timezone_auto'];
            if (! $data['timezone_auto'] && ! empty($data['timezone'])) {
                $updates['timezone'] = $data['timezone'];
            }
        } elseif (! empty($data['timezone'])) {
            // قيمة منطقة زمنية بلا توضيح صريح لـ timezone_auto — يُفترض هذا اختياراً يدوياً من المستخدم
            $updates['timezone'] = $data['timezone'];
            $updates['timezone_auto'] = false;
        }

        $user->update($updates);

        return $user;
    }

    public function updatePassword(User $user, string $currentPassword, string $newPassword): void
    {
        if (! $user->password || ! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['كلمة المرور الحالية غير صحيحة'],
            ]);
        }

        if (Hash::check($newPassword, $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['كلمة المرور الجديدة يجب أن تكون مختلفة عن الحالية'],
            ]);
        }

        if ($user->isStudent()) {
            $this->siblings->ensurePasswordFreeInFamily($user, $newPassword);
        }

        $user->update(['password' => $newPassword]);

        // إبطال كل الجلسات الأخرى دفاعاً في العمق — الجلسة الحالية فقط تبقى صالحة
        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();
    }

    /**
     * لا نتحقق من وجود الحساب هنا ولا نُبلِّغ عن نتيجة الإرسال للمتحكم —
     * الكونترولر يُرجع دوماً رسالة عامة واحدة بصرف النظر عن الحالة الفعلية،
     * وإلا يصبح هذا المسار وسيلة لاكتشاف أي بريد إلكتروني مسجَّل لدينا فعلاً
     * (user enumeration) لمجرد تجربته ومراقبة اختلاف الرسالة.
     */
    public function sendPasswordResetLink(string $email): void
    {
        Password::sendResetLink(['email' => $email]);
    }

    public function resetPassword(string $email, string $token, string $newPassword): void
    {
        $status = Password::reset(
            ['email' => $email, 'password' => $newPassword, 'token' => $token],
            function (User $user, string $password) {
                if ($user->isStudent()) {
                    $this->siblings->ensurePasswordFreeInFamily($user, $password);
                }

                // حساب ظل لزائر أثبت ملكية بريده بهذا الرابط — يصبح حساباً طبيعياً يدخل به
                $user->update([
                    'password' => $password,
                    'account_type' => $user->isGuestAccount() ? User::ACCOUNT_REGULAR : $user->account_type,
                ]);

                // إبطال كل الجلسات القائمة — طلب إعادة تعيين كلمة المرور يعني
                // غالباً أن الجلسات الحالية (إن وُجدت) لم تعد تُمثِّل صاحب الحساب بالضرورة.
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [$this->passwordResetStatusMessage($status)],
            ]);
        }
    }

    /** لا نظام ترجمة (lang/) في هذا المشروع — كل رسالة عربية مباشرة كبقية الخدمات، لا __() */
    private function passwordResetStatusMessage(string $status): string
    {
        return match ($status) {
            Password::INVALID_USER => 'لا يوجد حساب مرتبط بهذا البريد الإلكتروني',
            Password::RESET_THROTTLED => 'يرجى الانتظار قليلاً قبل إعادة المحاولة',
            default => 'رابط إعادة تعيين كلمة المرور غير صالح أو منتهي الصلاحية',
        };
    }
}
