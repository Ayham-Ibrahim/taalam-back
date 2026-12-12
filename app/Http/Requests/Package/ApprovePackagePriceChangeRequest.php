<?php

namespace App\Http\Requests\Package;

use App\Models\Package;
use Illuminate\Foundation\Http\FormRequest;

class ApprovePackagePriceChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('approve', Package::class);
    }

    public function rules(): array
    {
        return [
            // بلا نسبة تبقى نسبة المنصة الحالية للباقة
            'platform_margin_percent' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
