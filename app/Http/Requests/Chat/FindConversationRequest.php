<?php

namespace App\Http\Requests\Chat;

use App\Models\Conversation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * user_id: زر "مراسلة" في صفحات الحجز/الكورس/قائمة الطلاب — يجلب المحادثة القائمة مع ذلك المستخدم.
 * teacher_id / academic_supporter_id: زر "مراسلة" في بطاقة المعلم/الداعم وصفحته — يفتحها الطالب مباشرة.
 */
class FindConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewAny', Conversation::class);
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required_without_all:teacher_id,academic_supporter_id', 'integer', 'exists:users,id'],
            'teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'academic_supporter_id' => ['nullable', 'integer', 'exists:academic_supporters,id'],
        ];
    }
}
