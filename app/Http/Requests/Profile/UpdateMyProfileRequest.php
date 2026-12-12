<?php

namespace App\Http\Requests\Profile;

use App\Rules\UniquePhone;
use App\Services\PhoneOtpService;
use App\Support\PhoneNormalizer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** بيانات الحساب الأساسية لأي دور — المؤهلات الأكاديمية للطالب تُعدَّل عبر StudentController::update بشكل منفصل */
class UpdateMyProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // أرقام فقط (٧–٢٤ خانة) مع بادئة + اختيارية للرقم الدولي — نفس نمط
        // CreateTeacherAccountRequest، فلا يُقبل أي حرف أو رمز.
        $phoneFormat = ['nullable', 'string', 'max:25', 'regex:/^\+?[0-9]{7,24}$/'];

        return [
            'name' => ['required', 'string', 'max:150'],
            'phone' => [...$phoneFormat, new UniquePhone($this->user()->id), $this->phoneUnchangedWhenLoginByPhone()],
            // طالب أو معلم سجّل برقمه بلا بريد يضيفه من ملفه مرة واحدة — تغيير بريد قائم ليس من هذا المسار
            'email' => app(PhoneOtpService::class)->logsInByPhone($this->user()) && $this->user()->email === null && ! $this->user()->isSiblingAccount()
                ? ['nullable', 'email', 'max:150', 'unique:users,email']
                : ['exclude'],
            'whatsapp' => $phoneFormat,
            'gender' => ['nullable', Rule::in(['male', 'female'])],
            // اختيار المستخدم اليدوي للمنطقة الزمنية من الإعدادات
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all_with_bc'],
            'timezone_auto' => ['nullable', 'boolean'],
        ];
    }

    /**
     * رقم الطالب والمعلم هو وسيلة دخوله متى فُعّل الدخول بالهاتف — يتغير فقط بإثبات ملكية الرقم الجديد
     * (PhoneOtpService::confirmPhoneChange)، وإلا يستولي على الحساب كل من وصل لجلسة مفتوحة.
     */
    public function lockedPhone(): bool
    {
        $phoneOtp = app(PhoneOtpService::class);

        return $phoneOtp->logsInByPhone($this->user()) && $phoneOtp->enabled();
    }

    private function phoneUnchangedWhenLoginByPhone(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! $this->lockedPhone()) {
                return;
            }

            $user = $this->user();
            $unchanged = blank($value)
                ? blank($user->phone)
                : $value === $user->phone
                    || ($user->normalized_phone !== null && PhoneNormalizer::toInternational((string) $value) === $user->normalized_phone);

            if (! $unchanged) {
                $fail('لتغيير رقم الهاتف استخدم زر "تغيير الرقم" وأكّده بالرمز الذي يصلك على واتساب.');
            }
        };
    }

    public function attributes(): array
    {
        return [
            'name' => 'الاسم',
            'email' => 'البريد الإلكتروني',
            'phone' => 'رقم الهاتف',
            'whatsapp' => 'واتساب',
            'gender' => 'الجنس',
            'timezone' => 'المنطقة الزمنية',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الهاتف يجب أن يحتوي أرقامًا فقط (من ٧ إلى ٢٤ رقمًا)، ويمكن أن يبدأ بعلامة + للرقم الدولي.',
            'whatsapp.regex' => 'رقم الواتساب يجب أن يحتوي أرقامًا فقط (من ٧ إلى ٢٤ رقمًا)، ويمكن أن يبدأ بعلامة + للرقم الدولي.',
            'email.email' => 'صيغة البريد الإلكتروني غير صحيحة.',
            'email.max' => 'البريد الإلكتروني يجب ألا يتجاوز 150 حرفاً.',
            'email.unique' => 'هذا البريد الإلكتروني مستخدم في حساب آخر — أدخل بريداً غيره أو اترك الحقل فارغاً.',
        ];
    }
}
