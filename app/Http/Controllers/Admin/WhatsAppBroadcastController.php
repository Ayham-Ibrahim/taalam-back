<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreWhatsAppBroadcastRequest;
use App\Http\Requests\Admin\WhatsAppBroadcastFiltersRequest;
use App\Http\Resources\WhatsAppBroadcastResource;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\Package;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsAppBroadcast;
use App\Services\WhatsAppBroadcastService;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * صفحة "رسائل واتساب" لدى الأدمن: اختيار قالب معتمد ومستلمين بالفلاتر، ثم متابعة نتيجة كل مستلم.
 */
class WhatsAppBroadcastController extends Controller
{
    public function __construct(private readonly WhatsAppBroadcastService $service) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $broadcasts = WhatsAppBroadcast::query()
            ->with('creator:id,name')
            ->withCount([
                'logs as queued_count' => fn ($q) => $q->where('status', 'queued'),
                'logs as sent_count' => fn ($q) => $q->where('status', 'sent'),
                'logs as failed_count' => fn ($q) => $q->where('status', 'failed'),
            ])
            ->latest()
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($broadcasts->through(fn (WhatsAppBroadcast $b) => new WhatsAppBroadcastResource($b)));
    }

    public function templates()
    {
        $this->authorize('viewAny', Setting::class);

        try {
            return $this->success($this->service->templates());
        } catch (RuntimeException $e) {
            return $this->error('تعذّر جلب القوالب من واتساب: '.$e->getMessage(), 502);
        }
    }

    /** بحث لاختيار أشخاص بأعينهم (طلاب ومعلمون) — بالاسم أو البريد أو الهاتف */
    public function users(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $search = trim($request->string('search')->value());

        $users = User::query()
            ->where('is_active', true)
            ->whereIn('role', in_array($request->query('role'), ['student', 'teacher'], true) ? [$request->query('role')] : ['student', 'teacher'])
            ->when($search !== '', fn ($q) => $q->where(fn ($u) => $u
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->with('primaryAccount:id,phone,whatsapp')
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'email', 'role', 'phone', 'whatsapp', 'primary_user_id']);

        return $this->success($users->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'whatsapp_number' => $user->routeNotificationForWhatsApp(),
        ]));
    }

    /** كل الباقات والدورات لفلتري "الباقة" و"الدورة" — بلا اشتراط اختيار المعلم أولاً */
    public function options()
    {
        $this->authorize('viewAny', Setting::class);

        $map = fn ($items) => $items->map(fn ($item) => [
            'id' => $item->id,
            'title' => $item->title,
            'teacher_id' => $item->teacher_id,
            'teacher_name' => $item->teacher?->user?->name,
        ]);

        return $this->success([
            'packages' => $map(Package::query()->with('teacher.user:id,name')->orderBy('title')->get(['id', 'title', 'teacher_id'])),
            'courses' => $map(Course::query()->with('teacher.user:id,name')->orderBy('title')->get(['id', 'title', 'teacher_id'])),
        ]);
    }

    public function preview(WhatsAppBroadcastFiltersRequest $request)
    {
        return $this->success($this->service->preview($request->validated()));
    }

    public function store(StoreWhatsAppBroadcastRequest $request)
    {
        $broadcast = $this->service->create($request->user(), $request->validated());

        return $this->success(new WhatsAppBroadcastResource($broadcast->load('creator:id,name')), 'بدأ إرسال الرسائل', 201);
    }

    /** نتيجة كل مستلم في الحملة */
    public function logs(Request $request, WhatsAppBroadcast $broadcast)
    {
        $this->authorize('viewAny', Setting::class);

        $logs = $broadcast->logs()
            ->with('user:id,name,role,phone,whatsapp')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->latest('id')
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($logs->through(fn (NotificationLog $log) => [
            'id' => $log->id,
            'status' => $log->status,
            'error' => $log->error,
            'sent_at' => $log->sent_at,
            'created_at' => $log->created_at,
            'user' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'role' => $log->user->role,
                'phone' => $log->user->whatsapp ?: $log->user->phone,
            ] : null,
        ]));
    }
}
