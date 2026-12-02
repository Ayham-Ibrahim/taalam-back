<?php

namespace App\Http\Requests\Payout;

use App\Models\Employee;
use App\Models\Payout;
use Illuminate\Foundation\Http\FormRequest;

/** زر "تحديد الكل كمدفوع" في صفحة المستحقات المالية — FinancePayoutService::markAllPaid */
class MarkAllPayoutsPaidRequest extends FormRequest
{
    public const SCOPES = ['all', 'teachers', 'supporters', 'employees'];

    /** نفس صلاحيتي التحديد الفردي: markPaid على الكشوف (المعلمون والداعمون) و manage على الرواتب */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user->can('markPaid', Payout::class) && $user->can('manage', Employee::class);
    }

    public function rules(): array
    {
        return [
            'scope' => ['required', 'in:'.implode(',', self::SCOPES)],
            'month' => ['nullable', 'date_format:Y-m'],
        ];
    }
}
