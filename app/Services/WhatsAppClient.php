<?php

namespace App\Services;

use App\Notifications\Messages\WhatsAppMessage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * WhatsApp Cloud API — إرسال رسائل القوالب فقط، بلا استقبال ولا webhook. لذلك "نجاح" الإرسال
 * هنا يعني أن Meta قبلت الرسالة، لا أنها وصلت: رفض التسليم لاحقاً (رقم ليس على واتساب...)
 * يصل عبر webhook حالات غير مُفعَّل.
 */
class WhatsAppClient
{
    public function enabled(): bool
    {
        return (bool) config('services.whatsapp.enabled')
            && filled(config('services.whatsapp.token'))
            && filled(config('services.whatsapp.phone_number_id'));
    }

    /**
     * @return string|null معرّف الرسالة لدى Meta (wamid...)
     *
     * @throws RuntimeException عند رفض Meta للطلب — برسالة خطئها الفعلية (قالب غير معتمد،
     *                          توكن منتهٍ، رقم بصيغة خاطئة...) كي تُحفظ في notification_logs
     */
    public function send(string $to, WhatsAppMessage $message): ?string
    {
        $url = sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            config('services.whatsapp.graph_version'),
            config('services.whatsapp.phone_number_id'),
        );

        $response = Http::withToken((string) config('services.whatsapp.token'))
            ->timeout(10)
            ->post($url, $message->toPayload($to));

        if ($response->failed()) {
            $error = $response->json('error') ?? [];

            throw new RuntimeException(sprintf(
                'WhatsApp API error (HTTP %d%s): %s',
                $response->status(),
                isset($error['code']) ? ", code {$error['code']}" : '',
                $error['error_data']['details'] ?? $error['message'] ?? $response->body(),
            ));
        }

        return $response->json('messages.0.id');
    }
}
