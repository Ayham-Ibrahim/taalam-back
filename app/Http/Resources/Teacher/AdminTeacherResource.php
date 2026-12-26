<?php

namespace App\Http\Resources\Teacher;

use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * شكل موحّد لمعلم/مركز من منظور الأدمن (قائمة المعلمين + صفحة التفاصيل).
 * status الحقيقي في القاعدة به 5 حالات؛ الواجهة الأمامية مبنية على 4 فقط
 * (pending/verified/rejected/suspended) لذا active_unverified وpending_verification
 * تُدمَجان معاً كـ"pending" — كلتاهما تعني "لم يوثَّق بعد".
 */
class AdminTeacherResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->user?->name,
            'avatar' => $this->user?->avatar_path,
            'email' => $this->user?->email,
            'phone' => $this->user?->phone,
            'type' => $this->teacher_type,
            // ملف الداعم المرتبط (مدرس جامعي فُعّلت له باقات الدعم الأكاديمي) — null إن لم تُفعَّل
            'academicSupporterId' => $this->whenLoaded('academicSupporter', fn () => $this->academicSupporter?->id),
            'status' => $this->displayStatus(),
            'rawStatus' => $this->status,
            'canApprove' => $this->canApprove(),
            'approvalBlockedReason' => $this->approvalBlockedReason(),
            'ratingAvg' => (float) $this->rating_avg,
            'reviewsCount' => $this->reviews_count,
            'city' => $this->city,
            'country' => $this->whenLoaded('country', fn () => $this->country ? [
                'id' => $this->country->id,
                'name_ar' => $this->country->name_ar,
                'code' => $this->country->code,
            ] : null),
            'address' => $this->address,
            'website' => $this->website,
            'bio' => $this->bio,
            'teachingPhilosophyQuote' => $this->teaching_philosophy_quote,
            'teachingPhilosophyText' => $this->teaching_philosophy_text,
            'thankYouMessage' => $this->thank_you_message,
            'qualifications' => $this->qualifications,
            'experienceYears' => $this->experience_years,
            'ageGroups' => $this->age_groups,
            'teachingMethods' => $this->teaching_methods,
            'teachingMode' => $this->teaching_mode,
            'examPrep' => $this->exam_prep,
            'displayNameEn' => $this->display_name_en,
            'commercialRegister' => $this->commercial_register,
            'introYoutubeId' => $this->intro_youtube_id,
            'videos' => $this->whenLoaded('videos', fn () => $this->videos->map(fn ($v) => [
                'id' => $v->id, 'youtubeId' => $v->youtube_id, 'title' => $v->title,
            ])),
            'faqs' => $this->whenLoaded('faqs', fn () => $this->faqs->map(fn ($f) => [
                'id' => $f->id, 'question' => $f->question, 'answer' => $f->answer,
            ])),
            'experiences' => $this->whenLoaded('experiences', fn () => $this->experiences->map(fn ($e) => [
                'id' => $e->id, 'kind' => $e->kind, 'title' => $e->title, 'company' => $e->company,
                'period' => $e->period, 'location' => $e->location, 'description' => $e->description,
            ])),
            'subjects' => $this->whenLoaded('subjects', fn () => $this->subjects->map(fn ($s) => ['id' => $s->id, 'name' => $s->name_ar])),
            'curricula' => $this->whenLoaded('curricula', fn () => $this->curricula->map(fn ($c) => ['id' => $c->id, 'name' => $c->name_ar])),
            'languages' => $this->whenLoaded('languages', fn () => $this->languages->map(fn ($l) => ['id' => $l->id, 'name' => $l->name_ar])),
            'majors' => $this->whenLoaded('majors', fn () => $this->majors->map(fn ($m) => ['id' => $m->id, 'name' => $m->name_ar])),
            'grades' => $this->grades ?? [],
            'submittedAt' => optional($this->created_at)->toDateString(),
            'verifiedAt' => optional($this->verified_at)->toDateString(),
            'rejectionReason' => $this->rejection_reason,
            'suspensionReason' => null,
        ];
    }

    private function displayStatus(): string
    {
        return match ($this->status) {
            'active_unverified', 'pending_verification' => 'pending',
            default => $this->status,
        };
    }

    private function canApprove(): bool
    {
        if ($this->status !== 'pending_verification') {
            return false;
        }

        // null = العلاقة غير محمَّلة هنا (قائمة الأدمن العامة لا تحمّلها تجنباً
        // لـN+1) فلا نستطيع الحكم مسبقاً؛ الباك اند يمنع الاعتماد فعلياً بصرف
        // النظر عند الاستدعاء الفعلي — لا خطر أمني من ترك الزر ظاهراً هنا.
        return $this->allRequiredDocumentsApproved() !== false;
    }

    private function approvalBlockedReason(): ?string
    {
        if ($this->status === 'active_unverified') {
            return 'لم يُكمل المعلم ملفه الشخصي أو يرسل طلب التوثيق بعد، لذلك لا يمكن اعتماده الآن.';
        }

        if ($this->status === 'rejected') {
            return 'لا يمكن اعتماد الطلب المرفوض مباشرة. يجب أن يُحدّث المعلم ملفه ثم يعيد إرسال طلب التوثيق أولاً.';
        }

        if ($this->status === 'pending_verification' && $this->allRequiredDocumentsApproved() === false) {
            return 'لا يمكن اعتماد المعلم قبل الموافقة على جميع الوثائق الثبوتية المطلوبة.';
        }

        return null;
    }

    /**
     * true = كل الوثائق المطلوبة (Teacher::REQUIRED_DOCUMENT_TYPES) مُعتمَدة
     * فعلياً (بآخر وثيقة من كل نوع فقط — قد يرفع المعلم أكثر من مرة لنفس
     * النوع بعد رفض سابق)، false = ناقصة، null = العلاقة غير محمَّلة أصلاً.
     */
    private function allRequiredDocumentsApproved(): ?bool
    {
        if (! $this->relationLoaded('verificationDocuments')) {
            return null;
        }

        $latestPerType = $this->verificationDocuments
            ->whereIn('type', Teacher::REQUIRED_DOCUMENT_TYPES)
            ->sortByDesc('id')
            ->unique('type');

        $approvedTypes = $latestPerType->where('status', 'approved')->pluck('type')->all();

        return empty(array_diff(Teacher::REQUIRED_DOCUMENT_TYPES, $approvedTypes));
    }
}
