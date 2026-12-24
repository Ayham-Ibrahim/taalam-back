<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    protected $fillable = [
        'user_id',
        'whatsapp_broadcast_id',
        'event',
        'channel',
        'subject',
        'status',
        'sent_at',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function whatsappBroadcast()
    {
        return $this->belongsTo(WhatsAppBroadcast::class);
    }
}
