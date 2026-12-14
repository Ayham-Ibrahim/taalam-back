<?php

namespace App\Http\Resources\Package;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * المعلم يرى سعره وسعر الطالب النهائي، لكن لا يرى نسبة المنصة ولا عائدها (قرار معماري §2).
 */
class TeacherPackageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'teacher_id' => $this->teacher_id,
            'title' => $this->title,
            'description' => $this->description,
            'subject_id' => $this->subject_id,
            'subject' => $this->whenLoaded('subject', fn () => $this->subject?->name_ar),
            'session_format' => $this->session_format,
            'is_trial' => (bool) $this->is_trial,
            // campaign: باقة حملة مخفضة — لحسابات الحملة فقط، مبلغها للمنصة والمعلم براتب ثابت
            'audience' => $this->audience ?? 'public',
            // منطقة ساعات schedules (start_time/end_time) — لازمة لعرض نوافذ باقة الحملة بمنطقة المشاهد
            'schedule_timezone' => $this->schedule_timezone,
            'capacity' => $this->capacity,
            'enrolled_count' => $this->enrolled_count,
            'sessions_count' => $this->sessions_count,
            // باقة حرة: sessions_count حدها الأدنى، والطالب يختار عدده حتى max_sessions
            'is_flexible' => (bool) $this->is_flexible,
            'max_sessions' => $this->max_sessions,
            'teacher_price' => (float) $this->teacher_price,
            'student_price' => $this->student_price !== null ? (float) $this->student_price : null,
            // سعر ساعة جديد بانتظار موافقة الإدارة — teacher_price يبقى المعتمد حتى ذلك
            'pending_teacher_price' => $this->pending_teacher_price !== null ? (float) $this->pending_teacher_price : null,
            'price_change_requested_at' => $this->price_change_requested_at,
            'price_change_rejection_reason' => $this->price_change_rejection_reason,
            'currency' => $this->currency,
            'discount_percent' => $this->discount_percent !== null ? (float) $this->discount_percent : null,
            'status' => $this->status,
            'can_delete' => $this->when($this->has_bookings !== null, fn () => ! $this->has_bookings),
            'submitted_at' => $this->submitted_at,
            'approved_at' => $this->approved_at,
            'rejection_reason' => $this->rejection_reason,
            'curricula' => $this->whenLoaded('curricula'),
            'stages' => $this->whenLoaded('stages'),
            'grades' => $this->grades,
            'schedules' => $this->whenLoaded('schedules', fn () => $this->schedules->map(fn ($s) => [
                'id' => $s->id, 'date' => $s->date?->toDateString(), 'day_of_week' => $s->day_of_week, 'start_time' => $s->start_time, 'end_time' => $s->end_time, 'type' => $s->slotType(),
                // اللحظة الفعلية (UTC) — date/start_time بمنطقة المعلم، لا منطقة من يعرضها
                'starts_at' => $s->startsAt($this->schedule_timezone)?->toIso8601String(),
            ])),
            'created_at' => $this->created_at,
        ];
    }
}
