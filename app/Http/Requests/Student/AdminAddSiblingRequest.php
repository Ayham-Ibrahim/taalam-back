<?php

namespace App\Http\Requests\Student;

/** الأدمن يضيف أخاً لعائلة طالب — نفس حقول AddSiblingRequest، والصلاحية للأدمن (StudentPolicy::addSibling) */
class AdminAddSiblingRequest extends AddSiblingRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('addSibling', $this->route('student'));
    }
}
