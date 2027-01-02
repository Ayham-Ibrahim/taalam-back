<?php

namespace Tests\Feature\Booking;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PayoutService;
use App\Services\PricingService;
use App\Notifications\BookingExtensionPaymentRequested;
use App\Notifications\BookingRequestReceived;
use App\Notifications\IndividualBookingConfirmed;
use App\Services\SubscriptionEndedNotificationService;
use App\Services\SubscriptionEndingSoonNotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BookingExtensionTest extends TestCase
{
    use RefreshDatabase;

    private Teacher $teacher;

    private User $teacherUser;

    private Package $package;

    private Student $student;

    private Carbon $firstDay;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();

        $this->teacherUser = User::factory()->teacher()->create();
        $this->teacher = Teacher::create(['user_id' => $this->teacherUser->id, 'teacher_type' => 'school', 'status' => 'verified']);
        $this->package = $this->createIndividualPackage(teacherPrice: 100, margin: 60, sessionsCount: 4);
        $this->student = Student::create([
            'user_id' => User::factory()->student()->create(['timezone' => 'UTC'])->id,
            'education_type' => 'school',
        ]);

        $this->firstDay = Carbon::now()->next(3);
        $this->package->schedules()->create(['day_of_week' => $this->firstDay->dayOfWeek]);
    }

    public function test_extension_is_priced_per_paid_session_and_continues_sequence(): void
    {
        $parent = $this->paidBooking();

        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));

        // فوري بلا موافقة المعلم: الجلسات حُجزت والتمديد بانتظار الدفع مباشرة
        // الأصلي: 640 للطالب، 400 للمعلم على 4 جلسات → جلسة واحدة = 160 / 100
        $this->assertSame('pending_payment', $extension->status);
        $this->assertSame($parent->id, $extension->parent_booking_id);
        $this->assertSame(1, $extension->sessions_total);
        $this->assertEquals(160.0, (float) $extension->amount_paid);
        $this->assertEquals(100.0, (float) $extension->teacher_amount);
        $this->assertEquals(60.0, (float) $extension->platform_amount);
        $this->assertSame([5], $extension->sessions->pluck('sequence_no')->all());
        $this->assertSame(1, $extension->payments()->where('status', 'pending')->count());

        app(BookingService::class)->confirmBooking($extension);

        $this->assertSame('confirmed', $extension->fresh()->status);
        // التمديد ليس مشتركاً جديداً في الباقة
        $this->assertSame(1, $this->package->fresh()->enrolled_count);
    }

    public function test_extension_uses_the_discounted_price_actually_paid(): void
    {
        $parent = $this->paidBooking(['amount_paid' => 480, 'teacher_amount' => 300, 'platform_amount' => 180, 'discount_amount' => 160]);

        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 2));

        $this->assertEquals(240.0, (float) $extension->amount_paid);
        $this->assertEquals(150.0, (float) $extension->teacher_amount);
        $this->assertEquals(90.0, (float) $extension->platform_amount);
        $this->assertNull($extension->coupon_id);
    }

    public function test_teacher_share_per_session_is_unchanged_in_payouts(): void
    {
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));
        app(BookingService::class)->confirmBooking($extension);

        $sessions = ClassSession::whereIn('booking_id', [$parent->id, $extension->id])->get();
        $values = app(PayoutService::class)->sessionValues($sessions);

        $this->assertCount(5, $values);
        foreach ($values as $value) {
            $this->assertEqualsWithDelta(100.0, $value, 0.001);
        }
    }

    public function test_subscription_ended_waits_for_the_last_paid_extension(): void
    {
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));
        app(BookingService::class)->confirmBooking($extension);

        // انتهت جلسات الأصلي الأربع وبقيت جلسة التمديد
        $this->travelTo($this->firstDay->copy()->addWeeks(3)->setTime(12, 0));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        $this->assertNull($parent->fresh()->subscription_ended_notified_at);
        $this->assertNull($extension->fresh()->subscription_ended_notified_at);

        // انتهت جلسة التمديد → الإشعار مرة واحدة على آخر حلقة
        $this->travelTo($this->firstDay->copy()->addWeeks(4)->setTime(12, 0));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        $this->assertNull($parent->fresh()->subscription_ended_notified_at);
        $this->assertNotNull($extension->fresh()->subscription_ended_notified_at);
    }

    public function test_disabled_package_can_still_be_extended_but_archived_cannot(): void
    {
        $parent = $this->paidBooking();
        $this->package->update(['status' => 'disabled']);

        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));
        $this->assertSame('pending_payment', $extension->status);

        $this->package->update(['status' => 'archived']);
        $this->assertRejected(fn () => app(BookingService::class)->requestExtension($parent->fresh(), $this->student, $this->slots(5, 1)));
    }

    public function test_busy_slots_of_a_disabled_package_stay_visible_to_its_subscriber_only(): void
    {
        $this->paidBooking();
        $this->package->update(['status' => 'disabled']);
        $url = "/api/packages/{$this->package->id}/busy-slots?date={$this->firstDay->toDateString()}&timezone=UTC";

        // المشترك يرى انشغال المعلم في نافذة التمديد — وجلسته الأولى نفسها مشغولة ذلك اليوم
        $this->actingAs(User::find($this->student->user_id))->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->forgetGuards()->actingAs($this->teacherUser)->getJson($url)->assertOk();

        $stranger = User::factory()->student()->create();
        Student::create(['user_id' => $stranger->id, 'education_type' => 'school']);
        $this->forgetGuards()->actingAs($stranger)->getJson($url)->assertNotFound();

        $this->package->update(['status' => 'archived']);
        $this->forgetGuards()->actingAs(User::find($this->student->user_id))->getJson($url)->assertNotFound();
    }

    /** guard sanctum يحفظ أول مستخدم حلّه — بين طلبات بمستخدمين مختلفين في نفس الاختبار */
    private function forgetGuards(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    public function test_teacher_sees_their_students_busy_times_with_other_teachers_but_no_one_else_does(): void
    {
        $this->paidBooking();

        // جلسة للطالب نفسه مع معلم آخر في يوم لا جلسات فيه لمعلمنا
        $otherTeacherUser = User::factory()->teacher()->create();
        $otherTeacher = Teacher::create(['user_id' => $otherTeacherUser->id, 'teacher_type' => 'school', 'status' => 'verified']);
        $day = $this->firstDay->copy()->addDays(2);
        $other = Booking::create([
            'reference' => 'BK-OTHER', 'student_id' => $this->student->id, 'teacher_id' => $otherTeacher->id,
            'package_id' => $this->createIndividualPackage(50, 60, 1)->id, 'amount_paid' => 80, 'teacher_amount' => 50,
            'platform_amount' => 30, 'margin_percent_snapshot' => 60, 'sessions_total' => 1, 'sessions_used' => 0, 'sessions_remaining' => 1, 'status' => 'confirmed',
        ]);
        $session = ClassSession::create(['teacher_id' => $otherTeacher->id, 'booking_id' => $other->id, 'sequence_no' => 1,
            'scheduled_at' => $day->copy()->setTime(12, 0), 'duration_min' => 60, 'status' => 'scheduled']);
        $session->attendees()->create(['student_id' => $this->student->id, 'booking_id' => $other->id, 'attendance' => 'registered']);

        $url = "/api/packages/{$this->package->id}/busy-slots?date={$day->toDateString()}&timezone=UTC&student_id={$this->student->id}";

        // معلم الطالب: يرى انشغاله (وقت فقط)
        $this->actingAs($this->teacherUser)->getJson($url)->assertOk()->assertJsonCount(1, 'data');

        // معلم لا علاقة له بالطالب: student_id يُتجاهل — لا كشف لجدول الطالب
        $stranger = User::factory()->teacher()->create();
        Teacher::create(['user_id' => $stranger->id, 'teacher_type' => 'school', 'status' => 'verified']);
        $this->forgetGuards()->actingAs($stranger)->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_extension_window_closes_days_after_the_last_session(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'booking_extension_window_days'], ['value' => '10', 'type' => 'integer', 'group' => 'booking']);
        Cache::flush();
        $parent = $this->paidBooking();

        $lastEnd = $this->firstDay->copy()->addWeeks(3)->setTime(11, 0);
        $this->assertTrue(app(BookingService::class)->extensionDeadline($parent)->eq($lastEnd->copy()->addDays(10)));

        $this->travelTo($lastEnd->copy()->addDays(11));
        $this->assertRejected(fn () => app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(6, 1)));
    }

    public function test_extension_sessions_do_not_push_the_extension_window(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'booking_extension_window_days'], ['value' => '10', 'type' => 'integer', 'group' => 'booking']);
        Cache::flush();
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 2));
        app(BookingService::class)->confirmBooking($extension);

        // آخر جلسة في الأصلي (الأسبوع 3) — لا جلسات التمديد (الأسبوع 5)
        $lastEnd = $this->firstDay->copy()->addWeeks(3)->setTime(11, 0);
        $this->assertTrue(app(BookingService::class)->extensionDeadline($parent)->eq($lastEnd->copy()->addDays(10)));
    }

    public function test_ending_soon_counts_sessions_across_the_whole_subscription(): void
    {
        User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));
        app(BookingService::class)->confirmBooking($extension);

        // بقيت جلستان (الرابعة من الأصلي + التمديد) — ليس "قرب الانتهاء" بعد
        $this->travelTo($this->firstDay->copy()->addWeeks(2)->setTime(12, 0));
        app(SubscriptionEndingSoonNotificationService::class)->sendPending();
        $this->assertNull($extension->fresh()->ending_soon_notified_at);

        // بقيت جلسة التمديد وحدها — تمديد بجلسة واحدة يُبلَّغ عنه
        $this->travelTo($this->firstDay->copy()->addWeeks(3)->setTime(12, 0));
        app(SubscriptionEndingSoonNotificationService::class)->sendPending();
        $this->assertNotNull($extension->fresh()->ending_soon_notified_at);
        $this->assertNull($parent->fresh()->ending_soon_notified_at);
    }

    public function test_an_earlier_extension_session_does_not_end_the_subscription(): void
    {
        $parent = $this->paidBooking();
        // جلسة التمديد يوم ثلاثاء قبل آخر جلستين من الأصلي
        $this->package->schedules()->create(['day_of_week' => $this->firstDay->copy()->addDay()->dayOfWeek]);
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, [
            ['date' => $this->firstDay->copy()->addWeeks(1)->addDay()->toDateString(), 'start_time' => '10:00'],
        ]);
        app(BookingService::class)->confirmBooking($extension);

        $this->travelTo($this->firstDay->copy()->addWeeks(1)->addDay()->setTime(12, 0));
        app(SubscriptionEndedNotificationService::class)->sendPending();
        $this->assertNull($extension->fresh()->subscription_ended_notified_at);
    }

    public function test_teacher_is_notified_once_the_extension_is_paid_not_asked_to_approve(): void
    {
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 2));

        Notification::assertNotSentTo($this->teacherUser, BookingRequestReceived::class);

        app(BookingService::class)->confirmBooking($extension);

        Notification::assertSentTo($this->teacherUser, IndividualBookingConfirmed::class, function (IndividualBookingConfirmed $n) {
            $data = $n->toArray($this->teacherUser);

            return $data['isExtension'] === true && $data['sessionsCount'] === 2;
        });
    }

    public function test_teacher_extends_a_students_subscription_and_the_student_is_asked_to_pay(): void
    {
        $parent = $this->paidBooking();
        $studentUser = User::find($this->student->user_id);

        $response = $this->actingAs($this->teacherUser)
            ->postJson("/api/bookings/{$parent->id}/extend-for-student", ['slots' => $this->slots(4, 2)])
            ->assertCreated();

        // بلا موافقة وسيطة: الجلسات أُنشئت والتمديد بانتظار دفع الطالب بنفس سعر الجلسة
        $extension = Booking::findOrFail($response->json('data.id'));
        $this->assertSame($parent->id, $extension->parent_booking_id);
        $this->assertSame('pending_payment', $extension->status);
        $this->assertEquals(320.0, (float) $extension->amount_paid);
        $this->assertSame([5, 6], $extension->sessions()->orderBy('sequence_no')->pluck('sequence_no')->all());
        $this->assertSame(1, $extension->payments()->where('status', 'pending')->count());

        Notification::assertSentTo($studentUser, BookingExtensionPaymentRequested::class, function (BookingExtensionPaymentRequested $n) use ($studentUser, $extension) {
            $data = $n->toArray($studentUser);

            return $data['bookingId'] === $extension->id && $data['sessionsCount'] === 2 && $data['amount'] === 320.0;
        });
    }

    public function test_pending_actions_show_the_extension_details_to_the_student(): void
    {
        $parent = $this->paidBooking();
        $this->actingAs($this->teacherUser)
            ->postJson("/api/bookings/{$parent->id}/extend-for-student", ['slots' => $this->slots(4, 2)])
            ->assertCreated();

        $row = collect($this->actingAs(User::find($this->student->user_id))
            ->getJson('/api/my-pending-actions')
            ->assertOk()
            ->json('data.awaiting_payment'))->firstWhere('is_extension', true);

        $this->assertSame($parent->id, $row['extension']['parent_id']);
        $this->assertSame(2, $row['extension']['sessions_count']);
        $this->assertEquals(160, $row['extension']['price_per_session']);
        $this->assertTrue($row['extension']['created_by_teacher']);
        $this->assertCount(2, $row['extension']['sessions']);
    }

    public function test_extension_times_are_the_students_wall_clock_converted_to_real_instants(): void
    {
        $parent = $this->paidBooking();
        User::whereKey($this->student->user_id)->update(['timezone' => 'Asia/Dubai']);
        $slotDate = $this->firstDay->copy()->addWeeks(4)->toDateString();

        $extension = app(BookingService::class)->requestExtension($parent->fresh(), $this->student->fresh(), [['date' => $slotDate, 'start_time' => '10:00']]);

        // 10:00 بتوقيت دبي (UTC+4) = 06:00 UTC — كل طرف يعرضها بتوقيته هو
        $expected = Carbon::parse("{$slotDate} 06:00", 'UTC');
        $this->assertTrue($extension->sessions->first()->scheduled_at->eq($expected));
        $this->assertSame([$expected->toIso8601String()], $extension->requested_starts_at);
    }

    public function test_only_the_bookings_teacher_can_extend_it_for_the_student(): void
    {
        $parent = $this->paidBooking();
        $otherTeacher = User::factory()->teacher()->create();
        Teacher::create(['user_id' => $otherTeacher->id, 'teacher_type' => 'school', 'status' => 'verified']);

        $this->actingAs($otherTeacher)
            ->postJson("/api/bookings/{$parent->id}/extend-for-student", ['slots' => $this->slots(4, 1)])
            ->assertForbidden();

        $this->actingAs(User::find($this->student->user_id))
            ->postJson("/api/bookings/{$parent->id}/extend-for-student", ['slots' => $this->slots(4, 1)])
            ->assertForbidden();
    }

    public function test_coupon_cannot_reprice_an_extension(): void
    {
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));

        $this->assertRejected(fn () => app(BookingService::class)->applyCoupon($extension, 'ANY'));
        $this->assertEquals(160.0, (float) $extension->fresh()->amount_paid);
    }

    public function test_booking_details_include_extensions_with_their_sessions(): void
    {
        $parent = $this->paidBooking();
        $extension = app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));

        $this->actingAs(User::find($this->student->user_id))
            ->getJson("/api/bookings/{$parent->id}")
            ->assertOk()
            ->assertJsonPath('data.extensions.0.id', $extension->id)
            ->assertJsonCount(1, 'data.extensions.0.attended_sessions')
            ->assertJsonPath('data.extensions.0.attended_sessions.0.sequence_no', 5);
    }

    public function test_only_one_pending_extension_at_a_time(): void
    {
        $parent = $this->paidBooking();
        app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(4, 1));

        $this->expectException(ValidationException::class);
        app(BookingService::class)->requestExtension($parent, $this->student, $this->slots(5, 1));
    }

    public function test_unpaid_or_trial_or_other_students_booking_cannot_be_extended(): void
    {
        $service = app(BookingService::class);

        $pending = $this->paidBooking(['status' => 'pending_payment']);
        $this->assertRejected(fn () => $service->requestExtension($pending, $this->student, $this->slots(4, 1)));

        $other = Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);
        $this->assertRejected(fn () => $service->requestExtension($this->paidBooking(), $other, $this->slots(4, 1)));

        $this->package->update(['is_trial' => true]);
        $this->assertRejected(fn () => $service->requestExtension($this->paidBooking(), $this->student, $this->slots(4, 1)));
    }

    public function test_extension_endpoint_is_for_the_booking_owner(): void
    {
        $parent = $this->paidBooking();

        $this->actingAs($this->teacherUser)
            ->postJson("/api/bookings/{$parent->id}/extend", ['slots' => $this->slots(4, 1)])
            ->assertForbidden();

        $this->actingAs(User::find($this->student->user_id))
            ->postJson("/api/bookings/{$parent->id}/extend", ['slots' => $this->slots(4, 1)])
            ->assertCreated()
            ->assertJsonPath('data.parent_booking_id', $parent->id);
    }

    private function assertRejected(callable $callback): void
    {
        try {
            $callback();
            $this->fail('كان يجب رفض التمديد');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    /** حجز أصلي مدفوع بجلساته الأربع */
    private function paidBooking(array $overrides = []): Booking
    {
        $service = app(BookingService::class);
        // الحجز الفردي فوري (بلا موافقة المعلم): الجلسات تُنشأ وينتقل للدفع مباشرة
        $booking = $service->requestIndividualBooking($this->student, $this->package, $this->slots(0, 4));
        $service->confirmBooking($booking);

        $booking->refresh()->update($overrides);

        return $booking->fresh();
    }

    private function slots(int $fromWeek, int $count): array
    {
        return collect(range($fromWeek, $fromWeek + $count - 1))
            ->map(fn (int $i) => ['date' => $this->firstDay->copy()->addWeeks($i)->toDateString(), 'start_time' => '10:00'])
            ->all();
    }

    private function createIndividualPackage(float $teacherPrice, float $margin, int $sessionsCount): Package
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);
        $computed = app(PricingService::class)->calculateStudentPrice($teacherPrice, $margin, $sessionsCount);

        return Package::create([
            'teacher_id' => $this->teacher->id,
            'title' => 'باقة فردية',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => $sessionsCount,
            'teacher_price' => $teacherPrice,
            'platform_margin_percent' => $margin,
            'student_price' => $computed['student_price'],
            'platform_revenue' => $computed['platform_revenue'],
            'status' => 'active',
            'approved_at' => now(),
        ]);
    }
}
