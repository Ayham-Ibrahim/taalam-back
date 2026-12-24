<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * متابعة تجديد اشتراك منتهٍ واحد (آخر حلقة مدفوعة في سلسلته) — راجع SubscriptionRenewalService.
 * follow_up_status يضبطه الأدمن من صفحة "لم يجدّدوا"، عدا renewed فيُضبط تلقائياً عند أول حجز جديد.
 */
class SubscriptionRenewal extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_CONTACTED = 'contacted';

    public const STATUS_WILL_RENEW = 'will_renew';

    public const STATUS_NOT_INTERESTED = 'not_interested';

    public const STATUS_RENEWED = 'renewed';

    /** الحالات التي يضبطها الأدمن يدوياً — renewed تلقائية فقط */
    public const MANUAL_STATUSES = [self::STATUS_NEW, self::STATUS_CONTACTED, self::STATUS_WILL_RENEW, self::STATUS_NOT_INTERESTED];

    public const AFTER_LAST_SESSION = 'last_session';

    public const AFTER_ENDED = 'ended';

    public const AFTER_REMINDER = 'reminder';

    public const AFTER_ADMIN_ALERT = 'admin_alert';

    protected $fillable = [
        'booking_id',
        'student_id',
        'teacher_id',
        'package_id',
        'ended_at',
        'watch_from',
        'reminder_sent_at',
        'admin_alerted_at',
        'follow_up_status',
        'note',
        'followed_up_by',
        'followed_up_at',
        'renewed_booking_id',
        'renewed_at',
        'renewed_after',
    ];

    protected function casts(): array
    {
        return [
            'ended_at' => 'datetime',
            'watch_from' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'admin_alerted_at' => 'datetime',
            'followed_up_at' => 'datetime',
            'renewed_at' => 'datetime',
        ];
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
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
        return $this->belongsTo(Package::class)->withTrashed();
    }

    public function renewedBooking()
    {
        return $this->belongsTo(Booking::class, 'renewed_booking_id');
    }

    public function followedUpBy()
    {
        return $this->belongsTo(User::class, 'followed_up_by');
    }

    /** ما زالت المتابعة قائمة: لم يجدد، ولم يقرر الأدمن أنه لا يرغب */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNotIn('follow_up_status', [self::STATUS_RENEWED, self::STATUS_NOT_INTERESTED]);
    }
}
