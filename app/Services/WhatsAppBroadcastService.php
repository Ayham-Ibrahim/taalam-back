<?php

namespace App\Services;

use App\Jobs\ProcessWhatsAppBroadcastJob;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\User;
use App\Models\WhatsAppBroadcast;
use App\Notifications\AdminWhatsAppBroadcast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * رسائل واتساب من لوحة الأدمن: قالب معتمد يُرسل لمستخدمين تحددهم الفلاتر (StoreWhatsAppBroadcastRequest).
 * الإرسال الفعلي عبر AdminWhatsAppBroadcast + NotificationService، فكل مستلم سطر في notification_logs.
 */
class WhatsAppBroadcastService
{
    public const EVENT = 'admin_whatsapp_broadcast';

    /** مستلمون في الثانية تقريباً — توزيع الدفعة على الطابور بدل دفعها كلها لـ Meta في لحظة واحدة */
    private const RECIPIENTS_PER_SECOND = 10;

    /** جلسات لا تُحسب (لم تُعقد) — لا تجعل الاشتراك جارياً ولا منتهياً (نفس SubscriptionEndedNotificationService) */
    private const VOID_SESSION_STATUSES = ['cancelled'];

    /** تسجيل دورة جارٍ — الدورات تُحدَّث حالتها فعلياً (in_progress ثم completed) بخلاف حجوزات الباقات */
    private const RUNNING_ENROLLMENT_STATUSES = ['confirmed', 'in_progress'];

    public function __construct(
        private readonly WhatsAppClient $client,
        private readonly NotificationService $notifications,
    ) {}

    public function ensureEnabled(): void
    {
        if (! $this->client->enabled()) {
            throw ValidationException::withMessages(['whatsapp' => 'إرسال واتساب غير مفعّل على الخادم (WHATSAPP_ENABLED/TOKEN/PHONE_NUMBER_ID)']);
        }
    }

    /**
     * القوالب المعتمدة بشكل تستعملها الواجهة: نص الجسم وعدد متغيراته. القالب "غير مدعوم" إن احتاج
     * ما لا نرسله (ترويسة بوسائط أو متغير، زر رابط متغير، متغيرات بأسماء) — يُعرض معطّلاً مع السبب.
     *
     * @return list<array<string,mixed>>
     */
    public function templates(): array
    {
        $this->ensureEnabled();

        if (blank(config('services.whatsapp.business_account_id'))) {
            throw ValidationException::withMessages(['whatsapp' => 'معرّف حساب واتساب للأعمال غير مضبوط (WHATSAPP_BUSINESS_ACCOUNT_ID)']);
        }

        return array_map(function (array $template) {
            $components = collect($template['components'] ?? []);
            $body = (string) ($components->firstWhere('type', 'BODY')['text'] ?? '');
            $header = $components->firstWhere('type', 'HEADER');
            $buttons = $components->firstWhere('type', 'BUTTONS')['buttons'] ?? [];

            $named = ($template['parameter_format'] ?? 'POSITIONAL') === 'NAMED';
            $unsupported = match (true) {
                ($template['category'] ?? null) === 'AUTHENTICATION' => 'قالب رمز دخول — لإرسال كود التحقق فقط',
                $header && ($header['format'] ?? 'TEXT') !== 'TEXT' => 'ترويسة بصورة/ملف',
                $header && str_contains((string) ($header['text'] ?? ''), '{{') => 'ترويسة بمتغير',
                collect($buttons)->contains(fn ($b) => str_contains((string) ($b['url'] ?? ''), '{{')) => 'زر برابط متغير',
                default => null,
            };

            // أسماء المتغيرات بترتيب ظهورها (customer_name...) أو أرقامها (1، 2...) — بلا تكرار
            preg_match_all($named ? '/\{\{\s*([a-z0-9_]+)\s*\}\}/' : '/\{\{(\d+)\}\}/', $body, $matches);
            $variables = array_values(array_unique($matches[1]));
            if (! $named) {
                $variables = $variables === [] ? [] : array_map('strval', range(1, max(array_map('intval', $variables))));
            }

            return [
                'name' => $template['name'],
                'language' => $template['language'],
                'category' => $template['category'] ?? null,
                'header' => $header['text'] ?? null,
                'body' => $body,
                'footer' => $components->firstWhere('type', 'FOOTER')['text'] ?? null,
                'parameter_format' => $named ? 'NAMED' : 'POSITIONAL',
                'variables' => $variables,
                'variables_count' => count($variables),
                'unsupported_reason' => $unsupported,
            ];
        }, $this->client->approvedTemplates());
    }

    /**
     * المستخدمون الذين تطابقهم الفلاتر — نشطون فقط. specific: أشخاص بأعينهم (user_ids)؛ students/teachers:
     * كل الدور مع فلاتره، والفلاتر تجتمع (AND).
     */
    public function recipientsQuery(array $filters): Builder
    {
        $query = User::query()->where('is_active', true);

        if ($filters['audience'] === 'specific') {
            return $query->whereIn('id', $filters['user_ids'] ?? [])->where('role', '!=', 'admin');
        }

        $query = $filters['audience'] === 'teachers'
            ? $query->where('role', 'teacher')->whereHas('teacher', fn ($t) => $this->applyTeacherFilters($t, $filters))
            : $query->where('role', 'student')->whereHas('student', fn ($s) => $this->applyStudentFilters($s, $filters));

        return $query
            ->when($filters['registered_from'] ?? null, fn ($q, $from) => $q->where('users.created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['registered_to'] ?? null, fn ($q, $to) => $q->where('users.created_at', '<=', Carbon::parse($to)->endOfDay()));
    }

    /**
     * عدد من تطابقهم الفلاتر ومن يصله واتساب فعلاً (رقم صالح — User::routeNotificationForWhatsApp)، مع عينة أسماء.
     *
     * @return array{total:int, reachable:int, unreachable:int, sample:list<array<string,mixed>>}
     */
    public function preview(array $filters): array
    {
        $total = 0;
        $reachable = 0;
        $sample = [];

        foreach ($this->recipients($filters) as $user) {
            $total++;
            $number = $user->routeNotificationForWhatsApp();
            $reachable += $number ? 1 : 0;

            if (count($sample) < 20) {
                $sample[] = ['id' => $user->id, 'name' => $user->name, 'role' => $user->role, 'has_whatsapp' => (bool) $number];
            }
        }

        return ['total' => $total, 'reachable' => $reachable, 'unreachable' => $total - $reachable, 'sample' => $sample];
    }

    public function create(User $admin, array $data): WhatsAppBroadcast
    {
        $this->ensureEnabled();

        $broadcast = WhatsAppBroadcast::create([
            'created_by' => $admin->id,
            'template' => $data['template'],
            'language' => $data['language'],
            // متغيرات بأسماء تحفظ مفاتيحها (اسم => قيمة)، والمرقّمة قائمة بالترتيب
            'parameters' => ($data['parameter_format'] ?? 'POSITIONAL') === 'NAMED'
                ? $data['parameters'] ?? []
                : array_values($data['parameters'] ?? []),
            'filters' => $data['filters'],
            'status' => 'queued',
        ]);

        ProcessWhatsAppBroadcastJob::dispatch($broadcast->id);

        return $broadcast;
    }

    /** ينفّذه ProcessWhatsAppBroadcastJob: رسالة في الطابور لكل مستلم برقم صالح */
    public function dispatch(WhatsAppBroadcast $broadcast): void
    {
        $broadcast->update(['status' => 'processing']);

        $sent = 0;
        $skipped = 0;

        foreach ($this->recipients($broadcast->filters) as $user) {
            if (! $user->routeNotificationForWhatsApp()) {
                $skipped++;

                continue;
            }

            $this->notifications->send(
                $user,
                new AdminWhatsAppBroadcast($broadcast->template, $broadcast->language, $broadcast->parameters ?? []),
                self::EVENT,
                intdiv($sent, self::RECIPIENTS_PER_SECOND),
                ['whatsapp_broadcast_id' => $broadcast->id],
            );
            $sent++;
        }

        $broadcast->update(['status' => 'dispatched', 'recipients_count' => $sent, 'skipped_count' => $skipped]);
    }

    /** @return iterable<User> */
    private function recipients(array $filters): iterable
    {
        return $this->recipientsQuery($filters)
            ->select(['users.id', 'users.name', 'users.role', 'users.phone', 'users.whatsapp', 'users.primary_user_id'])
            ->with('primaryAccount:id,phone,whatsapp')
            ->lazyById(500, 'users.id', 'id');
    }

    private function applyStudentFilters(Builder $student, array $filters): void
    {
        $student
            ->when($filters['education_type'] ?? null, fn ($q, $v) => $q->where('education_type', $v))
            ->when($filters['curriculum_id'] ?? null, fn ($q, $v) => $q->where('curriculum_id', $v))
            ->when($filters['grade'] ?? null, fn ($q, $v) => $q->where('grade', $v))
            ->when($filters['country_id'] ?? null, fn ($q, $v) => $q->where('country_id', $v))
            ->when($filters['region_id'] ?? null, fn ($q, $v) => $q->where('region_id', $v));

        $teacherId = $filters['teacher_id'] ?? null;
        $packageId = $filters['package_id'] ?? null;
        $courseId = $filters['course_id'] ?? null;
        $subscription = $filters['subscription'] ?? null;

        if (! $teacherId && ! $packageId && ! $courseId && ! $subscription) {
            return;
        }

        if ($packageId && $courseId) {
            // فلتران متعارضان (باقة ودورة معاً) — لا يطابق أحداً بدل تجاهل أحدهما بصمت
            $student->whereRaw('1 = 0');

            return;
        }

        // باقة تعني حجوزات فقط، ودورة تسجيلات فقط؛ المعلم وحده يشمل الاثنين
        $withBookings = ! $courseId;
        $withEnrollments = ! $packageId;

        // حجوزات/تسجيلات بحالات معيّنة مقيّدة بالمعلم/الباقة/الدورة المختارة
        $bookings = fn (array $statuses, ?callable $extra = null) => function ($b) use ($statuses, $extra, $teacherId, $packageId) {
            $b->whereIn('status', $statuses)
                ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
                ->when($packageId, fn ($q) => $q->where('package_id', $packageId));
            if ($extra) {
                $extra($b);
            }
        };
        $enrollments = fn (array $statuses) => fn ($e) => $e->whereIn('status', $statuses)
            ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
            ->when($courseId, fn ($q) => $q->where('course_id', $courseId));

        $paid = ClassSession::PAID_BOOKING_STATUSES;
        // حالة حجز الباقة لا تكفي (completed لا يُضبط إلا بالحضور اليدوي): الاشتراك جارٍ ما دامت له جلسة
        // لم تنتهِ بعد على سلسلته (الأصلي + تمديداته)، ومنتهٍ حين انتهت كل جلساته
        $endsAt = 'DATE_ADD(class_sessions.scheduled_at, INTERVAL class_sessions.duration_min MINUTE)';
        $chainSessions = fn () => Booking::chainSessionsQuery($paid)->whereNotIn('class_sessions.status', self::VOID_SESSION_STATUSES);
        $runningBooking = $bookings($paid, fn ($q) => $q->whereExists($chainSessions()->whereRaw("{$endsAt} > ?", [now()])));
        $endedBooking = $bookings($paid, fn ($q) => $q
            ->whereExists($chainSessions())
            ->whereNotExists($chainSessions()->whereRaw("{$endsAt} > ?", [now()])));

        // [شرط الحجوزات، شرط التسجيلات] — يطابق الطالب إن تحقق أحدهما
        $has = match ($subscription) {
            'pending_payment' => [$bookings(['pending_payment']), $enrollments(['pending_payment'])],
            'active' => [$runningBooking, $enrollments(self::RUNNING_ENROLLMENT_STATUSES)],
            'ended' => [$endedBooking, $enrollments(['completed'])],
            // paid/none، أو ربط بمعلم/باقة/دورة بلا حالة = المشتركون المدفوعون
            default => [$bookings($paid), $enrollments(ClassSession::PAID_ENROLLMENT_STATUSES)],
        };

        // if صريحة لا when(): when تستدعي القيمة نفسها إن كانت closure
        if ($subscription === 'none') {
            if ($withBookings) {
                $student->whereDoesntHave('bookings', $has[0]);
            }
            if ($withEnrollments) {
                $student->whereDoesntHave('enrollments', $has[1]);
            }

            return;
        }

        $student->where(function ($q) use ($has, $withBookings, $withEnrollments) {
            if ($withBookings) {
                $q->orWhereHas('bookings', $has[0]);
            }
            if ($withEnrollments) {
                $q->orWhereHas('enrollments', $has[1]);
            }
        });

        // انتهى اشتراكه ولم يجدّد: لا اشتراك جارياً له بنفس الشروط (وإلا فهو مشترك حالياً)
        if ($subscription === 'ended') {
            if ($withBookings) {
                $student->whereDoesntHave('bookings', $runningBooking);
            }
            if ($withEnrollments) {
                $student->whereDoesntHave('enrollments', $enrollments(self::RUNNING_ENROLLMENT_STATUSES));
            }
        }
    }

    private function applyTeacherFilters(Builder $teacher, array $filters): void
    {
        $teacher
            ->when($filters['teacher_statuses'] ?? null, fn ($q, $v) => $q->whereIn('status', $v))
            ->when($filters['teacher_type'] ?? null, fn ($q, $v) => $q->where('teacher_type', $v))
            ->when($filters['country_id'] ?? null, fn ($q, $v) => $q->where('country_id', $v));
    }
}
