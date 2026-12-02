<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** تقرير BBB لاجتماع منتهٍ كما وصل — راجع SessionAttendanceReportService */
class SessionAttendanceReport extends Model
{
    protected $fillable = [
        'class_session_id',
        'internal_meeting_id',
        'started_at',
        'finished_at',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function session()
    {
        return $this->belongsTo(ClassSession::class, 'class_session_id');
    }
}
