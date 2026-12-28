<?php

namespace App\Http\Requests\SupportPackagePurchase;

use Illuminate\Foundation\Http\FormRequest;

class GuestPurchaseSupportPackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:25', 'regex:/^\+?[0-9\s\-()]{7,24}$/'],
            'code' => ['required', 'digits:6'],
            'name' => ['required', 'string', 'max:150'],
            'coupon_code' => ['nullable', 'string', 'max:30'],
        ];
    }

    public function attributes(): array
    {
        return [
            'phone' => 'رقم الهاتف',
            'code' => 'رمز التحقق',
            'name' => 'الاسم',
            'coupon_code' => 'كود الخصم',
        ];
    }
}
