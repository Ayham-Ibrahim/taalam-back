<?php

namespace App\Http\Requests\SupporterPayout;

use App\Models\SupporterPayout;
use Illuminate\Foundation\Http\FormRequest;

class MarkSupporterPayoutPaidRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('markPaid', SupporterPayout::class);
    }

    public function rules(): array
    {
        return [
            'transfer_reference' => ['nullable', 'string', 'max:120'],
        ];
    }
}
