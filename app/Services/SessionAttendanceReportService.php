<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\SessionAttendanceReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * تقرير BBB بعد انتهاء الاجتماع (meta_analytics-callback-url): دخول وخروج كل مشارك — يُحفظ كما وصل.
 */
class SessionAttendanceReportService
{
    /** يحفظ التقرير لجلسته (meeting_id = bbb_meeting_id) — null لتقرير لا يخص أي جلسة أو ناقص */
    public function store(array $payload): ?SessionAttendanceReport
    {
        $session = filled($payload['meeting_id'] ?? null)
            ? ClassSession::where('bbb_meeting_id', $payload['meeting_id'])->first()
            : null;
        $internalId = $payload['internal_meeting_id'] ?? null;
        $start = $this->time($payload['data']['start'] ?? null);
        $finish = $this->time($payload['data']['finish'] ?? null);

        if (! $session || ! filled($internalId) || ! $start || ! $finish) {
            Log::warning('bbb.analytics_callback_ignored', ['meeting_id' => $payload['meeting_id'] ?? null]);

            return null;
        }

        return SessionAttendanceReport::updateOrCreate(
            ['internal_meeting_id' => $internalId],
            ['class_session_id' => $session->id, 'started_at' => $start, 'finished_at' => $finish, 'payload' => $payload],
        );
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
