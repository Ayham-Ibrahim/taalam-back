<?php

namespace App\Http\Requests\Teacher;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchTeachersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'teacher_type' => ['nullable', Rule::in(['school', 'university', 'training_center'])],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'curriculum_id' => ['nullable', 'integer', 'exists:curricula,id'],
            'stage_id' => ['nullable', 'integer', 'exists:stages,id'],
            'grade' => ['nullable', 'integer', 'min:1', 'max:12'],
            'language_id' => ['nullable', 'integer', 'exists:languages,id'],
            'major_id' => ['nullable', 'integer', 'exists:majors,id'],
            'course_field_id' => ['nullable', 'integer', 'exists:course_fields,id'],
            'min_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'city' => ['nullable', 'string', 'max:80'],
            'q' => ['nullable', 'string', 'max:150'],
            'sort' => ['nullable', Rule::in(['rating', 'students', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
