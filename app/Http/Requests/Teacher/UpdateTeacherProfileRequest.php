<?php

namespace App\Http\Requests\Teacher;

use App\Rules\PhoneUnchangedWhenLoginByPhone;
use App\Rules\UniquePhone;
use App\Rules\ValidYoutubeVideo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeacherProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('teacher'));
    }

    /** يطبّع أي صيغة رابط يوتيوب مقبولة إلى معرّف الفيديو النظيف قبل التحقق — فيُخزَّن دائماً نظيفاً لا كرابط خام */
    protected function prepareForValidation(): void
    {
        if ($this->filled('intro_youtube_id')) {
            $extracted = ValidYoutubeVideo::extractId($this->input('intro_youtube_id'));
            if ($extracted !== null) {
                $this->merge(['intro_youtube_id' => $extracted]);
            }
        }
    }

    public function rules(): array
    {
        // نوع المعلم الجديد إن كان الأدمن يبدّله ضمن نفس الطلب (قبل أن يُحفَظ) — وإلا
        // النوع الحالي كما هو. يحسم أي الحقول (اسم المركز بالإنجليزية/السجل التجاري)
        // إلزامية الآن، لا نوع المعلم القديم قبل التبديل.
        $targetType = $this->input('teacher_type') ?? $this->route('teacher')?->teacher_type;
        $isTrainingCenter = $targetType === 'training_center';

        return [
            'name' => ['nullable', 'string', 'max:150'],
            // أرقام فقط (٧–٢٤ خانة) مع بادئة + اختيارية للرقم الدولي — نفس نمط UpdateMyProfileRequest؛ UniquePhone يقارن الصيغة الموحّدة.
            // متى كان الرقم وسيلة الدخول لا يغيّره المعلم من هنا — فقط برمز واتساب (me/phone)؛ الأدمن يتجاوز القفل أدناه
            'phone' => [
                'nullable', 'string', 'max:25', 'regex:/^\+?[0-9]{7,24}$/',
                new UniquePhone($this->route('teacher')->user_id),
                new PhoneUnchangedWhenLoginByPhone($this->route('teacher')->user),
            ],
            'bio' => ['nullable', 'string', 'max:500'],
            'teaching_philosophy_quote' => ['nullable', 'string', 'max:200'],
            'teaching_philosophy_text' => ['nullable', 'string', 'max:600'],
            'thank_you_message' => ['nullable', 'string', 'max:600'],
            'intro_youtube_id' => ['nullable', new ValidYoutubeVideo],
            'qualifications' => ['nullable', 'array', 'max:5'],
            'qualifications.*' => [Rule::in(['bachelor', 'master', 'phd', 'professional_cert', 'diploma'])],
            'experience_years' => ['nullable', Rule::in(['under_1', '1_3', '3_5', 'over_5'])],
            'age_groups' => ['nullable', 'array', 'max:20'],
            'age_groups.*' => ['string', 'max:50'],
            'teaching_methods' => ['nullable', 'array', 'max:20'],
            'teaching_methods.*' => ['string', 'max:50'],
            // بلا قيمة = اونلاين افتراضياً بالعرض العام (راجع PublicTeacherResource)
            'teaching_mode' => ['nullable', Rule::in(['online', 'onsite', 'both'])],
            'exam_prep' => ['nullable', 'array', 'max:20'],
            'exam_prep.*' => ['string', 'max:50'],
            'max_daily_sessions' => ['nullable', 'integer', 'min:1', 'max:24'],

            // أحرف فقط (بلا أرقام) — نفس قاعدة حقول الاسم الأخرى، على مستوى
            // الباك اند أيضاً لا الفرونت إند فقط.
            'display_name_en' => [
                $isTrainingCenter ? 'required' : 'nullable', 'string', 'max:180',
                'regex:/^[\p{L}\p{M}]+(?:[\s\'-][\p{L}\p{M}]+)*$/u',
            ],
            'commercial_register' => [$isTrainingCenter ? 'required' : 'nullable', 'string', 'max:60'],
            'website' => ['nullable', 'string', 'url', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:80'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],

            'subject_ids' => ['nullable', 'array', 'max:30'],
            'subject_ids.*' => ['integer', 'exists:subjects,id'],
            'curriculum_ids' => ['nullable', 'array', 'max:20'],
            'curriculum_ids.*' => ['integer', 'exists:curricula,id'],
            'language_ids' => ['nullable', 'array', 'max:20'],
            'language_ids.*' => ['integer', 'exists:languages,id'],
            'major_ids' => ['nullable', 'array', 'max:20'],
            'major_ids.*' => ['integer', 'exists:majors,id'],
            // الصفوف التي يدرّسها المعلم المدرسي (1-12) — تُمسح لغيره (TeacherService::updateProfile)
            'grades' => ['nullable', 'array', 'max:12'],
            'grades.*' => ['integer', 'distinct', 'min:1', 'max:12'],

            // تبديل نوع المعلم (مدرسي/جامعي/مركز تدريب) وتعديل البريد الإلكتروني للأدمن
            // حصراً — غير ظاهرين إطلاقاً بخريطة $this->validated() لغير الأدمن، فلا يملك
            // المعلم طريقاً لتبديل نوعه أو بريده بنفسه عبر نفس هذا المسار المشترك.
            ...($this->user()->isAdmin() ? [
                'teacher_type' => ['sometimes', Rule::in(['school', 'university', 'training_center'])],
                'email' => [
                    'sometimes', 'string', 'email', 'max:150',
                    Rule::unique('users', 'email')->ignore($this->route('teacher')->user_id),
                ],
                // الرقم وسيلة دخول المعلم متى فُعّل الدخول بالهاتف — تصحيحه للأدمن (UniquePhone يقارن الصيغة الموحّدة)
                'phone' => ['sometimes', 'nullable', 'string', 'max:25', 'regex:/^\+?\d{7,24}$/', new UniquePhone($this->route('teacher')->user_id)],
            ] : [
                // استثناء وحيد: معلم سجّل برقمه بلا بريد يضيفه اختيارياً لتصله الإشعارات — تغيير بريد قائم للأدمن فقط
                'email' => $this->route('teacher')->user?->email === null
                    ? ['nullable', 'string', 'email', 'max:150', 'unique:users,email']
                    : ['exclude'],
            ]),
        ];
    }

    public function messages(): array
    {
        return [
            'email.email' => 'صيغة البريد الإلكتروني غير صحيحة.',
            'email.max' => 'البريد الإلكتروني يجب ألا يتجاوز 150 حرفاً.',
            'email.unique' => 'هذا البريد الإلكتروني مستخدم في حساب آخر — أدخل بريداً غيره أو اترك الحقل فارغاً.',
            'phone.regex' => 'رقم الهاتف يجب أن يحتوي أرقامًا فقط (من 7 إلى 24 رقمًا)، ويمكن أن يبدأ بعلامة + للرقم الدولي.',
            'display_name_en.required' => 'اسم المركز بالإنجليزية مطلوب للمركز التدريبي.',
            'display_name_en.regex' => 'اسم المركز بالإنجليزية يجب أن يحتوي حروفاً فقط.',
            'display_name_en.max' => 'اسم المركز بالإنجليزية يجب ألا يتجاوز 180 حرفاً.',
            'commercial_register.required' => 'السجل التجاري مطلوب للمركز التدريبي.',
            'commercial_register.max' => 'السجل التجاري يجب ألا يتجاوز 60 حرفاً.',
        ];
    }
}
