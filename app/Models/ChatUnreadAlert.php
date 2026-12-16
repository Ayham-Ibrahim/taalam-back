<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * تنبيه إدارة واحد عن رسائل طالب لم يقرأها المعلم/الداعم — راجع ChatUnreadMonitorService.
 * resolved_at فارغ = ما زالت الرسائل غير مقروءة.
 */
class ChatUnreadAlert extends Model
{
    public const RESOLUTION_READ = 'read';

    public const RESOLUTION_BLOCKED = 'blocked';

    protected $fillable = [
        'conversation_id',
        'student_user_id',
        'provider_user_id',
        'unread_since',
        'unread_count',
        'reminder_sent_at',
        'resolved_at',
        'resolution',
    ];

    protected function casts(): array
    {
        return [
            'unread_since' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function studentUser()
    {
        return $this->belongsTo(User::class, 'student_user_id')->withTrashed();
    }

    public function providerUser()
    {
        return $this->belongsTo(User::class, 'provider_user_id')->withTrashed();
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('resolved_at');
    }
}
