<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Booking extends Model
{
    use SoftDeletes;

    protected $attributes = [
        'currency' => 'AED',
    ];

    protected $fillable = [
        'reference',
        'student_id',
        'teacher_id',
        'package_id',
        'coupon_id',
        'amount_paid',
        'teacher_amount',
        'platform_amount',
        'discount_amount',
        'margin_percent_snapshot',
        'currency',
        'sessions_total',
        'sessions_used',
        'sessions_remaining',
        'expires_at',
        'frozen_until',
        'extension_days',
        'requested_date',
        'requested_start_time',
        'requested_slots',
        'requested_timezone',
        'policy_accepted_at',
        'is_manual',
        'excluded_from_payouts',
        'created_by_admin_id',
        'manual_reason',
        'status',
        'hold_expires_at',
        'confirmed_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount_paid' => 'decimal:2',
            'teacher_amount' => 'decimal:2',
            'platform_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'margin_percent_snapshot' => 'decimal:2',
            'expires_at' => 'date',
            'frozen_until' => 'date',
            'requested_date' => 'date:Y-m-d',
            'requested_slots' => 'array',
            'policy_accepted_at' => 'datetime',
            'is_manual' => 'boolean',
            'excluded_from_payouts' => 'boolean',
            'hold_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'created_by_admin_id');
    }

    /**
     * الجلسات التي "تملكها" هذه الحجزة مباشرة (booking_id). في باقة المجموعة، هذا
     * ينطبق فقط على أول حجز أنشأ الجلسات — انضمامات لاحقة تُسجَّل عبر session_attendees
     * فقط دون أن تصبح "مالكة" لأي جلسة. استخدم attendedSessions() لعرض جلسات الطالب الفعلية.
     */
    public function sessions()
    {
        return $this->hasMany(ClassSession::class);
    }

    /** صفوف حضور هذا الحجز في الجلسات (فردي وجماعي، مالكاً أو منضماً) — طريق جلسات الطالب الفعلية */
    public function attendees()
    {
        return $this->hasMany(SessionAttendee::class);
    }

    /**
     * كل الجلسات التي يحضرها صاحب هذه الحجزة فعلياً (عبر session_attendees) — الأصحّ
     * لعرضها للطالب، بصرف النظر عمّن "يملك" سجل class_sessions.
     */
    public function attendedSessions()
    {
        return $this->belongsToMany(ClassSession::class, 'session_attendees', 'booking_id', 'class_session_id')
            ->withPivot(['attendance', 'joined_at', 'left_at', 'duration_minutes', 'deducted_from_balance']);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function rescheduleRequests()
    {
        return $this->hasMany(RescheduleRequest::class);
    }

    public function complaints()
    {
        return $this->hasMany(Complaint::class);
    }

    /**
     * مصدر الحقيقة الوحيد لسؤال "هل دُفع هذا الحجز فعلاً؟" — status وحده لا يكفي
     * (pending_payment له صف Payment بحالة pending لا paid بعد؛ confirmed/active
     * لا تُبلَغ إلا بعد أن يضبط PaymentService/webhook صف الدفع نفسه paid أولاً).
     * مستخدَمة في BookingService::delete لمنع حذف حجز تم تحصيل ثمنه فعلياً —
     * لا استرداد تلقائي في هذا النظام (راجع تعليق هجرة جدول payments).
     */
    public function hasPaidPayment(): bool
    {
        return $this->payments()->where('status', 'paid')->exists();
    }

    /**
     * "قائم لم ينتهِ" — مصدر واحد لمنع الحجز المكرر (BookingService::assertNoOpenBookingForPackage)
     * ولما تعرضه صفحة المعلم للطالب (my_booking)، كي لا يختلف المعروض عن الممنوع.
     *
     * pending_payment انقضت مهلتها ليست قائمة ولو لم يحوّلها المجدول إلى expired بعد.
     * معيار الانتهاء للمدفوع هو الوقت: انقضاء آخر جلسة (بدايتها + مدتها) بصرف النظر عن الحضور.
     */
    public function scopeOpen(Builder $query): Builder
    {
        $now = now();

        return $query
            ->whereIn('status', ['pending_teacher_confirmation', 'pending_payment', 'confirmed', 'active'])
            ->where(fn ($q) => $q->where('status', '!=', 'pending_payment')
                ->orWhereNull('hold_expires_at')
                ->orWhere('hold_expires_at', '>', $now))
            ->where(fn ($q) => $q
                // لا جلسات بعد (فردي بانتظار موافقة المعلم على الموعد) — ما زال مفتوحاً بلا شك
                ->whereDoesntHave('sessions')
                // أو له جلسة واحدة على الأقل لم تنتهِ بعد
                ->orWhereHas('sessions', fn ($s) => $s->whereRaw(
                    'DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) >= ?',
                    [$now]
                )));
    }

    /** تاريخ الحجز في صفحة الحجوزات والمدفوعات: تاريخ الدفع (التأكيد) إن وُجد، وإلا تاريخ الإنشاء */
    public const ACTIVITY_DATE_SQL = 'COALESCE(confirmed_at, created_at)';

    /** فلتر تاريخ الإنشاء — صفحات الحجوزات العامة، والحدّان شاملان */
    public function scopeCreatedBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when(filled($from), fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when(filled($to), fn ($q) => $q->whereDate('created_at', '<=', $to));
    }

    /** فلتر "التاريخ" في صفحة الحجوزات والمدفوعات وتصديرها — بـ ACTIVITY_DATE_SQL، والحدّان شاملان */
    public function scopeActivityBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when(filled($from), fn ($q) => $q->whereRaw('DATE('.self::ACTIVITY_DATE_SQL.') >= ?', [$from]))
            ->when(filled($to), fn ($q) => $q->whereRaw('DATE('.self::ACTIVITY_DATE_SQL.') <= ?', [$to]));
    }

    /**
     * يحصر الاستعلام بما يحق للمستخدم رؤيته حسب دوره — الأدمن يرى الكل، المعلم
     * حجوزات طلابه، الطالب حجوزاته فقط. مركزي كي لا يتكرر منطق الأدوار في كل Controller.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isFinance()) {
            return $query;
        }

        if ($user->isTeacher()) {
            return $query->where('teacher_id', $user->loadMissing('teacher')->teacher?->id ?? 0);
        }

        if ($user->isStudent()) {
            return $query->where('student_id', $user->loadMissing('student')->student?->id ?? 0);
        }

        return $query->whereRaw('1 = 0');
    }
}
