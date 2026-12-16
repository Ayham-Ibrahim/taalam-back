<?php

namespace App\Jobs;

use App\Services\ChatUnreadMonitorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * كل 5 دقائق: رسائل الطلاب التي لم يقرأها المعلم/الداعم — تذكير له ثم تنبيه للأدمن.
 * راجع ChatUnreadMonitorService.
 */
class SendChatUnreadAlertsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(ChatUnreadMonitorService $service): void
    {
        $service->sendPending();
    }
}
