<?php

namespace App\Http\Resources\Package;

use App\Models\CurriculumGradeSubject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * الطالب لا يرى سعر المعلم إطلاقاً — فقط السعر النهائي (§2 في القرارات المعمارية).
 */
class StudentPackageResource extends JsonResource
{
    /** وضع الطالب المشاهد مع الباقة (PackageController::viewerContext) — null = لا يُرسَل شيء */
    private ?array $viewer = null;

    public function forViewer(?array $viewer): static
    {
        $this->viewer = $viewer;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $booking = $this->viewer['booking'] ?? null;

        return [
            'id' => $this->id,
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
            // باقة حرة: الطالب يختار عدد جلساته من sessions_count إلى max_sessions ويدفع session_price × العدد
            // — student_price سعر الحد الأدنى ("يبدأ من")، وهو مضاعف session_price بالضبط (PricingService::calculatePackagePrice)
            'is_flexible' => $this->resource->isFlexible(),
            'max_sessions' => $this->resource->isFlexible() ? $this->max_sessions : null,
            'session_price' => $this->resource->isFlexible() && $this->student_price !== null
                ? round((float) $this->student_price / $this->sessions_count, 2)
                : null,
            'student_price' => $this->student_price !== null ? (float) $this->student_price : null,
            'currency' => $this->currency,
            'discount_percent' => $this->discount_percent !== null ? (float) $this->discount_percent : null,
            // باقة الحملة: السعر قبل التخفيض (يُعرض مشطوباً) — null بلا سعر قديم
            'original_price' => $this->original_price !== null ? (float) $this->original_price : null,
            'status' => $this->status,
            'is_featured' => (bool) $this->is_featured,
            'curricula' => $this->whenLoaded('curricula'),
            // اسم خانة المادة (مثلاً "علوم متقدمة" أو "أمريكي - عالمي") لكل منهج من مناهج
            // الباقة — بنفس ترتيب curricula أعلاه، null لمنهج بلا تصنيف/خانة مطابقة لهاد
            // المزيج (subject_id + grades). عرض فقط — لا يُستخدم كمفتاح فلترة/بحث.
            'subject_slot_labels' => $this->subject_id
                ? $this->whenLoaded('curricula', fn () => $this->curricula->map(
                    fn ($c) => CurriculumGradeSubject::labelFor($c->id, $this->subject_id, $this->grades ?? [])
                ))
                : null,
            'stages' => $this->whenLoaded('stages'),
            'grades' => $this->grades,
            'schedules' => $this->whenLoaded('schedules', fn () => $this->schedules->map(fn ($s) => [
                'id' => $s->id, 'date' => $s->date?->toDateString(), 'day_of_week' => $s->day_of_week, 'start_time' => $s->start_time, 'end_time' => $s->end_time, 'type' => $s->slotType(),
                // اللحظة الفعلية (UTC) — date/start_time بمنطقة المعلم، لا منطقة من يعرضها
                'starts_at' => $s->startsAt($this->schedule_timezone)?->toIso8601String(),
            ])),
            // حجز الطالب القائم على هذه الباقة (Booking::open) — null إن لا حجز قائم
            'my_booking' => $this->when($this->viewer !== null, fn () => $booking ? [
                'id' => $booking->id,
                'status' => $booking->status,
                'hold_expires_at' => $booking->hold_expires_at?->toIso8601String(),
                'requested_at' => $this->viewer['requested_at']?->toIso8601String(),
                'sessions_remaining' => $booking->sessions_remaining,
            ] : null),
            'trial_used' => $this->when($this->viewer !== null, fn () => $this->viewer['trial_used']),
        ];
    }
}
