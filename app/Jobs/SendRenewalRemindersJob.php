<?php

namespace App\Jobs;

use App\Services\SubscriptionRenewalService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * كل ساعة: رصد تجديد الاشتراكات المنتهية، وتذكير الطالب بعد renewal_reminder_days، وتنبيه
 * الأدمنز بعد renewal_admin_alert_days. راجع SubscriptionRenewalService.
 */
class SendRenewalRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(SubscriptionRenewalService $service): void
    {
        $service->sendPending();
    }
}
