<?php

namespace App\Http\Requests\AcademicSupporter;

use App\Rules\UniquePhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAcademicSupporterProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('academicSupporter'));
    }

    public function rules(): array
    {
        return [
            'bio' => ['nullable', 'string', 'max:500'],
            'qualification' => ['nullable', Rule::in(['bachelor', 'master', 'phd', 'professional_cert', 'diploma'])],
            'experience_years' => ['nullable', Rule::in(['under_1', '1_3', '3_5', 'over_5'])],
            'subject_ids' => ['nullable', 'array', 'max:30'],
            'subject_ids.*' => ['integer', 'exists:subjects,id'],
            'language_ids' => ['nullable', 'array', 'max:20'],
            'language_ids.*' => ['integer', 'exists:languages,id'],
            'university_id' => ['nullable', 'integer', 'exists:universities,id'],
            'major_id' => ['nullable', 'integer', 'exists:majors,id'],

            // بريد الدخول ورقمه للأدمن حصراً — لا يظهران بـ validated() لغير الأدمن، فلا يغيّرهما الداعم من هنا
            ...($this->user()->isAdmin() ? $this->accountRules() : []),
        ];
    }

    private function accountRules(): array
    {
        $user = $this->route('academicSupporter')->user;

        return [
            // من سجّل برقمه بلا بريد يبقى بلا بريد حتى يُضاف له، ومن له بريد لا يُمسح
            'email' => ['sometimes', $user?->email === null ? 'nullable' : 'required', 'string', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user?->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:25', 'regex:/^\+?\d{7,24}$/', new UniquePhone($user?->id)],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email' => 'صيغة البريد الإلكتروني غير صحيحة.',
            'email.max' => 'البريد الإلكتروني يجب ألا يتجاوز 150 حرفاً.',
            'email.unique' => 'هذا البريد الإلكتروني مستخدم في حساب آخر.',
            'phone.regex' => 'رقم الهاتف يجب أن يحتوي أرقامًا فقط (من 7 إلى 24 رقمًا)، ويمكن أن يبدأ بعلامة + للرقم الدولي.',
        ];
    }
}
