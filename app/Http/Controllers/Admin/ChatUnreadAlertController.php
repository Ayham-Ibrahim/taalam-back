<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatUnreadAlert;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Traits\LogsAuditEvents;
use Illuminate\Http\Request;

/**
 * صفحة "تنبيهات" الأدمن: رسائل طلاب لم يقرأها المعلم/الداعم حتى مهلة تنبيه الإدارة
 * (ChatUnreadMonitorService). القائمة بلا نص الرسائل، والتفاصيل (show) تعرضها مع تسجيل الاطلاع.
 * نفس بوابة تفويض NotificationLogController (Setting::viewAny = صفحات مراقبة للأدمن).
 */
class ChatUnreadAlertController extends Controller
{
    use LogsAuditEvents;

    /** سقف رسائل التفاصيل — دفعة غير مقروءة أطول من هذا نادرة، والمحادثة كاملة من الشكاوى */
    private const MESSAGES_LIMIT = 100;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $request->validate(['status' => ['nullable', 'in:open,resolved']]);

        $alerts = ChatUnreadAlert::query()
            ->with([
                'studentUser:id,name,email,phone',
                'studentUser.student:id,user_id',
                'providerUser:id,name,email,phone',
                'providerUser.teacher:id,user_id',
                'providerUser.academicSupporter:id,user_id',
            ])
            ->when($request->input('status') === 'open', fn ($q) => $q->open())
            ->when($request->input('status') === 'resolved', fn ($q) => $q->whereNotNull('resolved_at'))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.addcslashes($request->string('search')->value(), '%_\\').'%';
                $q->where(fn ($w) => $w
                    ->whereHas('studentUser', fn ($u) => $u->where('name', 'like', $like))
                    ->orWhereHas('providerUser', fn ($u) => $u->where('name', 'like', $like)));
            })
            // المفتوحة أولاً، ثم الأحدث
            ->orderByRaw('resolved_at IS NULL DESC')
            ->latest('id')
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($alerts->through(fn (ChatUnreadAlert $alert) => $this->present($alert)));
    }

    /**
     * تفاصيل التنبيه مع رسائل الطالب منذ أول رسالة لم يقرأها المعلم (unread_since)، وحالة
     * قراءة كل منها لحظة الطلب — بما فيها المحذوفة. نص المحادثة لا يُرى إلا هنا أو من شكوى،
     * وكل اطلاع يُسجَّل في AuditLog كما في AdminConversationController.
     */
    public function show(Request $request, ChatUnreadAlert $alert)
    {
        $this->authorize('viewAny', Setting::class);

        $alert->load([
            'studentUser:id,name,email,phone',
            'studentUser.student:id,user_id',
            'providerUser:id,name,email,phone',
            'providerUser.teacher:id,user_id',
            'providerUser.academicSupporter:id,user_id',
        ]);

        $messages = Message::query()
            ->withTrashed()
            ->where('conversation_id', $alert->conversation_id)
            ->where('type', Message::TYPE_TEXT)
            ->where('sender_id', $alert->student_user_id)
            ->where('created_at', '>=', $alert->unread_since)
            ->orderBy('id')
            ->limit(self::MESSAGES_LIMIT)
            ->get(['id', 'body', 'read_at', 'edited_at', 'deleted_at', 'created_at']);

        $this->audit('conversation.viewed_by_admin', $alert->conversation, [], [
            'chat_unread_alert_id' => $alert->id,
        ], null, $request->user()->id);

        return $this->success($this->present($alert) + [
            'messages' => $messages->map(fn (Message $message) => [
                'id' => $message->id,
                'body' => $message->body,
                'read_at' => $message->read_at,
                'edited_at' => $message->edited_at,
                'deleted_at' => $message->deleted_at,
                'created_at' => $message->created_at,
            ]),
        ]);
    }

    private function present(ChatUnreadAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'conversation_id' => $alert->conversation_id,
            'student' => $this->person($alert->studentUser) + ['student_id' => $alert->studentUser?->student?->id],
            'provider' => $this->person($alert->providerUser) + [
                'role' => $alert->providerUser?->teacher ? 'teacher' : 'academic_supporter',
                'profile_id' => $alert->providerUser?->teacher?->id ?? $alert->providerUser?->academicSupporter?->id,
            ],
            'unread_since' => $alert->unread_since,
            'unread_count' => $alert->unread_count,
            'reminder_sent_at' => $alert->reminder_sent_at,
            'alerted_at' => $alert->created_at,
            'resolved_at' => $alert->resolved_at,
            'resolution' => $alert->resolution,
        ];
    }

    private function person(?User $user): array
    {
        return [
            'name' => $user?->name,
            'email' => $user?->email,
            'phone' => $user?->phone,
        ];
    }
}
