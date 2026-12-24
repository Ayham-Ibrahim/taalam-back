<?php

namespace App\Jobs;

use App\Models\WhatsAppBroadcast;
use App\Services\WhatsAppBroadcastService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * يوزّع رسائل الحملة على الطابور (رسالة لكل مستلم). محاولة واحدة فقط: إعادة التشغيل بعد فشل
 * في منتصف التوزيع تُرسل للمستلمين الأوائل مرة ثانية — الحملة تُعلَّم failed ويعيدها الأدمن بوعي.
 */
class ProcessWhatsAppBroadcastJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $broadcastId) {}

    public function handle(WhatsAppBroadcastService $service): void
    {
        $broadcast = WhatsAppBroadcast::find($this->broadcastId);

        if (! $broadcast || $broadcast->status !== 'queued') {
            return;
        }

        try {
            $service->dispatch($broadcast);
        } catch (Throwable $e) {
            $broadcast->update(['status' => 'failed', 'error' => $e->getMessage()]);

            throw $e;
        }
    }
}
