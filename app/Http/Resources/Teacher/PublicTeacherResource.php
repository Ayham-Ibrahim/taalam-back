<?php

namespace App\Http\Resources\Teacher;

use App\Support\CurriculumStageGrades;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ملف معلم عام لصفحة السوق — بلا وثائق توثيق أو حقول إدارية (rejection_reason،
 * verified_by، commercial_register...). يُستخدم لأي مستخدم غير الأدمن/صاحب الحساب.
 */
class PublicTeacherResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'teacher_type' => $this->teacher_type,
            'status' => $this->status,
            'display_name_en' => $this->display_name_en,
            'bio' => $this->bio,
            'teaching_philosophy_quote' => $this->teaching_philosophy_quote,
            'teaching_philosophy_text' => $this->teaching_philosophy_text,
            'thank_you_message' => $this->thank_you_message,
            // city النصي القديم لم يعد يُعرَض علناً — الدولة فقط (country_id)،
            // اختيارية من قائمة بدل نص حر (راجع migration add_country_id_to_teachers_table)
            'country' => $this->whenLoaded('country', fn () => $this->country ? [
                'id' => $this->country->id, 'name_ar' => $this->country->name_ar, 'code' => $this->country->code,
            ] : null),
            'qualifications' => $this->qualifications,
            'experience_years' => $this->experience_years,
            'age_groups' => $this->age_groups,
            'teaching_methods' => $this->teaching_methods,
            // بلا قيمة = اونلاين افتراضياً — الفرونت يطبّق هذا الديفولت عند العرض (راجع teacherService.js)
            'teaching_mode' => $this->teaching_mode,
            'exam_prep' => $this->exam_prep,
            'logo_path' => $this->logo_path,
            'intro_video_path' => $this->intro_video_path,
            'intro_video_seconds' => $this->intro_video_seconds,
            'intro_youtube_id' => $this->intro_youtube_id,
            'videos' => $this->whenLoaded('videos', fn () => $this->videos->map(fn ($v) => [
                'id' => $v->id, 'youtube_id' => $v->youtube_id, 'title' => $v->title,
            ])),
            'faqs' => $this->whenLoaded('faqs', fn () => $this->faqs->map(fn ($f) => [
                'id' => $f->id, 'question' => $f->question, 'answer' => $f->answer,
            ])),
            'experiences' => $this->whenLoaded('experiences', fn () => $this->experiences->map(fn ($e) => [
                'id' => $e->id, 'kind' => $e->kind, 'title' => $e->title, 'company' => $e->company,
                'period' => $e->period, 'location' => $e->location, 'description' => $e->description,
            ])),
            'badges' => $this->whenLoaded('activeBadgeAwards', fn () => $this->activeBadgeAwards->map(fn ($award) => [
                'award_id' => $award->id,
                'code' => $award->badge->code,
                'name_ar' => $award->badge->name_ar,
                'icon' => $award->badge->icon,
            ])),
            /**
             * أوقات التوفّر الأسبوعية معروضة للعرض فقط ("أوقات التوفر هذا الأسبوع")
             * — مجمَّعة حسب اليوم مع قائمة نوافذ start–end (H:i) لكل يوم.
             */
            'availability_times' => $this->whenLoaded('availabilityTimes', fn () => $this->availabilityTimes
                ->groupBy('day_of_week')
                ->map(fn ($rows, $day) => [
                    'day_of_week' => (int) $day,
                    'slots' => $rows->map(fn ($r) => [
                        'start' => substr((string) $r->start_time, 0, 5),
                        'end' => substr((string) $r->end_time, 0, 5),
                    ])->values(),
                ])
                ->values()),
            'user' => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'avatar_path' => $this->user->avatar_path,
                // منطقة المعلم الزمنية — لازمة لتفسير ساعات availability_times أعلاه بدقة بدل افتراض UTC
                'timezone' => $this->user->timezone,
            ],
            'subjects' => $this->whenLoaded('subjects', fn () => $this->subjects->map(fn ($s) => [
                'id' => $s->id, 'name_ar' => $s->name_ar,
            ])),
            'curricula' => $this->whenLoaded('curricula', fn () => $this->curricula->map(fn ($c) => [
                'id' => $c->id, 'name_ar' => $c->name_ar,
            ])),
            'languages' => $this->whenLoaded('languages', fn () => $this->languages->map(fn ($l) => [
                'code' => $l->code, 'name_ar' => $l->name_ar,
            ])),
            'majors' => $this->whenLoaded('majors', fn () => $this->majors->map(fn ($m) => [
                'id' => $m->id, 'name_ar' => $m->name_ar,
            ])),
            /**
             * مُشتقّة من باقاته الفعلية القابلة للحجز (صفوفها ومناهجها، راجع
             * CurriculumStageGrades::displayStagesFor)، لا من ملفه الشخصي مباشرة — لا يملك المعلم حقل
             * "مرحلة/صف" خاصاً به، فهذه تلخيص لما يُدرّسه فعلياً حالياً.
             */
            'stages' => $this->whenLoaded('packages', fn () => $this->packages
                ->flatMap(fn ($p) => CurriculumStageGrades::displayStagesFor($p))
                ->unique('id')
                ->values()
                ->map(fn ($s) => ['id' => $s->id, 'name_ar' => $s->name_ar])),
            /**
             * كل منهج من مناهج ملفه الشخصي مع مراحله الخاصة فيه تحديداً — محسوبة
             * طازة من صفوف باقاته (grades) يلي مرتبطة بهاد المنهج بالذات، لا من
             * "stages" أعلاه (يلي مجمَّعة عبر كل مناهجه مع بعض وبتخلط مرحلة منهج
             * بتاني). لعرض "المنهج: مراحله" ببطاقة تفاصيل المعلم العامة.
             */
            'curriculum_stages' => CurriculumStageGrades::forTeacher($this->resource),
            'grades' => $this->whenLoaded('packages', fn () => $this->packages
                ->flatMap(fn ($p) => $p->grades ?? [])
                ->unique()
                ->sort()
                ->values()),
            'stats' => $this->stats,
        ];
    }
}
