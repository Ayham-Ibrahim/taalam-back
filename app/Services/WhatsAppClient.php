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

    /**
     * القوالب المعتمدة في حساب واتساب للأعمال (WABA) كما تعيدها Meta — لصفحة رسائل الأدمن.
     *
     * @return list<array<string,mixed>>
     *
     * @throws RuntimeException عند رفض Meta للطلب
     */
    public function approvedTemplates(): array
    {
        $url = sprintf(
            'https://graph.facebook.com/%s/%s/message_templates',
            config('services.whatsapp.graph_version'),
            config('services.whatsapp.business_account_id'),
        );
        $query = ['status' => 'APPROVED', 'fields' => 'name,language,category,components,parameter_format', 'limit' => 100];
        $templates = [];

        // حدّ أمان للصفحات — حساب بأكثر من 500 قالب معتمد غير وارد
        for ($page = 0; $url && $page < 5; $page++) {
            $response = Http::withToken((string) config('services.whatsapp.token'))->timeout(10)->get($url, $query);

            if ($response->failed()) {
                throw new RuntimeException(sprintf(
                    'WhatsApp API error (HTTP %d): %s',
                    $response->status(),
                    $response->json('error.message') ?? $response->body(),
                ));
            }

            array_push($templates, ...($response->json('data') ?? []));
            // رابط الصفحة التالية يحمل الاستعلام كاملاً
            $url = $response->json('paging.next');
            $query = [];
        }

        return $templates;
    }
}
