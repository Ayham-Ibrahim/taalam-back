<?php

namespace App\Http\Requests\Student;

use App\Http\Requests\Concerns\CreatesAccountByPhone;
use App\Models\Student;
use App\Rules\UniquePhone;
use App\Support\StudentLocationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/** بالبريد وكلمة المرور، أو بالرقم وحده متى فُعّل الدخول بالهاتف (CreatesAccountByPhone) */
class CreateStudentAccountRequest extends FormRequest
{
    use CreatesAccountByPhone;

    public function authorize(): bool
    {
        return $this->user()->can('create', Student::class);
    }

    public function rules(): array
    {
        return $this->withPhoneAccount([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:25', new UniquePhone],
            'password' => ['required', Password::defaults()],
            // يختارها الأدمن من القائمة — بلا قيمة تبقى الافتراضية (Asia/Riyadh)
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all_with_bc'],
            ...StudentLocationRules::rules($this->input('country_id')),
        ]);
    }

    public function messages(): array
    {
        return StudentLocationRules::messages();
    }
}
