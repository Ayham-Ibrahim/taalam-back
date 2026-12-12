<?php

namespace App\Http\Requests\Teacher;

use App\Models\Teacher;
use App\Rules\UniquePhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InviteTeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('invite', Teacher::class);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:25', new UniquePhone],
            'teacher_type' => ['required', Rule::in(['school', 'university', 'training_center'])],
            // يختارها الأدمن من القائمة — يستبدلها متصفح المعلم لاحقاً عند قبول الدعوة
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all_with_bc'],
        ];
    }
}
