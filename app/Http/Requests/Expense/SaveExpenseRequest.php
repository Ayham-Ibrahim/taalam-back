<?php

namespace App\Http\Requests\Expense;

use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** إضافة أو تعديل بند مصروف للمنصة (بالدرهم) — للأدمن والمحاسب */
class SaveExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view-finance-reports');
    }

    public function rules(): array
    {
        return [
            'spent_on' => ['required', 'date'],
            'category' => ['required', Rule::in(array_keys(Expense::CATEGORIES))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'spent_on' => 'تاريخ الصرف',
            'category' => 'الفئة',
            'amount' => 'المبلغ',
            'note' => 'الملاحظة',
        ];
    }
}
