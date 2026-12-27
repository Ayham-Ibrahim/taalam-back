<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Package;
use App\Models\SessionAttendee;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Notifications\RenewalFollowUpDue;
use App\Notifications\RenewalReminder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * تجديد الاشتراكات المنتهية. التسلسل كله بريد + إشعار داخلي:
 *  - بقيت جلسة واحدة: الطالب والمعلم (والأدمن كما كان) — SubscriptionEndingSoonNotificationService
 *  - الانتهاء: بريد الانتهاء للطالب + صف متابعة هنا — SubscriptionEndedNotificationService
 *  - بعد renewal_reminder_days: تذكير واحد للطالب
 *  - بعد renewal_admin_alert_days: تنبيه الأدمنز إن بقي الطالب بلا متابعة (follow_up_status = new)
 * أي حجز جديد للطالب منذ watch_from (عند أي معلم، أو تمديد مدفوع) يوقف التسلسل كله، وكذلك
 * "لا يرغب" من الأدمن. باقات التجربة خارج التسلسل. التمديد قبل الانتهاء لا يُنهي الاشتراك أصلاً،
 * فيُسجَّل صفه مجدَّداً من recordExtendedBeforeEnd.
 */
class SubscriptionRenewalService
{
    private const PAID_STATUSES = ['confirmed', 'active', 'completed'];

    /** حجز بهذه الحالات يُعدّ تجديداً — pending_payment فقط ما دامت مهلة دفعه قائمة */
    private const RENEWAL_STATUSES = ['pending_teacher_confirmation', 'confirmed', 'active', 'completed'];

    /**
     * مرحلة فاتت موعدها بأكثر من هذا لا تُرسَل متأخرة — بعد تعطيل الميزة مدة ثم تفعيلها مثلاً،
     * لا يصل الطلاب تذكير عن اشتراكات انتهت من أسابيع.
     */
    private const CATCH_UP_DAYS = 2;

    /** بعدها يتوقف رصد التجديد التلقائي للصف — يبقى في القائمة بحالته الأخيرة */
    private const TRACKING_DAYS = 60;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SettingsService $settings,
        private readonly BookingService $bookings,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('renewal_reminders_enabled', true);
    }

    /**
     * أول حجز للطالب منذ $since لنفس المادة يُعدّ تجديداً: عند أي معلم أو تمديد على نفس الاشتراك،
     * مدفوع أو في طريقه للدفع — حجز مادة أخرى لا يجدّد هذه. باقة بلا مادة: أي حجز. حجوزات التجربة لا تُعدّ.
     */
    public function renewalBookingFor(Booking $booking, Carbon $since): ?Booking
    {
        $subjectId = $booking->package_id ? Package::withTrashed()->whereKey($booking->package_id)->value('subject_id') : null;

        return Booking::query()
            ->where('student_id', $booking->student_id)
            ->whereKeyNot($booking->id)
            ->where('created_at', '>=', $since)
            ->when($subjectId, fn ($q) => $q->whereHas('package', fn ($p) => $p->withTrashed()->where('subject_id', $subjectId)))
            ->where(fn ($q) => $q->whereIn('status', self::RENEWAL_STATUSES)
                ->orWhere(fn ($p) => $p->where('status', 'pending_payment')
                    ->where(fn ($h) => $h->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))))
            ->whereDoesntHave('package', fn ($p) => $p->where('is_trial', true))
            ->oldest('id')
            ->first();
    }

    /**
     * صف المتابعة لاشتراك انتهى — يُستدعى مع بريد الانتهاء. $renewal: حجز سبق الانتهاء (بعد
     * "بقيت جلسة واحدة")، فيُسجَّل الصف مجدَّداً من البداية.
     */
    public function recordEnded(Booking $booking, Carbon $watchFrom, ?Booking $renewal): SubscriptionRenewal
    {
        $endedAt = $this->lastSessionEnd($booking) ?? now();

        $record = SubscriptionRenewal::firstOrCreate(['booking_id' => $booking->id], [
            'student_id' => $booking->student_id,
            'teacher_id' => $booking->teacher_id,
            'package_id' => $booking->package_id,
            'ended_at' => $endedAt,
            'watch_from' => $watchFrom->min($endedAt),
        ]);

        if ($renewal && $record->renewed_at === null) {
            $this->markRenewed($record, $renewal);
        }

        return $record;
    }

    /**
     * اشتراكات منتهية بلا صف متابعة — انتهت قبل إطلاق الميزة، أو قبله بقليل وأخذت بريد الانتهاء
     * القديم (renewals:backfill). لا تشمل إلا ما فاتت مواعيد كل رسائله (بريد الانتهاء، والتذكير
     * وتنبيه الأدمن مع مهلة تداركهما)، فلا يُرسَل لصفوفها شيء — ما انتهى بعدها يُضاف بتشغيل الأمر لاحقاً.
     */
    public function pastEndedWithoutRecord(Carbon $since): Builder
    {
        $closedDays = max(
            SubscriptionEndedNotificationService::MAX_DELAY_DAYS,
            (int) $this->settings->get('renewal_reminder_days', 3) + self::CATCH_UP_DAYS,
            (int) $this->settings->get('renewal_admin_alert_days', 7) + self::CATCH_UP_DAYS,
        ) + 1;
        $endedBefore = now()->subDays($closedDays);
        $end = 'DATE_ADD(class_sessions.scheduled_at, INTERVAL class_sessions.duration_min MINUTE)';

        return Booking::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->lastPaidInChain(self::PAID_STATUSES)
            ->whereDoesntHave('package', fn ($p) => $p->where('is_trial', true))
            ->whereNotExists(fn ($q) => $q->from('subscription_renewals')->whereColumn('subscription_renewals.booking_id', 'bookings.id'))
            ->whereExists(Booking::chainSessionsQuery(self::PAID_STATUSES)
                ->where('class_sessions.status', '!=', 'cancelled')
                ->whereRaw("{$end} >= ?", [$since]))
            ->whereNotExists(Booking::chainSessionsQuery(self::PAID_STATUSES)
                ->where('class_sessions.status', '!=', 'cancelled')
                ->whereRaw("{$end} > ?", [$endedBefore]))
            // MySQL 8 يكرر الحجز نفسه مع ORDER BY id LIMIT (دفعات chunkById) لهذه الشروط — MariaDB لا
            ->distinct();
    }

    /** صف متابعة لاشتراك من pastEndedWithoutRecord، مجدَّداً إن حجز الطالب بعده — بلا أي رسالة */
    public function recordPast(Booking $booking): SubscriptionRenewal
    {
        $watchFrom = $booking->ending_soon_notified_at ? Carbon::parse($booking->ending_soon_notified_at) : now();
        $record = $this->recordEnded($booking, $watchFrom, null);

        if ($record->renewed_at === null && $renewal = $this->renewalBookingFor($booking, $record->watch_from)) {
            $this->markRenewed($record, $renewal);
        }

        return $record;
    }

    /**
     * Job الساعة: رصد التجديدات، ثم تذكير الطالب، ثم تنبيه الأدمنز. رصد التجديد يعمل دائماً
     * (لدقة القائمة)، والإرسال فقط مع renewal_reminders_enabled.
     *
     * @return int عدد الرسائل المرسلة (تذكيرات + تنبيهات)
     */
    public function sendPending(): int
    {
        $enabled = $this->enabled();
        $reminderDays = max(0, (int) $this->settings->get('renewal_reminder_days', 3));
        $adminDays = max(0, (int) $this->settings->get('renewal_admin_alert_days', 7));
        $now = now();
        $sent = 0;
        $admins = null;

        $this->recordExtendedBeforeEnd();

        SubscriptionRenewal::query()
            ->pending()
            ->whereNull('renewed_at')
            ->where('ended_at', '>=', $now->clone()->subDays(self::TRACKING_DAYS))
            ->with(['booking' => fn ($b) => $b->withTrashed(), 'booking.student.user.primaryAccount', 'booking.package', 'booking.teacher.user:id,name'])
            ->chunkById(100, function ($records) use ($enabled, $reminderDays, $adminDays, $now, &$sent, &$admins) {
                foreach ($records as $record) {
                    $booking = $record->booking;

                    if (! $booking) {
                        continue;
                    }

                    if ($renewal = $this->renewalBookingFor($booking, $record->watch_from)) {
                        $this->markRenewed($record, $renewal);

                        continue;
                    }

                    if (! $enabled) {
                        continue;
                    }

                    if ($this->isDue($record->ended_at, $reminderDays, $now) && $record->reminder_sent_at === null) {
                        $sent += $this->sendReminder($record, $booking) ? 1 : 0;
                    }

                    if ($this->isDue($record->ended_at, $adminDays, $now) && $record->admin_alerted_at === null
                        && $record->follow_up_status === SubscriptionRenewal::STATUS_NEW) {
                        $admins ??= User::query()->where('role', 'admin')->where('is_active', true)->get();
                        $sent += $this->alertAdmins($admins, $record, $booking) ? 1 : 0;
                    }
                }
            });

        return $sent;
    }

    /**
     * تمديد مدفوع بعد "بقيت جلسة واحدة" وقبل انتهاء آخر جلسة: الاشتراك لا ينتهي (لم يعد آخر حلقة في
     * سلسلته)، فلا بريد انتهاء ولا صف متابعة من SubscriptionEndedNotificationService — وهو أنجح تجديد.
     * يُسجَّل هنا صفاً مجدَّداً (renewed_after = last_session) كي تُحسب في نسبة التجديد. الحجز الجديد
     * لباقة أخرى قبل الانتهاء لا يحتاج هذا: الاشتراك ينتهي فعلاً ويُسجَّل مع بريد الانتهاء.
     */
    private function recordExtendedBeforeEnd(): void
    {
        // تمديدات ما قبل الإطلاق لا تُسجَّل — لا صفوف مقابلها لمن لم يجدد، فتضخّم نسبة التجديد
        $trackingStartedAt = $this->settings->get('renewal_tracking_started_at');

        if (! $trackingStartedAt) {
            return;
        }

        $chainRoot = 'COALESCE(bookings.parent_booking_id, bookings.id)';
        $laterPaidExtension = fn ($q) => $q->from('bookings as ext')
            ->whereRaw("ext.parent_booking_id = {$chainRoot}")
            ->whereColumn('ext.id', '>', 'bookings.id')
            ->whereColumn('ext.created_at', '>=', 'bookings.ending_soon_notified_at')
            ->where('ext.created_at', '>=', $trackingStartedAt)
            ->whereIn('ext.status', self::PAID_STATUSES)
            ->whereNull('ext.deleted_at');

        Booking::query()
            ->whereIn('status', self::PAID_STATUSES)
            ->whereNotNull('ending_soon_notified_at')
            ->whereNull('subscription_ended_notified_at')
            ->where('ending_soon_notified_at', '>=', now()->subDays(self::TRACKING_DAYS))
            ->whereNotExists(fn ($q) => $q->from('subscription_renewals')->whereColumn('subscription_renewals.booking_id', 'bookings.id'))
            ->whereExists($laterPaidExtension)
            ->chunkById(100, function ($bookings) use ($trackingStartedAt) {
                foreach ($bookings as $booking) {
                    $extension = Booking::query()
                        ->where('parent_booking_id', $booking->parent_booking_id ?? $booking->id)
                        ->where('id', '>', $booking->id)
                        ->where('created_at', '>=', $booking->ending_soon_notified_at)
                        ->where('created_at', '>=', $trackingStartedAt)
                        ->whereIn('status', self::PAID_STATUSES)
                        ->oldest('id')
                        ->first();

                    if (! $extension) {
                        continue;
                    }

                    // نهاية آخر جلسة لهذا الحجز وحده — نهاية السلسلة صارت جلسات التمديد القادمة
                    $ownEnd = ClassSession::query()
                        ->where('status', '!=', 'cancelled')
                        ->whereHas('attendees', fn ($a) => $a->where('booking_id', $booking->id))
                        ->selectRaw('MAX(DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE)) as last_end')
                        ->value('last_end');

                    $record = SubscriptionRenewal::firstOrCreate(['booking_id' => $booking->id], [
                        'student_id' => $booking->student_id,
                        'teacher_id' => $booking->teacher_id,
                        'package_id' => $booking->package_id,
                        'ended_at' => $ownEnd ? Carbon::parse($ownEnd) : $extension->created_at,
                        'watch_from' => Carbon::parse($booking->ending_soon_notified_at),
                    ]);

                    if ($record->renewed_at === null) {
                        $this->markRenewed($record, $extension);
                    }
                }
            });
    }

    /**
     * رابط التجديد: صفحة الاشتراك في لوحة الطالب حيث يمدّده بنفس السعر والمعلم إن كان قابلاً
     * للتمديد (فردي مدفوع، ضمن المهلة)، وإلا صفحة المعلم مع فتح الباقة نفسها مباشرة. حساب الأخ
     * لا يرى لوحة أخيه، فيأخذ صفحة المعلم. قبل الانتهاء لا يُفتح دروار الباقة — الاشتراك فيها
     * من جديد ممنوع ما دام القائم مفتوحاً.
     */
    public function linkFor(Booking $booking, ?User $recipient, bool $beforeEnd = false): string
    {
        $root = $booking->parent_booking_id ? ($booking->parent ?? $booking) : $booking;

        if ($recipient && $recipient->id === $booking->student?->user_id && $this->bookings->canExtend($root)) {
            return frontend_url("/dashboard/student/packages/booking-{$root->id}");
        }

        $path = "/teacher/{$booking->teacher_id}";

        return frontend_url($beforeEnd || ! $booking->package_id ? $path : "{$path}?openPackage={$booking->package_id}#packages");
    }

    /**
     * الجلسات التي حضرها الطالب فعلاً في سلسلة الاشتراك — لسطر "attended N sessions". انتهى موعدها،
     * بلا إلغاء ولا غياب معلم أو طالب (حالةً أو نتيجةَ حضور أو سطرَ حضور)، والجلسة التي لها تعويضية
     * تُحتسب تعويضيتها بدلها (نفس SessionService::syncBookingUsage) — فلا تُعدّ جلسة مرتين.
     */
    public function heldSessionsCount(Booking $booking): int
    {
        return SessionAttendee::query()
            ->whereIn('booking_id', $booking->paidChainIds(self::PAID_STATUSES))
            ->whereNotIn('attendance', ['absent', 'excused'])
            ->whereHas('session', fn ($s) => $s
                ->whereNotIn('status', ['cancelled', 'no_show_teacher', 'no_show_student'])
                ->where(fn ($o) => $o->whereNull('attendance_outcome')
                    ->orWhereNotIn('attendance_outcome', [ClassSession::OUTCOME_TEACHER_ABSENT, ClassSession::OUTCOME_STUDENT_NO_SHOW]))
                ->whereRaw('DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE) <= ?', [now()])
                ->whereDoesntHave('makeupSessions'))
            ->count();
    }

    /** حساب الطالب، أو الحساب الأساسي إن كان حساب أخ بلا بريد (لا بريد منفصل لولي الأمر) */
    public function recipientFor(Booking $booking): ?User
    {
        $user = $booking->student?->user;

        if (! $user) {
            return null;
        }

        return $user->email ? $user : $user->primaryAccount;
    }

    private function isDue(Carbon $endedAt, int $days, Carbon $now): bool
    {
        if ($days === 0) {
            return false;
        }

        $dueAt = $endedAt->clone()->addDays($days);

        return $dueAt->lte($now) && $dueAt->clone()->addDays(self::CATCH_UP_DAYS)->gte($now);
    }

    private function sendReminder(SubscriptionRenewal $record, Booking $booking): bool
    {
        // يُعلَّم أولاً — فشل إرسال لا يعيده كل دورة
        $claimed = SubscriptionRenewal::whereKey($record->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]);
        $recipient = $this->recipientFor($booking);

        if (! $claimed || ! $recipient) {
            return false;
        }

        try {
            $this->notifications->send($recipient, new RenewalReminder(
                $booking->id,
                $booking->student?->user?->name ?? '',
                $booking->teacher?->user?->name ?? '',
                $booking->package?->title ?? '',
                $this->heldSessionsCount($booking),
                $this->linkFor($booking, $recipient),
            ), 'booking.renewal_reminder');

            return true;
        } catch (Throwable $e) {
            Log::error('فشل إرسال تذكير تجديد الاشتراك', ['subscription_renewal_id' => $record->id, 'exception' => $e->getMessage()]);

            return false;
        }
    }

    private function alertAdmins(Collection $admins, SubscriptionRenewal $record, Booking $booking): bool
    {
        $claimed = SubscriptionRenewal::whereKey($record->id)->whereNull('admin_alerted_at')->update(['admin_alerted_at' => now()]);

        if (! $claimed) {
            return false;
        }

        $student = $booking->student;
        $delivered = false;

        foreach ($admins as $admin) {
            try {
                // نسخة لكل مستلم — TracksNotificationLog يحفظ أرقام سجلاته على الكائن نفسه
                $this->notifications->send($admin, new RenewalFollowUpDue(
                    $record->id,
                    $booking->student_id,
                    $student?->user?->name ?? '',
                    $student?->user?->phone ?: $student?->guardian_phone,
                    $booking->package?->title ?? '',
                    $booking->teacher?->user?->name ?? '',
                    $record->ended_at,
                ), 'booking.renewal_follow_up_due');

                $delivered = true;
            } catch (Throwable $e) {
                Log::error('فشل إرسال تنبيه عدم التجديد للأدمن', [
                    'subscription_renewal_id' => $record->id,
                    'admin_id' => $admin->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $delivered;
    }

    private function markRenewed(SubscriptionRenewal $record, Booking $renewal): void
    {
        $at = $renewal->created_at;

        $record->update([
            'follow_up_status' => SubscriptionRenewal::STATUS_RENEWED,
            'renewed_booking_id' => $renewal->id,
            'renewed_at' => $at,
            'renewed_after' => match (true) {
                $record->admin_alerted_at !== null && $at->gte($record->admin_alerted_at) => SubscriptionRenewal::AFTER_ADMIN_ALERT,
                $record->reminder_sent_at !== null && $at->gte($record->reminder_sent_at) => SubscriptionRenewal::AFTER_REMINDER,
                $at->gte($record->ended_at) => SubscriptionRenewal::AFTER_ENDED,
                default => SubscriptionRenewal::AFTER_LAST_SESSION,
            },
        ]);
    }

    private function lastSessionEnd(Booking $booking): ?Carbon
    {
        $end = $this->chainSessions($booking)
            ->selectRaw('MAX(DATE_ADD(scheduled_at, INTERVAL duration_min MINUTE)) as last_end')
            ->value('last_end');

        return $end ? Carbon::parse($end) : null;
    }

    private function chainSessions(Booking $booking)
    {
        return ClassSession::query()
            ->where('status', '!=', 'cancelled')
            ->whereHas('attendees', fn ($a) => $a->whereIn('booking_id', $booking->paidChainIds(self::PAID_STATUSES)));
    }
}
