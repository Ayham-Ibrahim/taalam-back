<?php

namespace App\Jobs;

use App\Models\ClassSession;
use App\Services\BigBlueButtonService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * يُنهي اجتماع الموعد القديم لجلسة نُقل موعدها (RescheduleService::endOldMeetingAfterCommit) — في
 * الخلفية كي لا ينتظر من قبِل النقل رد BBB — مهما قرب الموعد الجديد. لا يُنهي اجتماعاً أُعيد
 * إنشاؤه بعد النقل (نفس meetingID): ذاك اجتماع الموعد الجديد، وقد يكون الطرفان دخلاه.
 */
class EndBbbMeetingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly int $classSessionId,
        public readonly string $movedAt,
    ) {}

    public function handle(BigBlueButtonService $bbb): void
    {
        $session = ClassSession::find($this->classSessionId);

        if (! $session?->bbb_meeting_id || ! $session->bbb_moderator_pw) {
            return;
        }

        $createdAt = $bbb->meetingCreatedAt($session->bbb_meeting_id);

        if ($createdAt && $createdAt->gte(Carbon::parse($this->movedAt))) {
            return;
        }

        if (! $bbb->endMeeting($session->bbb_meeting_id, $session->bbb_moderator_pw)) {
            $this->release(30);
        }
    }
}
