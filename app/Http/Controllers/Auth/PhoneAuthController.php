<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChoosePhoneLoginAccountRequest;
use App\Http\Requests\Auth\LinkPhoneRequest;
use App\Http\Requests\Auth\SendLinkPhoneCodeRequest;
use App\Http\Requests\Auth\SendPhoneCodeRequest;
use App\Http\Requests\Auth\VerifyPhoneCodeRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use App\Services\PhoneOtpService;
use App\Services\SiblingAccountService;
use Illuminate\Http\Request;

/** دخول الطالب والمعلم برقم هاتفه ورمز واتساب، وتغيير رقمه بنفس الرمز — راجع PhoneOtpService */
class PhoneAuthController extends Controller
{
    public function __construct(
        private readonly PhoneOtpService $phoneOtp,
        private readonly AuthService $authService,
        private readonly SiblingAccountService $siblings,
    ) {}

    /** طرق الدخول المتاحة — الفرونت يعرض الدخول بالهاتف فقط متى فُعّل */
    public function options()
    {
        return $this->success(['phone_login' => $this->phoneOtp->enabled()]);
    }

    /** رقم غير مسجل يُرفض صراحةً (reason: phone_not_registered) — الفرونت يعرض إنشاء حساب أو ربط الرقم */
    public function sendLoginCode(SendPhoneCodeRequest $request)
    {
        $this->phoneOtp->sendLoginCode($request->validated('phone'), $request->ip());

        return $this->success(null, 'أرسلنا رمز الدخول إلى رقمك على واتساب');
    }

    public function login(VerifyPhoneCodeRequest $request)
    {
        $result = $this->phoneOtp->login($request->validated('phone'), $request->validated('code'));

        // رقم مكرر بين حسابات مستقلة — الاسم والدور فقط، لا بريد ولا رقم حساب ليس بالضرورة لصاحب الرقم
        if (isset($result['choices'])) {
            return $this->success([
                'ticket' => $result['ticket'],
                'choices' => $result['choices']->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'role' => $user->role,
                    'avatar_path' => $user->avatar_path,
                ])->all(),
            ], 'اختر الحساب الذي تريد الدخول إليه');
        }

        return $this->loggedIn($result, $request);
    }

    /** الخطوة الثانية لرقم مكرر بين حسابات مستقلة — التذكرة من login */
    public function chooseLoginAccount(ChoosePhoneLoginAccountRequest $request)
    {
        $result = $this->phoneOtp->chooseLoginAccount($request->validated('ticket'), (int) $request->validated('user_id'));

        return $this->loggedIn($result, $request);
    }

    /** @param  array{user: User, token: string}  $result */
    private function loggedIn(array $result, Request $request)
    {
        return $this->success([
            'user' => new UserResource($result['user']),
            'token' => $result['token'],
            'accounts' => $this->familyAccounts($result['user'], $request),
        ], 'تم تسجيل الدخول بنجاح');
    }

    /**
     * الرقم يُدخل الحساب الأساسي وإخوته بلا رقم — فإن كان له إخوة تُعاد حسابات العائلة النشطة ليختار
     * الداخل أحدها ويبدّل إليه بالتوكن المُعاد عبر me/switch-account. null = حساب واحد يدخل مباشرة.
     */
    private function familyAccounts(User $user, Request $request): ?array
    {
        if (! $user->isStudent()) {
            return null;
        }

        $family = $this->siblings->family($user)->filter(fn (User $member) => $member->is_active)->values();

        if ($family->count() < 2) {
            return null;
        }

        return $family->map(fn (User $member) => [
            ...(new UserResource($member))->resolve($request),
            'is_current' => $member->id === $user->id,
        ])->all();
    }

    /** رمز إثبات الرقم قبل تسجيل طالب جديد — يُرسل مع code في register/student أو تسجيل الحملة */
    public function sendRegisterCode(SendPhoneCodeRequest $request)
    {
        $this->phoneOtp->sendRegisterCode($request->validated('phone'), $request->ip());

        return $this->success(null, 'أرسلنا رمز التحقق إلى رقمك على واتساب');
    }

    /** حساب قديم بلا رقم: يثبت بريده وكلمة مروره ثم يُرسل الرمز على الرقم الذي يريد ربطه */
    public function sendLinkCode(SendLinkPhoneCodeRequest $request)
    {
        $data = $request->validated();

        $this->phoneOtp->sendLinkCode($data['email'], $data['password'], $data['phone'], $request->ip());

        return $this->success(null, 'أرسلنا رمز التحقق إلى رقمك على واتساب');
    }

    /** يربط الرقم ويُدخل صاحبه مباشرة — ومن الآن يدخل برقمه */
    public function linkPhone(LinkPhoneRequest $request)
    {
        $data = $request->validated();

        $result = $this->phoneOtp->linkPhone($data['email'], $data['password'], $data['phone'], $data['code']);

        return $this->success([
            'user' => new UserResource($result['user']),
            'token' => $result['token'],
        ], 'تم ربط رقمك بحسابك — من الآن سجّل الدخول به');
    }

    public function sendPhoneChangeCode(SendPhoneCodeRequest $request)
    {
        $this->phoneOtp->sendPhoneChangeCode($request->user(), $request->validated('phone'), $request->ip());

        return $this->success(null, 'أرسلنا رمز التحقق إلى الرقم الجديد على واتساب');
    }

    public function confirmPhoneChange(VerifyPhoneCodeRequest $request)
    {
        $user = $this->phoneOtp->confirmPhoneChange($request->user(), $request->validated('phone'), $request->validated('code'));

        return $this->success(new UserResource($this->authService->loadRoleRelation($user)), 'تم تغيير رقم الهاتف بنجاح');
    }
}
