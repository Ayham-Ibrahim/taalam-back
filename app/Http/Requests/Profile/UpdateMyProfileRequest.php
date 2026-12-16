<?php

namespace App\Http\Requests\Profile;

use App\Rules\PhoneUnchangedWhenLoginByPhone;
use App\Rules\UniquePhone;
use App\Services\PhoneOtpService;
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
            'phone' => [...$phoneFormat, new UniquePhone($this->user()->id), new PhoneUnchangedWhenLoginByPhone($this->user())],
            // من يدخل برقمه يضيف بريد التواصل أو يعدّله من إعداداته (ليس وسيلة دخوله، فلا تحقق برمز) —
            // حساب الأخ يستعمل بريد الأساسي، ومن يدخل بالبريد لا يغيّره من هنا
            'email' => app(PhoneOtpService::class)->logsInByPhone($this->user()) && ! $this->user()->isSiblingAccount()
                ? ['nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($this->user()->id)]
                : ['exclude'],
            'whatsapp' => $phoneFormat,
            'gender' => ['nullable', Rule::in(['male', 'female'])],
            // اختيار المستخدم اليدوي للمنطقة الزمنية من الإعدادات
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all_with_bc'],
            'timezone_auto' => ['nullable', 'boolean'],
        ];
    }

    /** الرقم المقفل لا يتغير من هنا (PhoneUnchangedWhenLoginByPhone) */
    public function lockedPhone(): bool
    {
        return PhoneUnchangedWhenLoginByPhone::locks($this->user());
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
