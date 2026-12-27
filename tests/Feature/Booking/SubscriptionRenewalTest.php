<?php

namespace Tests\Feature\Booking;

use App\Exports\SubscriptionRenewalsExport;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Package;
use App\Models\SessionAttendee;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubscriptionRenewal;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\BookingSubscriptionEnded;
use App\Notifications\RenewalFollowUpDue;
use App\Notifications\RenewalReminder;
use App\Notifications\SubscriptionEndingSoon;
use App\Notifications\SubscriptionLastSession;
use App\Notifications\TeacherLastSessionNudge;
use App\Services\SubscriptionEndedNotificationService;
use App\Services\SubscriptionEndingSoonNotificationService;
use App\Services\SubscriptionRenewalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * تسلسل تجديد الاشتراك (بريد + جرس): بقيت جلسة → الطالب والمعلم والأدمن، الانتهاء → بريد الطالب
 * وصف متابعة، بعد 3 أيام → تذكير الطالب، بعد 7 → تنبيه الأدمن. أي حجز جديد يوقفه.
 */
class SubscriptionRenewalTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_and_teacher_are_notified_when_one_session_is_left(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        [$booking, $student, $teacher] = $this->createBooking(sessions: 2);
        $this->addSession($booking, now()->subDays(2));
        $last = $this->addSession($booking, now()->addDays(2));

        $this->assertSame(1, app(SubscriptionEndingSoonNotificationService::class)->sendPending());

        Notification::assertSentTo($student->user, SubscriptionLastSession::class, function ($notification, $channels, $notifiable) use ($booking, $last) {
            $data = $notification->toArray($notifiable);

            return $channels === ['mail', 'database']
                && $data['heldSessions'] === 1
                && $data['lastSessionAt'] === $last->scheduled_at->toIso8601String()
                && $notification->toMail($notifiable)->actionUrl === frontend_url("/dashboard/student/packages/booking-{$booking->id}");
        });
        Notification::assertSentTo($teacher->user, TeacherLastSessionNudge::class, fn ($n, $channels) => $channels === ['mail', 'database']);
        Notification::assertSentTo($admin, SubscriptionEndingSoon::class);
    }

    public function test_trial_packages_are_outside_the_renewal_sequence(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        [$booking, $student, $teacher] = $this->createBooking(sessions: 2, trial: true);
        $this->addSession($booking, now()->subDays(2));
        $last = $this->addSession($booking, now()->addHour());

        app(SubscriptionEndingSoonNotificationService::class)->sendPending();
        Notification::assertSentTo($admin, SubscriptionEndingSoon::class);
        Notification::assertNotSentTo($student->user, SubscriptionLastSession::class);
        Notification::assertNotSentTo($teacher->user, TeacherLastSessionNudge::class);

        $this->travelTo($last->scheduled_at->clone()->addMinutes(70));
        $this->assertSame(1, app(SubscriptionEndedNotificationService::class)->sendPending());
        Notification::assertSentTo($student->user, BookingSubscriptionEnded::class);
        $this->assertSame(0, SubscriptionRenewal::count());
    }

    public function test_ending_records_a_follow_up_row_from_the_last_session_end(): void
    {
        Notification::fake();
        [$booking] = $this->createBooking();
        $last = $this->addSession($booking, now()->subMinutes(90));

        app(SubscriptionEndedNotificationService::class)->sendPending();

        $renewal = SubscriptionRenewal::sole();
        $this->assertSame($booking->id, $renewal->booking_id);
        $this->assertSame(SubscriptionRenewal::STATUS_NEW, $renewal->follow_up_status);
        $this->assertTrue($renewal->ended_at->equalTo($last->scheduled_at->clone()->addMinutes(60)));
    }

    public function test_booking_after_the_last_session_notice_skips_the_ended_email(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking(sessions: 2);
        $this->addSession($booking, now()->subDays(2));
        $last = $this->addSession($booking, now()->addHour());
        app(SubscriptionEndingSoonNotificationService::class)->sendPending();

        $this->travel(10)->minutes();
        $next = $this->createBooking(student: $student, subjectId: $booking->package->subject_id)[0];

        $this->travelTo($last->scheduled_at->clone()->addMinutes(70));
        $this->assertSame(0, app(SubscriptionEndedNotificationService::class)->sendPending());

        Notification::assertNotSentTo($student->user, BookingSubscriptionEnded::class);
        $renewal = SubscriptionRenewal::sole();
        $this->assertSame(SubscriptionRenewal::STATUS_RENEWED, $renewal->follow_up_status);
        $this->assertSame($next->id, $renewal->renewed_booking_id);
        $this->assertSame(SubscriptionRenewal::AFTER_LAST_SESSION, $renewal->renewed_after);
    }

    public function test_student_is_reminded_once_after_three_days(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking();
        $this->addSession($booking, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        $service = app(SubscriptionRenewalService::class);

        $this->travel(2)->days();
        $this->assertSame(0, $service->sendPending());

        $this->travel(1)->days();
        $this->travel(1)->hours();
        $this->assertSame(1, $service->sendPending());
        Notification::assertSentTo($student->user, RenewalReminder::class, fn ($n, $channels) => $channels === ['mail', 'database']);

        $this->travel(2)->hours();
        $this->assertSame(0, $service->sendPending());
        Notification::assertSentToTimes($student->user, RenewalReminder::class, 1);
    }

    public function test_a_new_booking_stops_the_reminders_and_is_attributed(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking();
        $this->addSession($booking, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();

        $this->travel(1)->days();
        // عند معلم آخر — يكفي
        $this->createBooking(student: $student, subjectId: $booking->package->subject_id);

        $this->travel(3)->days();
        $this->assertSame(0, app(SubscriptionRenewalService::class)->sendPending());

        Notification::assertNotSentTo($student->user, RenewalReminder::class);
        $renewal = SubscriptionRenewal::sole();
        $this->assertSame(SubscriptionRenewal::STATUS_RENEWED, $renewal->follow_up_status);
        $this->assertSame(SubscriptionRenewal::AFTER_ENDED, $renewal->renewed_after);
    }

    public function test_booking_another_subject_does_not_stop_the_reminder(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking();
        $this->addSession($booking, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();

        $this->travel(1)->days();
        $this->createBooking(student: $student);

        $this->travel(2)->days();
        $this->travel(1)->hours();
        $this->assertSame(1, app(SubscriptionRenewalService::class)->sendPending());
        Notification::assertSentTo($student->user, RenewalReminder::class);
        $this->assertSame(SubscriptionRenewal::STATUS_NEW, SubscriptionRenewal::sole()->follow_up_status);
    }

    public function test_expired_unpaid_booking_does_not_count_as_renewal(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking();
        $this->addSession($booking, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();

        $this->travel(1)->days();
        $unpaid = $this->createBooking(student: $student, status: 'pending_payment', subjectId: $booking->package->subject_id)[0];
        $unpaid->update(['hold_expires_at' => now()->addMinutes(15)]);

        $this->travel(2)->days();
        $this->travel(1)->hours();
        $this->assertSame(1, app(SubscriptionRenewalService::class)->sendPending());
        Notification::assertSentTo($student->user, RenewalReminder::class);
    }

    public function test_admins_are_alerted_after_seven_days_only_while_not_followed_up(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        [$first] = $this->createBooking();
        [$second] = $this->createBooking();
        $this->addSession($first, now()->subMinutes(90));
        $this->addSession($second, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();

        SubscriptionRenewal::where('booking_id', $second->id)->update(['follow_up_status' => SubscriptionRenewal::STATUS_CONTACTED]);

        $this->travel(7)->days();
        $this->travel(1)->hours();
        app(SubscriptionRenewalService::class)->sendPending();

        Notification::assertSentToTimes($admin, RenewalFollowUpDue::class, 1);
        $this->assertNotNull(SubscriptionRenewal::where('booking_id', $first->id)->value('admin_alerted_at'));
        $this->assertNull(SubscriptionRenewal::where('booking_id', $second->id)->value('admin_alerted_at'));
    }

    public function test_not_interested_stops_the_student_reminder(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking();
        $this->addSession($booking, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        SubscriptionRenewal::query()->update(['follow_up_status' => SubscriptionRenewal::STATUS_NOT_INTERESTED]);

        $this->travel(3)->days();
        $this->travel(1)->hours();
        $this->assertSame(0, app(SubscriptionRenewalService::class)->sendPending());
        Notification::assertNotSentTo($student->user, RenewalReminder::class);
    }

    public function test_missed_stages_are_not_sent_late(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking();
        $this->addSession($booking, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();

        // الميزة معطلة أو الـ job متوقف أسابيع — لا تذكير متأخر بعد ذلك
        $this->travel(20)->days();
        $this->assertSame(0, app(SubscriptionRenewalService::class)->sendPending());
        Notification::assertNotSentTo($student->user, RenewalReminder::class);
    }

    public function test_disabled_setting_stops_reminders_but_still_detects_renewals(): void
    {
        Notification::fake();
        $this->setSetting('renewal_reminders_enabled', '0', 'boolean');
        [$booking, $student, $teacher] = $this->createBooking(sessions: 2);
        $this->addSession($booking, now()->subDays(2));
        $last = $this->addSession($booking, now()->addHour());

        app(SubscriptionEndingSoonNotificationService::class)->sendPending();
        Notification::assertNotSentTo($student->user, SubscriptionLastSession::class);
        Notification::assertNotSentTo($teacher->user, TeacherLastSessionNudge::class);

        $this->travelTo($last->scheduled_at->clone()->addMinutes(70));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        // بريد الانتهاء نفسه يُرسَل دائماً
        Notification::assertSentTo($student->user, BookingSubscriptionEnded::class);

        $this->travel(3)->days();
        $this->travel(1)->hours();
        $this->assertSame(0, app(SubscriptionRenewalService::class)->sendPending());
        Notification::assertNotSentTo($student->user, RenewalReminder::class);

        $this->createBooking(student: $student, subjectId: $booking->package->subject_id);
        $this->travel(1)->hours();
        app(SubscriptionRenewalService::class)->sendPending();
        $this->assertSame(SubscriptionRenewal::STATUS_RENEWED, SubscriptionRenewal::sole()->follow_up_status);
    }

    public function test_sibling_recipient_gets_the_teacher_page_with_the_same_package(): void
    {
        Notification::fake();
        $primary = User::factory()->student()->create();
        $siblingUser = User::factory()->student()->create(['email' => null, 'primary_user_id' => $primary->id]);
        $sibling = Student::create(['user_id' => $siblingUser->id, 'education_type' => 'school']);
        [$booking] = $this->createBooking(student: $sibling);
        $this->addSession($booking, now()->subMinutes(90));

        app(SubscriptionEndedNotificationService::class)->sendPending();

        Notification::assertSentTo($primary, BookingSubscriptionEnded::class, fn ($notification, $channels, $notifiable) => $notification->toMail($notifiable)->actionUrl
            === frontend_url("/teacher/{$booking->teacher_id}?openPackage={$booking->package_id}#packages"));
    }

    public function test_admin_lists_one_row_per_student_with_renewals_by_subject(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        [$renewedBooking, $renewedStudent] = $this->createBooking();
        [$openBooking] = $this->createBooking();
        [$otherSubjectBooking, $otherSubjectStudent] = $this->createBooking();
        foreach ([$renewedBooking, $openBooking, $otherSubjectBooking] as $booking) {
            $this->addSession($booking, now()->subMinutes(90));
        }
        app(SubscriptionEndedNotificationService::class)->sendPending();

        $this->travel(1)->days();
        // نفس المادة عند معلم آخر = تجديد، ومادة أخرى لا تجدّد المادة المنتهية (وتظهر اشتراكاً جارياً)
        $this->createBooking(student: $renewedStudent, subjectId: $renewedBooking->package->subject_id);
        $physics = $this->createBooking(student: $otherSubjectStudent)[0];
        $this->addSession($physics, now()->addDays(2));
        app(SubscriptionRenewalService::class)->sendPending();

        // وكذلك الإشعارات: حجز مادة أخرى لا يوقف تذكير المادة المنتهية
        $this->assertSame(SubscriptionRenewal::STATUS_NEW, SubscriptionRenewal::where('booking_id', $otherSubjectBooking->id)->value('follow_up_status'));
        $this->withToken($admin->createToken('t')->plainTextToken);

        // بانتظار المتابعة أولاً — الطالب الذي حجز مادة أخرى لم يجدّد مادته
        $this->getJson('/api/admin/subscription-renewals')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.student.id', $renewedStudent->id)
            ->assertJsonPath('data.2.follow_up_status', 'renewed')
            ->assertJsonPath('data.2.subjects.0.renewed', true);

        $this->getJson("/api/admin/subscription-renewals?status=pending&active=with")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student.id', $otherSubjectStudent->id)
            ->assertJsonPath('data.0.follow_up_status', 'new')
            ->assertJsonPath('data.0.subjects.0.renewed', false)
            ->assertJsonPath('data.0.active_subscriptions.0.booking_id', $physics->id);

        $this->getJson('/api/admin/subscription-renewals?status=pending&active=without')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.active_subscriptions', []);

        $this->patchJson("/api/admin/subscription-renewals/students/{$otherSubjectStudent->id}", ['follow_up_status' => 'contacted', 'note' => 'سيرد غداً'])
            ->assertOk()
            ->assertJsonPath('data.follow_up_status', 'contacted')
            ->assertJsonPath('data.note', 'سيرد غداً')
            ->assertJsonPath('data.followed_up_by', $admin->name);

        $this->patchJson("/api/admin/subscription-renewals/students/{$renewedStudent->id}", ['follow_up_status' => 'not_interested'])
            ->assertUnprocessable();

        $this->patchJson("/api/admin/subscription-renewals/students/{$otherSubjectStudent->id}", ['follow_up_status' => 'renewed'])
            ->assertUnprocessable();

        $this->getJson('/api/admin/subscription-renewals/stats')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.renewed', 1)
            ->assertJsonPath('data.pending', 2)
            ->assertJsonPath('data.renewed_after.ended', 1);

        // التصدير بنفس فلاتر القائمة
        Excel::fake();
        $this->get('/api/admin/subscription-renewals/export?status=renewed')->assertOk();
        Excel::assertDownloaded('subscription-renewals.xlsx', function (SubscriptionRenewalsExport $export) use ($renewedStudent) {
            $rows = $export->sheets()[0]->array();

            return count($rows) === 2
                && $rows[0][0] === $renewedStudent->user->name
                && str_ends_with($rows[0][3], 'جدّد')
                && $rows[0][9] === 'جدّد';
        });
    }

    public function test_student_with_two_ended_subjects_appears_once(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        [$math, $student] = $this->createBooking();
        $physics = $this->createBooking(student: $student)[0];
        $this->addSession($math, now()->subDays(1));
        $this->addSession($physics, now()->subMinutes(90));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        $this->assertSame(2, SubscriptionRenewal::count());

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->getJson('/api/admin/subscription-renewals')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(2, 'data.0.subjects');

        // الحالة للطالب: تُحفظ على صفّي المادتين — "لا يرغب" توقف تذكيراتهما كما كانت
        $this->patchJson("/api/admin/subscription-renewals/students/{$student->id}", ['follow_up_status' => 'not_interested'])->assertOk();
        $this->assertSame(2, SubscriptionRenewal::where('follow_up_status', 'not_interested')->count());
    }

    public function test_attended_count_skips_absences_and_sessions_replaced_by_a_makeup(): void
    {
        [$booking] = $this->createBooking(sessions: 4);
        $this->addSession($booking, now()->subDays(4));
        // غاب المعلم فأُنشئت تعويضية — تُحتسب التعويضية وحدها
        $missed = $this->addSession($booking, now()->subDays(3), 'completed');
        $missed->update(['attendance_outcome' => ClassSession::OUTCOME_TEACHER_ABSENT]);
        $this->addSession($booking, now()->subDays(2))->update(['makeup_for_session_id' => $missed->id]);
        $this->addSession($booking, now()->subDays(2), 'no_show_teacher');
        // غياب الطالب
        $absent = $this->addSession($booking, now()->subDay());
        SessionAttendee::where('class_session_id', $absent->id)->update(['attendance' => 'absent']);
        // قادمة
        $this->addSession($booking, now()->addDay());

        $this->assertSame(2, app(SubscriptionRenewalService::class)->heldSessionsCount($booking));
    }

    public function test_teacher_is_not_nudged_for_group_packages(): void
    {
        Notification::fake();
        [$booking, $student, $teacher] = $this->createBooking(sessions: 2, format: 'group');
        $this->addSession($booking, now()->subDays(2));
        $this->addSession($booking, now()->addDays(2));

        app(SubscriptionEndingSoonNotificationService::class)->sendPending();

        Notification::assertSentTo($student->user, SubscriptionLastSession::class);
        Notification::assertNotSentTo($teacher->user, TeacherLastSessionNudge::class);
    }

    public function test_extension_before_the_last_session_ends_counts_as_a_renewal(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking(sessions: 2);
        $this->addSession($booking, now()->subDays(2));
        $last = $this->addSession($booking, now()->addHours(5));
        app(SubscriptionEndingSoonNotificationService::class)->sendPending();

        $this->travel(10)->minutes();
        $extension = Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'parent_booking_id' => $booking->id,
            'student_id' => $student->id,
            'teacher_id' => $booking->teacher_id,
            'package_id' => $booking->package_id,
            'amount_paid' => 320,
            'teacher_amount' => 200,
            'platform_amount' => 120,
            'margin_percent_snapshot' => 60,
            'sessions_total' => 2,
            'sessions_remaining' => 2,
            'status' => 'confirmed',
        ]);
        $this->addSession($extension, now()->addDays(3));

        // الاشتراك لم ينتهِ — لا بريد انتهاء ولا صف منه
        $this->travelTo($last->scheduled_at->clone()->addMinutes(70));
        $this->assertSame(0, app(SubscriptionEndedNotificationService::class)->sendPending());
        $this->assertSame(0, SubscriptionRenewal::count());

        app(SubscriptionRenewalService::class)->sendPending();
        app(SubscriptionRenewalService::class)->sendPending();

        $renewal = SubscriptionRenewal::sole();
        $this->assertSame($booking->id, $renewal->booking_id);
        $this->assertSame(SubscriptionRenewal::STATUS_RENEWED, $renewal->follow_up_status);
        $this->assertSame($extension->id, $renewal->renewed_booking_id);
        $this->assertSame(SubscriptionRenewal::AFTER_LAST_SESSION, $renewal->renewed_after);
        $this->assertTrue($renewal->ended_at->equalTo($last->scheduled_at->clone()->addMinutes(60)));
        Notification::assertNotSentTo($student->user, BookingSubscriptionEnded::class);
    }

    public function test_extensions_before_launch_are_not_recorded(): void
    {
        Notification::fake();
        [$booking, $student] = $this->createBooking(sessions: 2);
        $this->addSession($booking, now()->subDays(2));
        $this->addSession($booking, now()->addHours(5));
        app(SubscriptionEndingSoonNotificationService::class)->sendPending();

        $this->travel(10)->minutes();
        $extension = $this->createBooking(student: $student, subjectId: $booking->package->subject_id)[0];
        $extension->update(['parent_booking_id' => $booking->id, 'teacher_id' => $booking->teacher_id, 'package_id' => $booking->package_id]);

        // النشر بعد هذا التمديد — لا صف له، وإلا تضخّمت نسبة التجديد
        $this->setSetting('renewal_tracking_started_at', now()->addMinute()->utc()->toDateTimeString(), 'string');
        app(SubscriptionRenewalService::class)->sendPending();

        $this->assertSame(0, SubscriptionRenewal::count());
    }

    public function test_backfill_records_past_subscriptions_without_sending_anything(): void
    {
        Notification::fake();
        User::factory()->admin()->create();
        [$past, $student] = $this->createBooking();
        $this->addSession($past, now()->subDays(20));
        [$renewedPast, $renewer] = $this->createBooking();
        $this->addSession($renewedPast, now()->subDays(30));
        $this->travel(-25)->days();
        $next = $this->createBooking(student: $renewer, subjectId: $renewedPast->package->subject_id)[0];
        $this->travelBack();
        // ما زالت مواعيد رسائله قائمة، والتجربة خارج المتابعة، والأقدم من --days خارج النطاق
        $this->addSession($this->createBooking()[0], now()->subDays(5));
        $this->addSession($this->createBooking(trial: true)[0], now()->subDays(20));
        $this->addSession($this->createBooking()[0], now()->subDays(100));

        $this->artisan('renewals:backfill')->assertSuccessful();

        $this->assertSame(2, SubscriptionRenewal::count());
        $record = SubscriptionRenewal::where('booking_id', $past->id)->sole();
        $this->assertSame(SubscriptionRenewal::STATUS_NEW, $record->follow_up_status);
        $this->assertSame($student->id, $record->student_id);
        $renewed = SubscriptionRenewal::where('booking_id', $renewedPast->id)->sole();
        $this->assertSame(SubscriptionRenewal::STATUS_RENEWED, $renewed->follow_up_status);
        $this->assertSame($next->id, $renewed->renewed_booking_id);
        $this->assertSame(SubscriptionRenewal::AFTER_ENDED, $renewed->renewed_after);

        // ولا رسالة لاحقاً من job الساعة، والتكرار لا يضيف شيئاً
        $this->assertSame(0, app(SubscriptionRenewalService::class)->sendPending());
        $this->artisan('renewals:backfill')->assertSuccessful();
        $this->assertSame(2, SubscriptionRenewal::count());
        Notification::assertNothingSent();
    }

    public function test_non_admins_cannot_access_the_renewals_list(): void
    {
        $teacher = User::factory()->teacher()->create();

        $this->withToken($teacher->createToken('t')->plainTextToken)
            ->getJson('/api/admin/subscription-renewals')
            ->assertForbidden();
    }

    /**
     * @return array{0: Booking, 1: Student, 2: Teacher}
     */
    private function createBooking(int $sessions = 1, bool $trial = false, ?Student $student = null, string $status = 'confirmed', string $format = 'individual', ?int $subjectId = null): array
    {
        $teacher = Teacher::create(['user_id' => User::factory()->teacher()->create()->id, 'teacher_type' => 'school', 'status' => 'verified']);
        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة اختبار',
            'subject_id' => $subjectId ?? Subject::create(['code' => 's-'.uniqid(), 'name_ar' => 'رياضيات'])->id,
            'session_format' => $format,
            'capacity' => $format === 'group' ? 10 : 1,
            'sessions_count' => $sessions,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 160 * $sessions,
            'platform_revenue' => 60 * $sessions,
            'status' => 'active',
            'is_trial' => $trial,
            'approved_at' => now(),
        ]);

        $student ??= Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);

        $booking = Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'package_id' => $package->id,
            'amount_paid' => 160 * $sessions,
            'teacher_amount' => 100 * $sessions,
            'platform_amount' => 60 * $sessions,
            'margin_percent_snapshot' => 60,
            'sessions_total' => $sessions,
            'sessions_remaining' => $sessions,
            'status' => $status,
        ]);

        return [$booking, $student, $teacher];
    }

    private function addSession(Booking $booking, $scheduledAt, string $status = 'scheduled'): ClassSession
    {
        $session = ClassSession::create([
            'booking_id' => $booking->id,
            'teacher_id' => $booking->teacher_id,
            'sequence_no' => $booking->sessions()->count() + 1,
            'scheduled_at' => $scheduledAt,
            'duration_min' => 60,
            'status' => $status,
        ]);

        SessionAttendee::create([
            'class_session_id' => $session->id,
            'student_id' => $booking->student_id,
            'booking_id' => $booking->id,
            'attendance' => 'registered',
        ]);

        return $session;
    }

    private function setSetting(string $key, string $value, string $type): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'type' => $type, 'group' => 'booking', 'label_ar' => $key]);
        cache()->flush();
    }
}
