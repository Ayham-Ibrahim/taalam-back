<?php

namespace App\Http\Requests\Auth;

use App\Rules\UniquePhone;
use App\Services\PhoneOtpService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterTeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            // نفس قيود CreateTeacherAccountRequest (الاسم أحرف فقط، الهاتف أرقام فقط) —
            // اسم المعلم يظهر علناً بملفه الشخصي، فنفس المعيار المفروض حين ينشئه الأدمن.
            'name' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\p{M}]+(?:[\s\'-][\p{L}\p{M}]+)*$/u'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:25', 'regex:/^\+?\d{7,24}$/', new UniquePhone],
            'teacher_type' => ['required', Rule::in(['school', 'university', 'training_center'])],
            // confirmed إلزامية هنا (بعكس إنشاء الأدمن للحساب) — المعلم هو من يختار
            // كلمة مروره بنفسه، فلازم تأكيدها لتفادي خطأ كتابة لا يكتشفه إلا لاحقاً.
            'password' => ['required', 'confirmed', Password::defaults()],
            // موافقة صريحة على سياسة المعلم (legal_pages: teacher-policy) — تُحفظ في users.policy_accepted_at
            'accept_policy' => ['accepted'],
            // منطقة متصفح المعلم الفعلية وقت التسجيل — تُلتقَط مرة واحدة هنا فقط
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all_with_bc'],
        ];

        // متى فُعّل الدخول بالهاتف يدخل المعلم برقمه ورمز واتساب: الرقم يُثبَت برمز (register/phone/code)
        // بلا بريد ولا كلمة مرور، كالطالب (RegistersStudentByPhone). البريد يُضاف لاحقاً من الملف الشخصي
        if (app(PhoneOtpService::class)->enabled()) {
            unset($rules['password']);
            $rules['email'] = ['exclude'];
            $rules['phone'] = ['required', 'string', 'max:25', 'regex:/^\+?[0-9\s\-()]{7,24}$/', new UniquePhone];
            $rules['code'] = ['required', 'string', 'digits:6'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'الاسم يجب أن يحتوي على أحرف فقط من دون أرقام أو رموز',
            'phone.regex' => 'أدخل رقم هاتف صحيحًا باستخدام الأرقام فقط',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'الاسم',
            'email' => 'البريد الإلكتروني',
            'phone' => 'رقم الهاتف',
            'password' => 'كلمة المرور',
            'code' => 'رمز التحقق',
            'teacher_type' => 'نوع الحساب',
            'accept_policy' => 'الموافقة على سياسة المعلم',
        ];
    }
}
