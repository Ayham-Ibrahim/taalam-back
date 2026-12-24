<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * فلاتر مستلمي رسائل واتساب (WhatsAppBroadcastService::recipientsQuery) — للمعاينة، ويعيد استعمالها
 * StoreWhatsAppBroadcastRequest تحت المفتاح filters. فلاتر الطلاب تُهمل لمعلمين والعكس.
 */
class WhatsAppBroadcastFiltersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return self::filterRules();
    }

    public static function filterRules(string $prefix = ''): array
    {
        return [
            "{$prefix}audience" => ['required', 'in:specific,students,teachers'],
            "{$prefix}user_ids" => ["required_if:{$prefix}audience,specific", 'array', 'max:1000'],
            "{$prefix}user_ids.*" => ['integer', 'distinct', 'exists:users,id'],
            "{$prefix}registered_from" => ['nullable', 'date'],
            "{$prefix}registered_to" => ['nullable', 'date'],
            "{$prefix}country_id" => ['nullable', 'integer', 'exists:countries,id'],
            // الطلاب
            "{$prefix}teacher_id" => ['nullable', 'integer', 'exists:teachers,id'],
            "{$prefix}package_id" => ['nullable', 'integer', 'exists:packages,id'],
            "{$prefix}course_id" => ['nullable', 'integer', 'exists:courses,id'],
            "{$prefix}subscription" => ['nullable', 'in:active,ended,paid,pending_payment,none'],
            "{$prefix}education_type" => ['nullable', 'in:school,university,training'],
            "{$prefix}curriculum_id" => ['nullable', 'integer', 'exists:curricula,id'],
            "{$prefix}grade" => ['nullable', 'integer', 'min:1', 'max:12'],
            "{$prefix}region_id" => ['nullable', 'integer', 'exists:regions,id'],
            // المعلمون
            "{$prefix}teacher_statuses" => ['nullable', 'array'],
            "{$prefix}teacher_statuses.*" => ['in:created,invited,active_unverified,pending_verification,verified,suspended,rejected'],
            "{$prefix}teacher_type" => ['nullable', 'in:school,university,training_center'],
        ];
    }
}
