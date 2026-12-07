<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class RescheduleRequest extends Model
{
    /** نقل موعد جلسة قادمة */
    public const TYPE_RESCHEDULE = 'reschedule';

    /** موعد جلسة تعويضية لجلسة فائتة غاب عنها المعلم — الموافقة تُنشئ التعويضية */
    public const TYPE_MAKEUP = 'makeup';

    protected $fillable = [
        'class_session_id',
        'booking_id',
        'type',
        'requested_by',
        'requester_role',
        'current_scheduled_at',
        'proposed_scheduled_at',
        'admin_alternative_at',
        'within_free_window',
        'hours_before_session',
        'reason',
        'status',
        'counterparty_response',
        'counterparty_deadline',
        'counterparty_responded_at',
        'reviewed_by',
        'reviewed_at',
        'admin_notes',
        'rejection_reason',
        'sla_due_at',
        'escalated',
    ];

    protected function casts(): array
    {
        return [
            'current_scheduled_at' => 'datetime',
            'proposed_scheduled_at' => 'datetime',
            'admin_alternative_at' => 'datetime',
            'within_free_window' => 'boolean',
            'counterparty_deadline' => 'datetime',
            'counterparty_responded_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'sla_due_at' => 'datetime',
            'escalated' => 'boolean',
        ];
    }

    public function isMakeup(): bool
    {
        return $this->type === self::TYPE_MAKEUP;
    }

    /**
     * هل يستطيع الطرف الآخر الرد (قبول/رفض) الآن ما دام الأدمن لم يحسم الطلب. نقل الموعد: حتى
     * نهاية الجلسة المراد نقلها — حتى أثناءها إن اتفق الطرفان على التأجيل — سواء ضمن مهلته أو
     * بعد تصعيد انقضائها للأدمن (timeout). التعويضية: ضمن مهلته، أو بعد انقضائها حتى موعدها
     * المقترح. يوازي scopeAwaitingCounterpartyResponse حرفياً.
     */
    public function awaitsCounterpartyResponse(): bool
    {
        if ($this->status !== 'pending') {
            return false;
        }

        if (! $this->isMakeup()) {
            return in_array($this->counterparty_response, ['pending', 'timeout'], true)
                && (bool) $this->respondUntil()?->isFuture();
        }

        if ($this->counterparty_response === 'pending') {
            return (bool) $this->counterparty_deadline?->isFuture();
        }

        return $this->counterparty_response === 'timeout' && $this->proposed_scheduled_at?->isFuture();
    }

    /**
     * آخر لحظة يستطيع فيها الطرف الآخر الرد — التعويضية: موعدها المقترح. نقل الموعد: نهاية الجلسة
     * المراد نقلها، أو الموعد المقترح إن سبقها. counterparty_deadline داخلي لتصعيد الطلب للأدمن.
     */
    public function respondUntil(): ?Carbon
    {
        if ($this->isMakeup() || ! $this->current_scheduled_at) {
            return $this->proposed_scheduled_at;
        }

        $sessionEndsAt = $this->sessionEndsAt();

        return $this->proposed_scheduled_at?->min($sessionEndsAt) ?? $sessionEndsAt;
    }

    /** نهاية الجلسة المراد نقلها (موعدها الحالي + مدتها) */
    public function sessionEndsAt(): Carbon
    {
        return $this->current_scheduled_at->clone()->addMinutes((int) $this->session?->duration_min);
    }

    public function scopeAwaitingCounterpartyResponse($query)
    {
        return $query->where('status', 'pending')->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('type', self::TYPE_RESCHEDULE)
                ->whereIn('counterparty_response', ['pending', 'timeout'])
                ->where('proposed_scheduled_at', '>', now())
                ->whereHas('session', fn ($s) => $s->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) > ?', [now()])))
            ->orWhere(fn ($q) => $q->where('type', self::TYPE_MAKEUP)->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('counterparty_response', 'pending')->where('counterparty_deadline', '>', now()))
                ->orWhere(fn ($q) => $q->where('counterparty_response', 'timeout')->where('proposed_scheduled_at', '>', now())))));
    }

    public function session()
    {
        return $this->belongsTo(ClassSession::class, 'class_session_id');
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
