<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Package extends Model
{
    use SoftDeletes;

    /**
     * يعكس افتراضي عمود currency في قاعدة البيانات — بدونها يبقى null في الذاكرة
     * مباشرة بعد create() (Eloquent لا يُعيد قراءة القيم الافتراضية من الخادم)،
     * ما يكسر أي كود يقرأ $model->currency في نفس الطلب (كخدمات الحجز).
     */
    protected $attributes = [
        'currency' => 'AED',
        'session_duration_min' => 60,
        'audience' => self::AUDIENCE_PUBLIC,
    ];

    public const AUDIENCE_PUBLIC = 'public';

    /** باقة حملة مخفضة: ينشئها الأدمن، تظهر لحسابات الحملة فقط، ومبلغها كله للمنصة */
    public const AUDIENCE_CAMPAIGN = 'campaign';

    protected $fillable = [
        'teacher_id',
        'schedule_timezone',
        'title',
        'description',
        'subject_id',
        'session_format',
        'is_flexible',
        'is_trial',
        'audience',
        'capacity',
        'enrolled_count',
        'sessions_count',
        'max_sessions',
        'session_duration_min',
        'validity_days',
        'teacher_price',
        'platform_margin_percent',
        'student_price',
        'platform_revenue',
        'pending_teacher_price',
        'price_change_requested_at',
        'price_change_rejection_reason',
        'currency',
        'discount_percent',
        'grades',
        'status',
        'is_featured',
        'teacher_deleted_at',
        'submitted_at',
        'approved_at',
        'approved_by',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'is_trial' => 'boolean',
            'is_flexible' => 'boolean',
            'is_featured' => 'boolean',
            'max_sessions' => 'integer',
            'teacher_price' => 'decimal:2',
            'platform_margin_percent' => 'decimal:2',
            'student_price' => 'decimal:2',
            'platform_revenue' => 'decimal:2',
            'pending_teacher_price' => 'decimal:2',
            'price_change_requested_at' => 'datetime',
            'teacher_deleted_at' => 'datetime',
            'discount_percent' => 'decimal:2',
            'grades' => 'array',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function curricula()
    {
        return $this->belongsToMany(Curriculum::class, 'package_curriculum');
    }

    public function stages()
    {
        return $this->belongsToMany(Stage::class, 'package_stage');
    }

    public function schedules()
    {
        return $this->hasMany(PackageSchedule::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function coupons()
    {
        return $this->hasMany(Coupon::class);
    }

    public function isIndividual(): bool
    {
        return $this->session_format === 'individual';
    }

    /** باقة حرة: الطالب يختار عدد جلساته بين sessions_count (الأدنى) وmax_sessions (الأعلى) */
    public function isFlexible(): bool
    {
        return $this->is_flexible && $this->isIndividual();
    }

    public function allowsSessionsCount(int $count): bool
    {
        return $this->isFlexible()
            ? $count >= $this->sessions_count && $count <= $this->max_sessions
            : $count === $this->sessions_count;
    }

    public function isCampaign(): bool
    {
        return $this->audience === self::AUDIENCE_CAMPAIGN;
    }

    /** سعر جديد طلبه المعلم لباقة معتمدة ولم يبتّ فيه الأدمن بعد */
    public function hasPendingPriceChange(): bool
    {
        return $this->pending_teacher_price !== null;
    }
    /** الباقات المعروضة للجميع — كل عرض عام (بحث، ملف المعلم، الإحصائيات) يمر عبرها */
    public function scopePublicAudience(Builder $query): Builder
    {
        return $query->where('packages.audience', self::AUDIENCE_PUBLIC);
    }

    public function scopeCampaignAudience(Builder $query): Builder
    {
        return $query->where('packages.audience', self::AUDIENCE_CAMPAIGN);
    }

    /** العامة للجميع، وباقات الحملة فقط لمن جاء من حملة (يبقى حقه بعد تحويل حسابه) */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user?->isFromCampaign()) {
            return $query;
        }

        return $query->publicAudience();
    }

    /**
     * الباقة الجماعية جدولها تواريخ ثابتة اختارها المعلم — بعد مرور آخرها لم يبقَ
     * فيها موعد جلسة قابل للانضمام (كل جلساتها في الماضي)، فهي "منتهية" فعلياً حتى
     * لو بقيت status='active'. الفردية لا جدول تواريخ لها (الطالب يختار مواعيد
     * مستقبلية لاحقاً) فلا تنتهي بهذا المعنى.
     *
     * لا يوجد حالياً أي إجراء فعلي في المنصة يُلغي جلسة واحدة بمعزل عن الحجز
     * كاملاً (status='cancelled' على class_sessions قيمة موجودة في المخطط
     * بلا أي كود يكتبها) — لكن إن حدث ذلك (تعديل يدوي، أو ميزة مستقبلية)، كانت
     * package_schedules (تاريخ الجدول فقط) منفصلة تماماً عن class_sessions
     * الفعلية المتولّدة منها، فتبقى الباقة الجماعية "متاحة للحجز" ظاهرياً رغم
     * أن جلستها الوحيدة الفعلية ملغاة — فينضم طالب جديد إليها فعلياً (راجع
     * BookingService::sessionsFor الذي يُعيد استخدام الجلسات المولَّدة سابقاً
     * دون أي فلترة على status). الفحص هنا يغلق هذه الفجوة: إن كانت الجلسات
     * الفعلية قد تولَّدت مسبقاً لهذه الباقة (حجز سابق)، يجب أن تبقى واحدة على
     * الأقل غير ملغاة.
     */
    public function isBookable(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if ($this->isIndividual()) {
            return true;
        }

        $hasFutureSchedule = $this->schedules()
            ->whereNotNull('date')
            ->whereDate('date', '>=', now()->toDateString())
            ->exists();

        if (! $hasFutureSchedule) {
            return false;
        }

        return ! $this->generatedSessionsAllCancelled();
    }

    /** نظير isBookable() على مستوى الاستعلام — لإخفاء الباقات المنتهية من قوائم الطالب والبحث. */
    public function scopeBookable(Builder $query): Builder
    {
        return $query->where('status', 'active')
            ->where(fn (Builder $q) => $q
                ->where('session_format', 'individual')
                ->orWhere(fn (Builder $group) => $group
                    ->whereHas('schedules', fn (Builder $s) => $s
                        ->whereNotNull('date')
                        ->whereDate('date', '>=', now()->toDateString())
                    )
                    ->where(fn (Builder $notAllCancelled) => $notAllCancelled
                        ->whereDoesntHave('bookings.sessions')
                        ->orWhereHas('bookings.sessions', fn (Builder $cs) => $cs->where('status', '!=', 'cancelled'))
                    )
                )
            );
    }

    private function generatedSessionsAllCancelled(): bool
    {
        $generated = $this->bookings()->whereHas('sessions');

        return $generated->exists()
            && ! $this->bookings()->whereHas('sessions', fn (Builder $q) => $q->where('status', '!=', 'cancelled'))->exists();
    }

    /**
     * نفس قيد TeacherService::assertNoLiveOrImminentSessions بالضبط — تعطيل
     * الباقة لا يُلغي حجوزاتها القائمة فعلاً، لكن منعه عند جلسة جارية الآن أو
     * جلسة ستبدأ خلال ٢٤ ساعة يعطي الأدمن فرصة ليُرتّب (إلغاء/تأجيل) قبل أن
     * يُفاجَأ طالب بباقة معطّلة أثناء جلسة وشيكة. الجلسات الأبعد لا تمنع.
     */
    public function hasLiveOrImminentSessions(): bool
    {
        return ClassSession::query()
            ->whereHas('booking', fn (Builder $q) => $q->where('package_id', $this->id))
            ->whereIn('status', ['scheduled', 'active'])
            ->where('scheduled_at', '<=', now()->addDay())
            ->get(['id', 'scheduled_at', 'duration_min'])
            ->contains(fn (ClassSession $session) => $session->scheduled_at
                ->copy()
                ->addMinutes($session->duration_min)
                ->isAfter(now()));
    }
}
