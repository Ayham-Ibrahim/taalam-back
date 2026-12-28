<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\RegistersStudentByPhone;
use App\Rules\UniquePhone;
use App\Support\StudentLocationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterStudentRequest extends FormRequest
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
            // حساب الظل (guest) لزائر حجز الجلسة المجانية لا يمنع التسجيل — يتحول هو نفسه (AuthService::createOrUpgradeGuestStudent)
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->where(fn ($q) => $q->where('account_type', '!=', 'guest'))],
            'phone' => ['nullable', 'string', 'max:25', new UniquePhone(excludeGuestAccounts: true)],
            'whatsapp' => ['nullable', 'string', 'max:25'],
            'gender' => ['nullable', Rule::in(['male', 'female'])],
            'password' => ['required', 'confirmed', Password::defaults()],
            // منطقة متصفح الطالب الفعلية وقت التسجيل — تُلتقَط مرة واحدة هنا فقط (راجع AuthService::registerStudent)
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all_with_bc'],
            // اختياري: الواجهة تنشئ الحساب أولاً ثم تطلب الملف الدراسي في /complete-profile
            // (education_type=null يحجز الطالب هناك). إن أُرسل تبقى شروطه كما هي.
            'education_type' => ['nullable', Rule::in(['school', 'university', 'training'])],

            'curriculum_id' => ['required_if:education_type,school', 'nullable', 'exists:curricula,id'],
            'stage_id' => ['required_if:education_type,school', 'nullable', 'exists:stages,id'],
            'grade' => ['nullable', 'integer', 'min:1', 'max:12'],

            'university_id' => ['required_if:education_type,university', 'nullable', 'exists:universities,id'],
            'major_id' => ['required_if:education_type,university', 'nullable', 'exists:majors,id'],
            'academic_level' => ['required_if:education_type,university', 'nullable', Rule::in(['diploma', 'bachelor', 'master'])],

            'course_field_id' => ['required_if:education_type,training', 'nullable', 'exists:course_fields,id'],
            'level' => ['required_if:education_type,training', 'nullable', Rule::in(['beginner', 'intermediate', 'advanced'])],

            // الدولة والولاية — تغذي تقارير التسويق (موقع × منهاج)
            ...StudentLocationRules::rules($this->input('country_id')),

            'birth_date' => ['nullable', 'date', 'before:today'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_phone' => ['nullable', 'string', 'max:25'],
            // موافقة صريحة على سياسة الطالب (legal_pages: student-policy) — تُحفظ في users.policy_accepted_at
            'accept_policy' => ['accepted'],
        ]);
    }

    public function attributes(): array
    {
        return [
            'name' => 'الاسم',
            'email' => 'البريد الإلكتروني',
            'phone' => 'رقم الهاتف',
            'password' => 'كلمة المرور',
            'code' => 'رمز التحقق',
            'education_type' => 'نوع التعليم',
            'curriculum_id' => 'المنهج',
            'country_id' => 'الدولة',
            'region_id' => 'الولاية',
            'stage_id' => 'المرحلة',
            'university_id' => 'الجامعة',
            'major_id' => 'التخصص',
            'course_field_id' => 'مجال الدورة',
            'accept_policy' => 'الموافقة على سياسة الطالب',
        ];
    }

    public function messages(): array
    {
        return StudentLocationRules::messages();
    }
}
