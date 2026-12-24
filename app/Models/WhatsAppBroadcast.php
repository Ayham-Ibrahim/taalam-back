<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppBroadcast extends Model
{
    protected $table = 'whatsapp_broadcasts';

    protected $fillable = [
        'created_by',
        'template',
        'language',
        'parameters',
        'filters',
        'status',
        'recipients_count',
        'skipped_count',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'filters' => 'array',
        ];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function logs()
    {
        return $this->hasMany(NotificationLog::class, 'whatsapp_broadcast_id');
    }
}
