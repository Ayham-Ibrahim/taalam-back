<?php

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\FindConversationRequest;
use App\Http\Resources\Chat\ConversationResource;
use App\Models\AcademicSupporter;
use App\Models\Conversation;
use App\Models\Teacher;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\MessageService;
use App\Services\PresenceService;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    public function __construct(
        private readonly ConversationService $conversationService,
        private readonly MessageService $messageService,
        private readonly PresenceService $presence,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Conversation::class);

        $user = $request->user();

        $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        $conversations = Conversation::query()
            ->forUser($user)
            ->searchCounterpartName($user->id, trim((string) $request->input('search')))
            ->withUnreadCountFor($user->id)
            ->with(['studentUser', 'providerUser', 'latestMessage'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(min($request->integer('per_page', 30), 100));

        $conversations->setCollection(
            $conversations->getCollection()->map(fn (Conversation $c) => ConversationResource::make($c)->resolve($request))
        );

        return $this->paginate($conversations);
    }

    /**
     * user_id: يجلب المحادثة القائمة فقط — تُفتح تلقائياً عند تأكيد حجز/تسجيل/باقة دعم.
     * teacher_id / academic_supporter_id: الطالب يفتح محادثة مع أي معلم موثّق أو داعم ظاهر للطلاب
     * (أو يعود لمحادثتهما القائمة) قبل أي حجز أو شراء.
     */
    public function store(FindConversationRequest $request)
    {
        $user = $request->user();

        if ($request->filled('teacher_id')) {
            $teacher = Teacher::with('user')->findOrFail($request->integer('teacher_id'));

            return $this->startWith($request, $teacher->user, function () use ($user, $teacher) {
                if (! $user->isStudent()) {
                    return $this->error('بدء محادثة مع معلم متاح للطلاب فقط', 403);
                }

                return $teacher->isVerified() ? null : $this->error('لا يمكن مراسلة هذا المعلم حالياً', 422);
            });
        }

        if ($request->filled('academic_supporter_id')) {
            $supporter = AcademicSupporter::with('user')->findOrFail($request->integer('academic_supporter_id'));

            // نفس شروط تصفّح الداعمين (AcademicSupporterSearchController): طالب جامعي وداعم ظاهر للطلاب
            return $this->startWith($request, $supporter->user, function () use ($user, $supporter) {
                if (! $user->isStudent() || $user->loadMissing('student')->student?->education_type !== 'university') {
                    return $this->error('مراسلة الداعم الأكاديمي متاحة للطلاب الجامعيين فقط', 403);
                }

                return AcademicSupporter::whereKey($supporter->id)->visibleToStudents()->exists()
                    ? null
                    : $this->error('لا يمكن مراسلة هذا الداعم حالياً', 422);
            });
        }

        $conversation = Conversation::between($user->id, $request->integer('user_id'))->first();

        if (! $conversation) {
            return $this->error('لا توجد محادثة مع هذا المستخدم — تُفتح المحادثة بعد تأكيد حجز أو تسجيل أو باقة دعم بينكما', 404);
        }

        return $this->show($request, $conversation);
    }

    /**
     * المحادثة القائمة مع مقدّم الخدمة تُعاد دائماً (حتى لو تغيّرت حالته لاحقاً)؛ وإلا يُتحقق من
     * أهلية الإنشاء ($denial يعيد رد الرفض أو null) ثم تُنشأ صامتة بلا رسالة نظام.
     */
    private function startWith(Request $request, ?User $provider, callable $denial)
    {
        $user = $request->user();

        $conversation = $provider ? Conversation::between($user->id, $provider->id)->first() : null;

        if (! $conversation) {
            if ($denied = $denial()) {
                return $denied;
            }

            $conversation = $this->conversationService->openFor($user, $provider);
        }

        if (! $conversation) {
            return $this->error('لا يمكن بدء هذه المحادثة حالياً', 422);
        }

        return $this->show($request, $conversation);
    }

    public function show(Request $request, Conversation $conversation)
    {
        $this->authorize('view', $conversation);

        $conversation = Conversation::query()
            ->whereKey($conversation->id)
            ->withUnreadCountFor($request->user()->id)
            ->with(['studentUser', 'providerUser', 'latestMessage'])
            ->first();

        return $this->success(ConversationResource::make($conversation)->resolve($request));
    }

    /**
     * هل الطرف الآخر متصل بالمنصة الآن (أي صفحة)؟ مسار منفصل عن show كي لا يبطئ سؤالُ Reverb
     * فتح المحادثة؛ الفرونت يطلبه فقط والـ WebSocket متصل، كل دقيقة والتبويب ظاهر.
     * "في المحادثة الآن" لا يمر من هنا — تعرفه قناة presence المحادثة مباشرة.
     */
    public function presence(Request $request, Conversation $conversation)
    {
        $this->authorize('view', $conversation);

        return $this->success([
            'online' => $this->presence->isOnline($conversation->otherParticipantId($request->user())),
        ]);
    }

    public function markRead(Request $request, Conversation $conversation)
    {
        $this->authorize('view', $conversation);

        return $this->success($this->messageService->markRead($conversation, $request->user()));
    }

    public function unreadCount(Request $request)
    {
        $this->authorize('viewAny', Conversation::class);

        return $this->success(['unread_count' => $this->conversationService->unreadTotal($request->user()->id)]);
    }
}
