<?php

namespace App\Http\Resources\Package;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * الأدمن يرى كل شيء: سعر المعلم، النسبة، السعر النهائي، عائد المنصة.
 */
class AdminPackageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'teacher_id' => $this->teacher_id,
            'teacher' => $this->whenLoaded('teacher', fn () => [
                'id' => $this->teacher->id,
                'teacher_type' => $this->teacher->teacher_type,
                'name' => $this->teacher->user?->name,
            ]),
            'title' => $this->title,
            'description' => $this->description,
            'subject_id' => $this->subject_id,
            'subject' => $this->whenLoaded('subject', fn () => $this->subject?->name_ar),
            'session_format' => $this->session_format,
            'is_trial' => (bool) $this->is_trial,
            // campaign: باقة حملة مخفضة — لحسابات الحملة فقط، مبلغها للمنصة والمعلم براتب ثابت
            'audience' => $this->audience ?? 'public',
            // حملة باقة الحملة — null: باقة سابقة لم يربطها الأدمن بعد (مخفية عن الجميع)
            'campaign_id' => $this->campaign_id,
            'campaign' => $this->whenLoaded('campaign', fn () => $this->campaign ? [
                'id' => $this->campaign->id, 'name' => $this->campaign->name, 'slug' => $this->campaign->slug,
            ] : null),
            // منطقة ساعات schedules (start_time/end_time) — لازمة لعرض نوافذ باقة الحملة بمنطقة المشاهد
            'schedule_timezone' => $this->schedule_timezone,
            'capacity' => $this->capacity,
            'enrolled_count' => $this->enrolled_count,
            'sessions_count' => $this->sessions_count,
            // باقة حرة: sessions_count حدها الأدنى، والطالب يختار عدده حتى max_sessions
            'is_flexible' => (bool) $this->is_flexible,
            'max_sessions' => $this->max_sessions,
            'teacher_price' => (float) $this->teacher_price,
            'platform_margin_percent' => $this->platform_margin_percent !== null ? (float) $this->platform_margin_percent : null,
            'student_price' => $this->student_price !== null ? (float) $this->student_price : null,
            'platform_revenue' => $this->platform_revenue !== null ? (float) $this->platform_revenue : null,
            'pending_teacher_price' => $this->pending_teacher_price !== null ? (float) $this->pending_teacher_price : null,
            'price_change_requested_at' => $this->price_change_requested_at,
            'price_change_rejection_reason' => $this->price_change_rejection_reason,
            'currency' => $this->currency,
            'discount_percent' => $this->discount_percent !== null ? (float) $this->discount_percent : null,
            // باقة الحملة: السعر قبل التخفيض (يُعرض مشطوباً) — null بلا سعر قديم
            'original_price' => $this->original_price !== null ? (float) $this->original_price : null,
            'status' => $this->status,
            'is_featured' => (bool) $this->is_featured,
            'teacher_deleted_at' => $this->teacher_deleted_at,
            'can_delete' => $this->when($this->has_bookings !== null, fn () => ! $this->has_bookings),
            'submitted_at' => $this->submitted_at,
            'approved_at' => $this->approved_at,
            'approved_by' => $this->approved_by,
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
