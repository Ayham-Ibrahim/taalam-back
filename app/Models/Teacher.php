<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Teacher extends Model
{
    use SoftDeletes;

    /** لا يكتمل التسجيل بدونها — إثبات هوية، شهادة أكاديمية، وشهادة/إثبات خبرة */
    public const REQUIRED_DOCUMENT_TYPES = ['identity', 'academic', 'experience'];

    /** حد تعسفي معقول يمنع نمواً غير محدود لقائمة الفيديوهات — سهل التعديل لاحقاً إن لزم */
    public const MAX_VIDEOS = 6;

    /** نفس منطق MAX_VIDEOS تماماً — يمنع قائمة أسئلة شائعة غير منتهية */
    public const MAX_FAQS = 10;

    /** نفس المنطق أيضاً — سجل خبرات سابقة يديره المعلم بنفسه (عنوان + فترة نصية) */
    public const MAX_EXPERIENCES = 10;

    /** الترتيب الهرمي المعروض دائماً لمؤهلات المعلم، بغض النظر عن ترتيب اختيارها */
    public const QUALIFICATION_ORDER = ['diploma', 'bachelor', 'master', 'phd', 'professional_cert'];

    /** حدّ معقول لعدد نوافذ التوفّر الأسبوعية (3 نوافذ × 7 أيام) */
    public const MAX_AVAILABILITY_TIMES = 21;

    protected $fillable = [
        'user_id',
        'teacher_type',
        'qualifications',
        'experience_years',
        'bio',
        'teaching_philosophy_quote',
        'teaching_philosophy_text',
        'thank_you_message',
        'intro_video_path',
        'intro_video_seconds',
        'intro_youtube_id',
        'display_name_en',
        'logo_path',
        'commercial_register',
        'website',
        'address',
        'city',
        'country_id',
        'age_groups',
        'teaching_methods',
        'teaching_mode',
        'exam_prep',
        'grades',
        'timezone',
        'max_daily_sessions',
        'status',
        'verified_at',
        'verified_by',
        'rejection_reason',
        'suspension_reason',
        'no_show_count',
        'ranking_score',
    ];

    protected static function booted(): void
    {
        // يُولَّد مرة واحدة عند الإنشاء ولا يتغيّر بتعديل الاسم — كي لا تنكسر الروابط المنشورة
        static::creating(function (Teacher $teacher) {
            if (! $teacher->slug) {
                $user = User::find($teacher->user_id);
                $teacher->slug = static::generateSlug($teacher->display_name_en ?: $user?->name);
            }
        });

        // يضمن إنو ترتيب عرض المؤهلات ثابت دائماً (دبلوم ← بكالوريوس ← ماجستير ← دكتوراه
        // ← شهادة مهنية) بغض النظر عن ترتيب اختيارها بالفورم — بلا تكرار لنفس القيمة.
        static::saving(function (Teacher $teacher) {
            if ($teacher->isDirty('qualifications') && is_array($teacher->qualifications)) {
                $order = self::QUALIFICATION_ORDER;
                $teacher->qualifications = collect($teacher->qualifications)
                    ->unique()
                    ->sortBy(fn ($q) => array_search($q, $order) === false ? count($order) : array_search($q, $order))
                    ->values()
                    ->all();
            }
        });
    }

    /**
     * slug فريد من الاسم (يُحوَّل العربي لحروف لاتينية)، مع -2، -3... عند التكرار.
     * لا يكون رقماً خالصاً أبداً كي لا يلتبس بالمعرّف في resolveRouteBinding.
     */
    public static function generateSlug(?string $name): string
    {
        $base = Str::limit(Str::slug((string) $name), 50, '');
        $base = trim($base, '-');
        // كلمات تتعارض مع مسارات ثابتة مثل GET teachers/search و teachers/export في routes/api.php
        $reserved = ['search', 'export', 'import', 'create-account', 'accept-invitation'];
        if ($base === '' || ctype_digit($base) || in_array($base, $reserved, true)) {
            $base = 'teacher'.($base !== '' ? '-'.$base : '');
        }

        $slug = $base;
        for ($i = 2; static::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /** المسارات تقبل الـ slug (الروابط العامة) أو المعرّف الرقمي (لوحات التحكم والروابط القديمة) */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field !== null) {
            return parent::resolveRouteBinding($value, $field);
        }

        return ctype_digit((string) $value)
            ? $this->whereKey($value)->first()
            : $this->where('slug', $value)->first();
    }

    protected function casts(): array
    {
        return [
            'qualifications' => 'array',
            'age_groups' => 'array',
            'teaching_methods' => 'array',
            'exam_prep' => 'array',
            'grades' => 'array',
            'verified_at' => 'datetime',
            'rating_avg' => 'decimal:2',
            'completion_rate' => 'decimal:2',
            'profile_completeness' => 'decimal:2',
            'ranking_score' => 'decimal:2',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function country()
    {
        return $this->belongsTo(Country::class);
    }

    public function subjects()
    {
        return $this->belongsToMany(Subject::class, 'teacher_subject');
    }

    public function curricula()
    {
        return $this->belongsToMany(Curriculum::class, 'teacher_curriculum');
    }

    public function languages()
    {
        return $this->belongsToMany(Language::class, 'teacher_language');
    }

    /** تخصصات المعلم الجامعي — يُفلتَر بها في البحث عند اختيار "تعليم جامعي" */
    public function majors()
    {
        return $this->belongsToMany(Major::class, 'teacher_major');
    }

    public function verificationDocuments()
    {
        return $this->hasMany(VerificationDocument::class);
    }

    public function videos()
    {
        return $this->hasMany(TeacherVideo::class)->orderBy('sort_order');
    }

    public function faqs()
    {
        return $this->hasMany(TeacherFaq::class)->orderBy('sort_order');
    }

    public function experiences()
    {
        return $this->hasMany(TeacherExperience::class)->orderBy('sort_order');
    }

    public function availabilityTimes()
    {
        return $this->hasMany(TeacherAvailabilityTime::class)
            ->orderBy('day_of_week')
            ->orderBy('start_time');
    }

    public function badgeAwards()
    {
        return $this->hasMany(BadgeAward::class);
    }

    /** الشارات الفعّالة حالياً فقط (غير ملغاة) — هذا ما يُعرَض علناً بملف المعلم. */
    public function activeBadgeAwards()
    {
        return $this->badgeAwards()->whereNull('revoked_at')->with('badge')->orderBy('granted_at');
    }

    public function packages()
    {
        return $this->hasMany(Package::class);
    }

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function classSessions()
    {
        return $this->hasMany(ClassSession::class);
    }

    public function availabilitySlots()
    {
        return $this->hasMany(AvailabilitySlot::class);
    }

    public function blackouts()
    {
        return $this->hasMany(TeacherBlackout::class);
    }

    public function payouts()
    {
        return $this->hasMany(Payout::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    /** ملف الداعم المرتبط (مدرس جامعي يقدّم باقات دعم أكاديمي) — انظر AcademicSupporter::teacher */
    public function academicSupporter()
    {
        return $this->hasOne(AcademicSupporter::class);
    }

    public function isTrainingCenter(): bool
    {
        return $this->teacher_type === 'training_center';
    }

    /**
     * من يحق له إنشاء دورات تدريبية: المركز التدريبي (دورات فقط)، والمدرس الجامعي حصراً
     * (دورات إضافة إلى باقاته). مدرس المدارس لا. نفس القاعدة مفروضة بالـ trigger
     * trg_courses_teacher_type بقاعدة البيانات.
     */
    public const COURSE_PROVIDER_TYPES = ['training_center', 'university'];

    public function canOfferCourses(): bool
    {
        return in_array($this->teacher_type, self::COURSE_PROVIDER_TYPES, true);
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }
}
