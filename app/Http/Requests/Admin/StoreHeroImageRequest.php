<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreHeroImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return [
            'image' => ['required', 'image', 'max:5120', 'mimes:jpeg,jpg,png'],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => 'يرجى اختيار صورة',
            'image.image' => 'الملف يجب أن يكون صورة',
            'image.max' => 'حجم الصورة لا يجب أن يتجاوز 5 ميغابايت',
            'image.mimes' => 'صيغة الصورة يجب أن تكون jpeg أو jpg أو png',
        ];
    }
}
