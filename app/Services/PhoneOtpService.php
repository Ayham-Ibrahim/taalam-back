<?php

namespace App\Services;

use App\Exceptions\ReasonedValidationException;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Notifications\Messages\WhatsAppMessage;
use App\Rules\UniquePhone;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * رموز التحقق (OTP) على رقم الهاتف عبر واتساب — دخول الطالب والمعلم برقمه، وتغيير رقمه من ملفه.
 * الأدمن وبقية الموظفين يدخلون بالبريد وكلمة المرور من صفحة دخول الإدارة.
 *
 * الرمز لا يُرسل إلا لرقم طالب أو معلم مسجَّل يمكنه الدخول (أو، للتسجيل وتغيير الرقم وربطه، لرقم
 * غير مأخوذ)، فلا يمكن استنزاف رصيد واتساب بأرقام عشوائية. الرد يقول صراحةً إن كان الرقم غير مسجل
 * (للدخول) أو مسجلاً (للتسجيل) مع سبب ثابت (ReasonedValidationException) يوجّه به الفرونت المستخدم —
 * إخفاء ذلك لا يحمي شيئاً، فالتسجيل نفسه لا بد أن يرفض رقماً مأخوذاً، وكان يترك من أخطأ رقمه ينتظر
 * رمزاً لن يصل. حدود الإرسال هنا في قاعدة البيانات لا في RateLimiter وحده، لأن الأخير قد يُعطَّل
 * بالكامل عبر إعداد api_rate_limiting.
 */
class PhoneOtpService
{
    private const CODE_VALID_MINUTES = 10;

    private const RESEND_COOLDOWN_SECONDS = 60;

    private const MAX_CODES_PER_PHONE_PER_HOUR = 5;

    private const MAX_CODES_PER_IP_PER_HOUR = 20;

    /** مهلة اختيار الحساب بعد الرمز حين يكون الرقم مكرراً بين حسابات مستقلة — راجع login */
    private const CHOICE_VALID_MINUTES = 5;

    private const CHOICE_CACHE_PREFIX = 'phone-login-choice:';

    /** الأدوار التي تدخل برقم الهاتف متى فُعّل — راجع logsInByPhone */
    public const PHONE_LOGIN_ROLES = ['student', 'teacher', 'academic_support'];

    /** أسباب ثابتة يبني عليها الفرونت تصرفاً (رابط تسجيل / دخول / ربط) — راجع ReasonedValidationException */
    public const REASON_NOT_REGISTERED = 'phone_not_registered';

    public const REASON_REGISTERED = 'phone_registered';

    public const REASON_USES_PHONE_LOGIN = 'uses_phone_login';

    public function __construct(
        private readonly WhatsAppClient $whatsapp,
        private readonly AuthService $auth,
    ) {}

    /**
     * مفعّل دائماً متى جهزت وسيلة الإرسال: قالب واتساب معتمد، أو driver=log محلياً فقط —
     * بدونها لا يمكن إرسال رمز فيبقى الدخول بالبريد وكلمة المرور.
     */
    public function enabled(): bool
    {
        return match (config('auth.phone_login.driver')) {
            'whatsapp' => $this->whatsapp->enabled() && filled(config('services.whatsapp.otp_template')),
            // بيئة التطوير صراحةً لا "كل ما ليس production" — سيرفر staging يخدم مستخدمين حقيقيين
            'log' => app()->environment(['local', 'testing']),
            default => false,
        };
    }

    /**
     * هل يدخل هذا الطالب أو المعلم برقمه فعلاً — حينها الدخول بالبريد وكلمة المرور ممنوع عليه (AuthService::login).
     * من لا رقم صالحاً له، أو رقمه مكرر قديماً مع حساب آخر، يبقى على البريد كي لا يُقفل حسابه.
     */
    public function requiresPhoneLogin(User $user): bool
    {
        if (! $this->logsInByPhone($user) || $user->account_type === User::ACCOUNT_GUEST || $user->normalized_phone === null || ! $this->enabled()) {
            return false;
        }

        $resolved = $this->resolveAmong($this->loginCandidates($user->normalized_phone));
        $family = fn (User $u) => $u->primary_user_id ?? $u->id;

        return $resolved !== null && $family($resolved) === $family($user);
    }

    /** دور يدخل برقمه (طالب أو معلم أو داعم أكاديمي) — رقمه وسيلة دخوله، فلا يتغير إلا برمز (UpdateMyProfileRequest) */
    public function logsInByPhone(User $user): bool
    {
        return in_array($user->role, self::PHONE_LOGIN_ROLES, true);
    }

    /**
     * حساب ينشئه الأدمن (يدوياً أو استيراداً): متى فُعّل الدخول بالهاتف وكان الرقم صالحاً يدخل صاحبه به —
     * يُعاد الرقم بالصيغة المخزّنة (+971…) لتُرسل له رسالة "ادخل برقمك" لا بيانات بريد وكلمة مرور
     * يرفضها AuthService::login. null = يدخل بالبريد وكلمة المرور كما كان.
     */
    public function adminCreatedLoginPhone(?string $phone): ?string
    {
        $normalized = PhoneNormalizer::toInternational($phone);

        return $normalized !== null && $this->enabled() ? '+'.$normalized : null;
    }

    public function sendLoginCode(string $phone, ?string $ip): void
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        // قبل إصدار أي رمز — رقم بلا حساب لا يُرسل له شيء
        $this->loginChoices($normalized);

        $this->assertCanSend($normalized, PhoneVerification::PURPOSE_LOGIN, $ip);

        $code = $this->issueCode($normalized, PhoneVerification::PURPOSE_LOGIN, null, $ip);

        $this->deliverOrFail($normalized, $code);
    }

    /**
     * رقم بحساب واحد (أو عائلة واحدة) يدخل مباشرة. رقم مكرر بين حسابات مستقلة (من قبل توحيد الأرقام):
     * الرمز أثبت ملكية الرقم، فتُعاد الحسابات مع تذكرة يختار بها الداخل حسابه (chooseLoginAccount)
     * بدل رمز جديد.
     *
     * @return array{user: User, token: string}|array{choices: Collection<int, User>, ticket: string}
     */
    public function login(string $phone, string $code): array
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        $this->consumeCode($normalized, PhoneVerification::PURPOSE_LOGIN, $code, null);

        $choices = $this->loginChoices($normalized);

        if ($choices->count() > 1) {
            $ticket = Str::random(64);
            Cache::put(self::CHOICE_CACHE_PREFIX.$ticket, ['phone' => $normalized, 'ids' => $choices->pluck('id')->all()], now()->addMinutes(self::CHOICE_VALID_MINUTES));

            return ['choices' => $choices, 'ticket' => $ticket];
        }

        return $this->issuePhoneLogin($choices->first());
    }

    /**
     * الحساب المختار بتذكرة login — التذكرة لمرة واحدة وتُستهلك قبل أي تحقق، والحساب يُعاد التحقق
     * من أنه ما زال يحمل الرقم (قد يتغير رقمه أو يُعطَّل بين الخطوتين).
     *
     * @return array{user: User, token: string}
     */
    public function chooseLoginAccount(string $ticket, int $userId): array
    {
        $this->assertEnabled();

        $choice = Cache::pull(self::CHOICE_CACHE_PREFIX.$ticket);

        $user = $choice && in_array($userId, $choice['ids'], true)
            ? $this->loginChoices($choice['phone'], false)->firstWhere('id', $userId)
            : null;

        if (! $user) {
            throw ValidationException::withMessages([
                'ticket' => ['انتهت صلاحية الاختيار — أعد طلب رمز الدخول'],
            ]);
        }

        return $this->issuePhoneLogin($user);
    }

    /** @return array{user: User, token: string} */
    private function issuePhoneLogin(User $user): array
    {
        $account = $user->isSiblingAccount() ? $user->primaryAccount : $user;

        if (! $account) {
            throw ValidationException::withMessages([
                'phone' => ['هذا الحساب معطّل، يرجى التواصل مع الإدارة'],
            ]);
        }

        return $this->auth->issueLogin($user, $account, 'phone');
    }

    /**
     * رمز تسجيل طالب جديد — متى فُعّل الدخول بالهاتف يسجّل الطالب برقمه بلا بريد ولا كلمة مرور،
     * والرقم يُثبَت قبل إنشاء الحساب (verifyRegisterCode). رقم مسجل مسبقاً يُرفض هنا صراحةً كما
     * يرفضه unique في نموذج التسجيل أصلاً — الإرسال فقط لرقم يمكن التسجيل به.
     */
    public function sendRegisterCode(string $phone, ?string $ip): void
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        // صاحب الرقم غالباً نسي أن له حساباً — يُوجَّه للدخول به بدل رسالة "مستخدم" مبهمة. حساب
        // ظل (guest) بنفس الرقم (مثلاً زائر اشترى باقة دعم) لا يُحتسَب هنا مسجَّلاً — التسجيل
        // الحقيقي اللاحق يتحول هو نفسه (AuthService::createOrUpgradeGuestStudent)
        if (! $this->phoneAvailable($normalized, null, excludeGuestAccounts: true)) {
            throw ReasonedValidationException::because(self::REASON_REGISTERED, [
                'phone' => ['هذا الرقم مسجّل لحساب قائم — سجّل الدخول به بدل إنشاء حساب جديد'],
            ]);
        }

        $this->assertCanSend($normalized, PhoneVerification::PURPOSE_REGISTER, $ip);

        $code = $this->issueCode($normalized, PhoneVerification::PURPOSE_REGISTER, null, $ip);

        $this->deliverOrFail($normalized, $code);
    }

    /**
     * يستهلك رمز التسجيل ويعيد الرقم بالصيغة المخزّنة (+971…). يُستدعى قبل معاملة إنشاء الحساب
     * لا داخلها — المحاولة الخاطئة تُحسب ولا تُلغى بإلغاء معاملة.
     */
    public function verifyRegisterCode(string $phone, string $code): string
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        $this->consumeCode($normalized, PhoneVerification::PURPOSE_REGISTER, $code, null);

        return '+'.$normalized;
    }

    /**
     * رمز شراء باقة دعم بلا حساب (رابط مشاركة) — بخلاف sendRegisterCode، الرقم هنا قد يخص
     * حساباً مسجَّلاً أصلاً (نعيد استخدام حسابه بدل رفضه، راجع GuestSupportPackagePurchaseService)
     * أو يكون رقماً جديداً كلياً — في الحالتين الرمز يُرسل بلا قيد "يجب أن يكون متاحاً".
     */
    public function sendGuestPurchaseCode(string $phone, ?string $ip): void
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        $this->assertCanSend($normalized, PhoneVerification::PURPOSE_GUEST_PURCHASE, $ip);

        $code = $this->issueCode($normalized, PhoneVerification::PURPOSE_GUEST_PURCHASE, null, $ip);

        $this->deliverOrFail($normalized, $code);
    }

    /** يستهلك رمز شراء الضيف ويعيد الرقم بالصيغة المخزّنة (+971…) */
    public function verifyGuestPurchaseCode(string $phone, string $code): string
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        $this->consumeCode($normalized, PhoneVerification::PURPOSE_GUEST_PURCHASE, $code, null);

        return '+'.$normalized;
    }

    /** رمز على الرقم الجديد — الرقم لا يتغير إلا بإثبات ملكيته (confirmPhoneChange) */
    public function sendPhoneChangeCode(User $user, string $phone, ?string $ip): void
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        if ($normalized === $user->normalized_phone) {
            throw ValidationException::withMessages([
                'phone' => ['هذا هو رقمك الحالي'],
            ]);
        }

        $this->assertPhoneAvailable($normalized, $user);

        $this->assertCanSend($normalized, PhoneVerification::PURPOSE_CHANGE_PHONE, $ip);

        $code = $this->issueCode($normalized, PhoneVerification::PURPOSE_CHANGE_PHONE, $user->id, $ip);

        $this->deliverOrFail($normalized, $code);
    }

    public function confirmPhoneChange(User $user, string $phone, string $code): User
    {
        $this->assertEnabled();

        $normalized = $this->normalize($phone);

        // خارج أي معاملة — المحاولة الخاطئة تُحسب ولا تُلغى بإلغاء معاملة
        $this->consumeCode($normalized, PhoneVerification::PURPOSE_CHANGE_PHONE, $code, $user->id);

        // قد يكون الرقم أُخذ بين إرسال الرمز وتأكيده
        $this->assertPhoneAvailable($normalized, $user);

        $user->update(['phone' => '+'.$normalized]);

        return $user;
    }

    /**
     * ربط رقم بحساب قديم سُجّل بالبريد بلا رقم (أو برقم لا يُدخل به) — كي لا ينشئ صاحبه حساباً
     * جديداً فارغاً حين صار الدخول بالرقم فقط. يثبت ملكية الحساب (البريد وكلمة المرور) وملكية الرقم
     * (رمز عليه مربوط بهذا الحساب) معاً. الخطوة الأولى تفحص كلمة المرور قبل إرسال أي رمز.
     */
    public function sendLinkCode(string $email, string $password, string $phone, ?string $ip): void
    {
        $this->assertEnabled();

        $user = $this->linkableAccount($email, $password);

        $normalized = $this->normalize($phone);

        $this->assertLinkablePhone($normalized, $user);

        $this->assertCanSend($normalized, PhoneVerification::PURPOSE_LINK, $ip);

        $code = $this->issueCode($normalized, PhoneVerification::PURPOSE_LINK, $user->id, $ip);

        $this->deliverOrFail($normalized, $code);
    }

    /**
     * @return array{user: User, token: string}
     */
    public function linkPhone(string $email, string $password, string $phone, string $code): array
    {
        $this->assertEnabled();

        $user = $this->linkableAccount($email, $password);

        $normalized = $this->normalize($phone);

        // خارج أي معاملة — المحاولة الخاطئة تُحسب ولا تُلغى بإلغاء معاملة
        $this->consumeCode($normalized, PhoneVerification::PURPOSE_LINK, $code, $user->id);

        // قد يكون الرقم أُخذ بين إرسال الرمز وتأكيده
        $this->assertLinkablePhone($normalized, $user);

        $user->update(['phone' => '+'.$normalized]);

        $account = $user->isSiblingAccount() ? $user->primaryAccount : $user;

        if (! $account) {
            throw ValidationException::withMessages([
                'email' => ['هذا الحساب معطّل، يرجى التواصل مع الإدارة'],
            ]);
        }

        return $this->auth->issueLogin($user, $account);
    }

    /** الصيغة الدولية الموحّدة، أو خطأ تحقق على phone لرقم غير صالح */
    public function normalize(string $phone): string
    {
        $normalized = PhoneNormalizer::toInternational($phone);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                'phone' => ['رقم الهاتف غير صالح — اكتبه مع رمز الدولة'],
            ]);
        }

        return $normalized;
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages([
                'phone' => ['الدخول برقم الهاتف غير متاح حالياً — سجّل الدخول بالبريد الإلكتروني'],
            ]);
        }
    }

    /** حساب طالب أو معلم بكلمة مرور صحيحة، لا يدخل برقمه بعد (وإلا فليدخل به لا أن يربط غيره) */
    private function linkableAccount(string $email, string $password): User
    {
        [$user, $account] = $this->auth->verifyCredentials($email, $password);

        // قبل أي كتابة — وإلا رُبط الرقم بحساب معطّل ثم رُفض دخوله في issueLogin
        if (! $user->is_active || ! $account->is_active) {
            throw ValidationException::withMessages([
                'email' => ['هذا الحساب معطّل، يرجى التواصل مع الإدارة'],
            ]);
        }

        if (! $this->logsInByPhone($user) || $user->account_type === User::ACCOUNT_GUEST) {
            throw ValidationException::withMessages([
                'email' => ['هذا الحساب يدخل بالبريد الإلكتروني وكلمة المرور من صفحة دخول الإدارة'],
            ]);
        }

        if ($this->requiresPhoneLogin($user)) {
            throw ReasonedValidationException::because(self::REASON_USES_PHONE_LOGIN, [
                'email' => ['حسابك مرتبط برقم هاتف أصلاً — سجّل الدخول به من صفحة تسجيل الدخول'],
            ]);
        }

        return $user;
    }

    /**
     * الرقم صالح للربط متى لم يملكه حساب آخر إلا من عائلة الحساب نفسه (إخوة يتشاركون رقماً) —
     * أدق من UniquePhone هنا: رقم الحساب الحالي المكرر قديماً مع عائلة أخرى لا يُدخل به، فلا يُربط.
     */
    private function assertLinkablePhone(string $normalized, User $user): void
    {
        $family = fn (User $u) => $u->primary_user_id ?? $u->id;

        $takenByOthers = User::withTrashed()
            ->where('normalized_phone', $normalized)
            ->where('id', '!=', $user->id)
            ->get()
            ->contains(fn (User $other) => $family($other) !== $family($user));

        if ($takenByOthers) {
            throw ReasonedValidationException::because(self::REASON_REGISTERED, [
                'phone' => ['هذا الرقم مسجّل لحساب آخر — إن كان حسابك فسجّل الدخول به، أو اربط رقماً غيره'],
            ]);
        }
    }

    private function phoneAvailable(string $normalized, ?User $user, bool $excludeGuestAccounts = false): bool
    {
        return Validator::make(
            ['phone' => '+'.$normalized],
            ['phone' => [new UniquePhone($user?->id, $excludeGuestAccounts)]],
        )->passes();
    }

    private function assertPhoneAvailable(string $normalized, ?User $user): void
    {
        Validator::make(
            ['phone' => '+'.$normalized],
            ['phone' => [new UniquePhone($user?->id)]],
            [],
            ['phone' => 'رقم الهاتف'],
        )->validate();
    }

    private function assertCanSend(string $normalized, string $purpose, ?string $ip): void
    {
        $recent = PhoneVerification::where('phone', $normalized)->where('purpose', $purpose);

        if ((clone $recent)->where('created_at', '>', now()->subSeconds(self::RESEND_COOLDOWN_SECONDS))->exists()) {
            throw ValidationException::withMessages([
                'phone' => ['أُرسل رمز قبل قليل — انتظر دقيقة قبل طلب رمز جديد'],
            ]);
        }

        $tooManyForPhone = (clone $recent)->where('created_at', '>', now()->subHour())->count() >= self::MAX_CODES_PER_PHONE_PER_HOUR;

        $tooManyForIp = $ip !== null && PhoneVerification::where('ip_address', $ip)
            ->where('created_at', '>', now()->subHour())
            ->count() >= self::MAX_CODES_PER_IP_PER_HOUR;

        if ($tooManyForPhone || $tooManyForIp) {
            throw ValidationException::withMessages([
                'phone' => ['طلبت رموزاً كثيرة — حاول مرة أخرى بعد ساعة'],
            ]);
        }
    }

    private function issueCode(string $normalized, string $purpose, ?int $userId, ?string $ip): string
    {
        $code = (string) random_int(100000, 999999);

        DB::transaction(function () use ($normalized, $purpose, $userId, $ip, $code) {
            // رمز جديد يُبطل كل ما سبقه لنفس الرقم والغرض
            PhoneVerification::where('phone', $normalized)
                ->where('purpose', $purpose)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->update(['expires_at' => now()]);

            PhoneVerification::create([
                'phone' => $normalized,
                'purpose' => $purpose,
                'user_id' => $userId,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::CODE_VALID_MINUTES),
                'ip_address' => $ip,
            ]);
        });

        return $code;
    }

    private function consumeCode(string $normalized, string $purpose, string $code, ?int $userId): void
    {
        $verification = PhoneVerification::where('phone', $normalized)
            ->where('purpose', $purpose)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        if (! $verification || ! $verification->isUsable()) {
            throw ValidationException::withMessages([
                'code' => ['رمز التحقق منتهٍ أو غير موجود — اطلب رمزاً جديداً'],
            ]);
        }

        if (! Hash::check($code, $verification->code_hash)) {
            // المحاولة الخاطئة تُحسب فوراً — لا تُستدعى هذه الدالة داخل معاملة قد تُلغى
            $verification->increment('attempts');

            throw ValidationException::withMessages([
                'code' => ['رمز التحقق غير صحيح'],
            ]);
        }

        // استهلاك ذرّي: طلبان متزامنان بنفس الرمز يمر أحدهما فقط
        $consumed = PhoneVerification::whereKey($verification->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        if ($consumed === 0) {
            throw ValidationException::withMessages([
                'code' => ['رمز التحقق مستخدم مسبقاً — اطلب رمزاً جديداً'],
            ]);
        }
    }

    /**
     * حسابات الطلاب والمعلمين والداعمين الأكاديميين التي يدخلها هذا الرقم — لا حسابات الظل (لا دخول لها أصلاً) ولا أدوار أخرى:
     * الأدمن وبقية الموظفين يدخلون بالبريد وكلمة المرور كما هم.
     *
     * @return Collection<int, User>
     */
    private function loginCandidates(string $normalized): Collection
    {
        return User::where('normalized_phone', $normalized)
            ->whereIn('role', self::PHONE_LOGIN_ROLES)
            ->where('account_type', '!=', User::ACCOUNT_GUEST)
            ->with('primaryAccount')
            ->orderBy('id')
            ->get();
    }

    /**
     * الحسابات التي يدخلها الرقم، حساب لكل عائلة: الأساسي إن كان يحمل الرقم (ويبدّل لإخوته من داخل
     * المنصة)، وإلا أول أخ يحمله. أكثر من حساب = رقم مكرر بين حسابات مستقلة، يختار الداخل منها.
     *
     * @return Collection<int, User>
     */
    private function loginChoices(string $normalized, bool $failIfEmpty = true): Collection
    {
        $choices = $this->loginCandidates($normalized)
            ->groupBy(fn (User $user) => $user->primary_user_id ?? $user->id)
            ->map(fn (Collection $family) => $family->first(fn (User $user) => ! $user->isSiblingAccount()) ?? $family->first())
            ->values();

        if ($choices->isEmpty() && $failIfEmpty) {
            throw ReasonedValidationException::because(self::REASON_NOT_REGISTERED, [
                'phone' => ['لا يوجد حساب بهذا الرقم — أنشئ حساباً جديداً، أو إن كان لك حساب سجّلته بالبريد الإلكتروني فاربط رقمك به'],
            ]);
        }

        return $choices;
    }

    /** @param  Collection<int, User>  $candidates */
    private function resolveAmong(Collection $candidates): ?User
    {
        if ($candidates->count() <= 1) {
            return $candidates->first();
        }

        $familyIds = $candidates->map(fn (User $user) => $user->primary_user_id ?? $user->id)->unique();
        $primary = $candidates->first(fn (User $user) => ! $user->isSiblingAccount());

        return $familyIds->count() === 1 ? $primary : null;
    }

    /** إرسال متزامن — الفشل يُعرض للمستخدم ليصحح رقمه بدل انتظار رمز لن يصل */
    private function deliverOrFail(string $normalized, string $code): void
    {
        try {
            $this->deliver($normalized, $code);
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'phone' => ['تعذّر إرسال الرمز عبر واتساب — تأكد أن الرقم مفعّل على واتساب ثم أعد المحاولة'],
            ]);
        }
    }

    private function deliver(string $normalized, string $code): void
    {
        if (config('auth.phone_login.driver') === 'log') {
            Log::info("Phone OTP for +{$normalized}: {$code}");

            return;
        }

        $message = (new WhatsAppMessage((string) config('services.whatsapp.otp_template')))
            ->language((string) config('services.whatsapp.otp_language', 'ar'))
            ->otpCode($code);

        $this->whatsapp->send($normalized, $message);
    }
}
