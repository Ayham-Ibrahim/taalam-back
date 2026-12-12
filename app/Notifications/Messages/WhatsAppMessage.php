<?php

namespace App\Notifications\Messages;

/**
 * رسالة قالب واتساب — المنصة لا تبدأ محادثة بنص حر، فكل رسالة اسم قالب معتمد مسبقاً في
 * WhatsApp Manager + قيم متغيراته {{1}}، {{2}}... بنفس الترتيب الذي اعتُمد به القالب.
 *
 * مثال: (new WhatsAppMessage('session_reminder'))->body('رياضيات', 'الأحد 5:00 م')->urlButton(0, 'sessions/12')
 */
class WhatsAppMessage
{
    /** @var list<string> */
    private array $bodyParameters = [];

    /** @var array<int,string> ترتيب الزر في القالب => الجزء المتغيّر من رابطه */
    private array $urlButtons = [];

    public function __construct(
        public readonly string $template,
        private ?string $language = null,
    ) {}

    public function language(string $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function body(string|int|float ...$parameters): static
    {
        foreach ($parameters as $parameter) {
            $this->bodyParameters[] = (string) $parameter;
        }

        return $this;
    }

    /**
     * زر رابط ديناميكي: Meta تثبّت أصل الرابط في القالب نفسه (https://taalam.com/{{1}})،
     * والرسالة تحمل الجزء المتغيّر فقط.
     */
    public function urlButton(int $index, string $suffix): static
    {
        $this->urlButtons[$index] = $suffix;

        return $this;
    }

    /**
     * قالب من فئة Authentication: Meta تثبّت نصه ("رمزك هو {{1}}") وزر "نسخ الرمز"، والرسالة
     * تحمل الرمز مرتين — متغير النص وقيمة الزر (Meta تعامل زر النسخ كزر url بالفهرس 0).
     */
    public function otpCode(string $code): static
    {
        return $this->body($code)->urlButton(0, $code);
    }

    /** جسم طلب POST /{phone_number_id}/messages كما تتوقعه Cloud API */
    public function toPayload(string $to): array
    {
        $components = [];

        if ($this->bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn (string $text) => ['type' => 'text', 'text' => $text], $this->bodyParameters),
            ];
        }

        foreach ($this->urlButtons as $index => $suffix) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => (string) $index,
                'parameters' => [['type' => 'text', 'text' => $suffix]],
            ];
        }

        $template = [
            'name' => $this->template,
            'language' => ['code' => $this->language ?? config('services.whatsapp.default_language', 'ar')],
        ];

        if ($components !== []) {
            $template['components'] = $components;
        }

        return [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ];
    }
}
