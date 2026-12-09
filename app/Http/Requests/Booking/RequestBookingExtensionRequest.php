<?php

namespace App\Http\Requests\Booking;

use App\Services\BookingService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * جلسات إضافية على اشتراك فردي — موعد مستقل لكل جلسة كالطلب الفردي تماماً
 * (RequestIndividualBookingRequest). أهلية الاشتراك وفحص المواعيد في BookingService::requestExtension.
 */
class RequestBookingExtensionRequest extends FormRequest
{
    public function authorize(): bool
    {
        // نفس الطلب لمسارين: الطالب يطلب تمديداً، والمعلم يمدّد لطالبه (extendForStudent)
        $ability = $this->routeIs('bookings.extend-for-student') ? 'extendForStudent' : 'extend';

        return $this->user()->can($ability, $this->route('booking'));
    }

    public function rules(): array
    {
        return [
            'slots' => ['required', 'array', 'min:1', 'max:'.BookingService::MAX_EXTENSION_SESSIONS],
            'slots.*.date' => ['required', 'date'],
            'slots.*.start_time' => ['required', 'date_format:H:i'],
        ];
    }
}
