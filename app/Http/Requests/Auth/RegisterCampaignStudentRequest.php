<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\RegistersStudentByPhone;
use App\Rules\UniquePhone;
use App\Support\StudentLocationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** تسجيل من رابط الحملة — الاسم والبريد والهاتف وكلمة المرور فقط (أو الهاتف والرمز، راجع RegistersStudentByPhone) */
class RegisterCampaignStudentRequest extends FormRequest
{
    use RegistersStudentByPhone;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->withPhoneRegistration([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->where(fn ($q) => $q->where('account_type', '!=', 'guest'))],
            'phone' => ['required', 'string', 'max:25', new UniquePhone(excludeGuestAccounts: true)],
            'password' => ['required', 'confirmed', Password::defaults()],
            'timezone' => ['nullable', 'string', 'max:64'],
            // موقع الطالب القادم من الحملة — يقيس به التسويق وصول كل حملة جغرافياً
            ...StudentLocationRules::rules($this->input('country_id')),
            'accept_policy' => ['accepted'],
        ]);
    }

    public function attributes(): array
    {
        return [
            'name' => 'الاسم',
            'email' => 'البريد الإلكتروني',
            'phone' => 'رقم الهاتف',
            'country_id' => 'الدولة',
            'region_id' => 'الولاية',
            'password' => 'كلمة المرور',
            'code' => 'رمز التحقق',
            'accept_policy' => 'الموافقة على سياسة الطالب',
        ];
    }

    public function messages(): array
    {
        return StudentLocationRules::messages();
    }
}
