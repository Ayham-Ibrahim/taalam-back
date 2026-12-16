<?php

namespace App\Services;

use App\Models\ChatUnreadAlert;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Notifications\ChatUnreadOverdue;
use App\Notifications\ChatUnreadReminder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * رسالة طالب لم يقرأها مقدّم الخدمة (معلم/داعم): بعد chat_unread_reminder_hours تذكير له
 * (جرس + بريد)، وبعد chat_unread_admin_alert_hours تنبيه لكل الأدمنز. العدّ من
 * conversations.unread_since: تضبطه رسالة الطالب، وتصفّره قراءة مقدّم الخدمة (فتح المحادثة)
 * أو رده — راجع MessageService. القراءة وحدها تكفي وإن لم يرد. كل مرحلة مرة واحدة لكل
 * دفعة رسائل غير مقروءة. صفر في أي إعداد يعطّل مرحلته. مجدول كل 5 دقائق.
 */
class ChatUnreadMonitorService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SettingsService $settings,
    ) {}

    /** @return array{reminders: int, alerts: int} */
    public function sendPending(): array
    {
        return [
            'reminders' => $this->remindProviders(),
            'alerts' => $this->alertAdmins(),
        ];
    }

    private function remindProviders(): int
    {
        $hours = (int) $this->settings->get('chat_unread_reminder_hours', 2);
        if ($hours <= 0) {
            return 0;
        }

        $sent = 0;

        $this->due('unread_reminder_sent_at', $hours)
            // فات وقت التنبيه للإدارة أيضاً (مثلاً بعد تعديل المهل) — التذكير لم يعد قبل التصعيد
            ->whereNull('unread_alert_sent_at')
            ->with(['studentUser:id,name', 'providerUser'])
            ->chunkById(100, function ($conversations) use ($hours, &$sent) {
                foreach ($conversations as $conversation) {
                    $sent += $this->safely($conversation, fn () => $this->remindProvider($conversation, $hours));
                }
            });

        return $sent;
    }

    private function remindProvider(Conversation $conversation, int $hours): bool
    {
        if (! $this->claim($conversation, 'unread_reminder_sent_at', $hours)) {
            return false;
        }

        $provider = $conversation->providerUser;
        if (! $provider || $provider->trashed() || ! $provider->is_active) {
            return false;
        }

        $this->notifications->send($provider, new ChatUnreadReminder(
            $conversation->id,
            $conversation->studentUser?->name ?? '',
            $conversation->unread_since,
        ), 'chat.unread_reminder');

        return true;
    }

    /**
     * محادثة واحدة فاشلة (منطقة زمنية تالفة، خطأ قاعدة بيانات…) لا توقف الدورة: كانت تُسقط
     * الـ job عندها في كل دورة فلا يصل تذكير ولا تنبيه لأي محادثة بعدها.
     */
    private function safely(Conversation $conversation, \Closure $handle): int
    {
        try {
            return $handle() ? 1 : 0;
        } catch (Throwable $e) {
            Log::error('فشل معالجة متابعة رسائل المحادثة غير المقروءة', [
                'conversation_id' => $conversation->id,
                'exception' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    private function alertAdmins(): int
    {
        $hours = (int) $this->settings->get('chat_unread_admin_alert_hours', 6);
        if ($hours <= 0) {
            return 0;
        }

        $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();
        if ($admins->isEmpty()) {
            return 0;
        }

        $sent = 0;

        $this->due('unread_alert_sent_at', $hours)
            ->with(['studentUser.student:id,user_id', 'providerUser.teacher:id,user_id', 'providerUser.academicSupporter:id,user_id'])
            ->chunkById(100, function ($conversations) use ($admins, $hours, &$sent) {
                foreach ($conversations as $conversation) {
                    $sent += $this->safely($conversation, function () use ($admins, $conversation, $hours) {
                        if (! $this->claim($conversation, 'unread_alert_sent_at', $hours)) {
                            return false;
                        }

                        $this->recordAlert($conversation);

                        return $this->notifyAdmins($admins, $conversation);
                    });
                }
            });

        return $sent;
    }

    /** سطر في صفحة "تنبيهات" الأدمن — يُغلق تلقائياً بقراءة المعلم (Conversation::booted) */
    private function recordAlert(Conversation $conversation): void
    {
        ChatUnreadAlert::create([
            'conversation_id' => $conversation->id,
            'student_user_id' => $conversation->student_user_id,
            'provider_user_id' => $conversation->provider_user_id,
            'unread_since' => $conversation->unread_since,
            'unread_count' => $conversation->messages()
                ->where('type', Message::TYPE_TEXT)
                ->where('sender_id', $conversation->student_user_id)
                ->whereNull('read_at')
                ->where('created_at', '>=', $conversation->unread_since)
                ->count(),
            'reminder_sent_at' => $conversation->unread_reminder_sent_at,
        ]);
    }

    private function notifyAdmins(Collection $admins, Conversation $conversation): bool
    {
        $provider = $conversation->providerUser;
        $teacherId = $provider?->teacher?->id;
        $delivered = false;

        foreach ($admins as $admin) {
            try {
                // نسخة لكل مستلم — TracksNotificationLog يحفظ أرقام سجلاته على الكائن نفسه
                $this->notifications->send($admin, new ChatUnreadOverdue(
                    $conversation->id,
                    $provider?->name ?? '',
                    $provider?->phone,
                    $teacherId ? 'teacher' : 'academic_supporter',
                    $teacherId ?? $provider?->academicSupporter?->id,
                    $conversation->studentUser?->name ?? '',
                    $conversation->studentUser?->student?->id,
                    $conversation->unread_since,
                ), 'chat.unread_overdue');

                $delivered = true;
            } catch (Throwable $e) {
                Log::error('فشل إرسال تنبيه رسالة المحادثة غير المقروءة للأدمن', [
                    'conversation_id' => $conversation->id,
                    'admin_id' => $admin->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $delivered;
    }

    /** شرط لازم لا كافٍ: ساعات الهدوء تؤخّر الاستحقاق فقط — الحسم في claim عبر dueAt */
    private function due(string $sentColumn, int $hours)
    {
        return Conversation::query()
            ->where('status', Conversation::STATUS_ACTIVE)
            ->whereNotNull('unread_since')
            ->where('unread_since', '<=', now()->subHours($hours))
            ->whereNull($sentColumn);
    }

    /**
     * يُعلَّم أولاً — فشل إرسال لا يعيده كل دورة. يُعاد حساب أقدم رسالة غير مقروءة قبله: إن
     * حذف الطالب رسائله أو تغيّرت الدفعة، تُصحَّح المتابعة ويُترك القرار للدورة التالية.
     */
    private function claim(Conversation $conversation, string $sentColumn, int $hours): bool
    {
        $since = $conversation->unread_since;
        $conversation->refreshUnreadTracking();

        if (! $conversation->unread_since?->eq($since)) {
            return false;
        }

        $timezone = $conversation->providerUser?->timezone ?: config('app.timezone');
        if (now()->lt($this->dueAt($since, $hours, $timezone))) {
            return false;
        }

        return (bool) Conversation::whereKey($conversation->id)
            ->where('unread_since', $since)
            ->whereNull($sentColumn)
            ->update([$sentColumn => now()]);
    }

    /**
     * موعد استحقاق المرحلة: $hours ساعة من $since لا تُحسب منها ساعات الهدوء الليلية بتوقيت
     * مقدّم الخدمة (chat_quiet_hours_start → chat_quiet_hours_end، تعبر منتصف الليل إن كانت
     * البداية أكبر). رسالة وصلت ليلاً يبدأ عدّها من نهاية الهدوء. البداية = النهاية: بلا هدوء.
     */
    public function dueAt(Carbon $since, int $hours, string $timezone): Carbon
    {
        $start = min(23, max(0, (int) $this->settings->get('chat_quiet_hours_start', 22)));
        $end = min(23, max(0, (int) $this->settings->get('chat_quiet_hours_end', 8)));

        if ($start === $end) {
            return $since->copy()->addHours($hours);
        }

        $quietHours = ($end - $start + 24) % 24;
        $remaining = $hours * 60;
        $cursor = $since->copy()->setTimezone($timezone);

        while (true) {
            [$quietFrom, $quietTo] = $this->nextQuietWindow($cursor, $start, $quietHours);

            if ($cursor->gte($quietFrom)) {
                $cursor = $quietTo;

                continue;
            }

            $available = (int) $cursor->diffInMinutes($quietFrom);
            if ($available >= $remaining) {
                return $cursor->addMinutes($remaining)->utc();
            }

            $remaining -= $available;
            $cursor = $quietTo;
        }
    }

    /** أقرب فترة هدوء لم تنتهِ بعد عند $cursor (قد تكون جارية) — تبدأ من الأمس لفترة تعبر منتصف الليل */
    private function nextQuietWindow(Carbon $cursor, int $start, int $quietHours): array
    {
        foreach ([-1, 0] as $dayOffset) {
            $from = $cursor->copy()->startOfDay()->addDays($dayOffset)->setTime($start, 0);
            $to = $from->copy()->addHours($quietHours);

            if ($to->gt($cursor)) {
                return [$from, $to];
            }
        }

        $from = $cursor->copy()->startOfDay()->addDay()->setTime($start, 0);

        return [$from, $from->copy()->addHours($quietHours)];
    }
}
