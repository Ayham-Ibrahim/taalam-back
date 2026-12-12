<?php

namespace Tests\Feature\Booking;

use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * الحجز الفوري بلا موافقة المعلم، وأوقات الباقة الفردية بنطاق أو ساعات محددة
 * (PackageAvailabilityService). كل المناطق UTC هنا كي تُقارن الساعات مباشرة.
 */
class InstantBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // اثنين 08:00 UTC — الأربعاء القادم بعد يومين، بعيداً عن مهلة التحضير ومداها
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_teacher_creates_package_with_range_and_fixed_hours_together(): void
    {
        [$teacher, $token] = $this->createVerifiedTeacher();

        $response = $this->as($token)->postJson('/api/packages', $this->packagePayload([
            ['day_of_week' => 3, 'type' => 'range', 'start_time' => '10:00', 'end_time' => '13:00'],
            ['day_of_week' => 3, 'type' => 'fixed', 'start_time' => '18:00'],
            ['day_of_week' => 5, 'type' => 'fixed', 'start_time' => '09:30'],
        ]));

        $response->assertStatus(201);
        $schedules = collect($response->json('data.schedules'))->sortBy(['day_of_week', 'start_time'])->values();

        $this->assertCount(3, $schedules);
        $this->assertSame('range', $schedules[0]['type']);
        $this->assertSame('13:00:00', $schedules[0]['end_time']);
        $this->assertSame('fixed', $schedules[1]['type']);
        $this->assertNull($schedules[1]['end_time']);
        $this->assertSame('fixed', $schedules[2]['type']);
    }

    public function test_range_shorter_than_a_session_is_rejected(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', $this->packagePayload([
            ['day_of_week' => 3, 'type' => 'range', 'start_time' => '10:00', 'end_time' => '10:30'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['schedules']);
    }

    public function test_range_bounds_must_be_on_the_half_hour(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', $this->packagePayload([
            ['day_of_week' => 3, 'type' => 'range', 'start_time' => '10:15', 'end_time' => '12:00'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['schedules']);
    }

    public function test_range_without_end_time_is_rejected(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', $this->packagePayload([
            ['day_of_week' => 3, 'type' => 'range', 'start_time' => '10:00'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['schedules.0.end_time']);
    }

    /** يوم بساعات مع يوم بلا ساعات يخلط مصدرين للساعات في باقة واحدة */
    public function test_mixing_days_with_and_without_hours_is_rejected(): void
    {
        [$teacher, $token] = $this->createVerifiedTeacher();
        $teacher->availabilitySlots()->create(['day_of_week' => 5]);

        $this->as($token)->postJson('/api/packages', $this->packagePayload([
            ['day_of_week' => 3, 'type' => 'fixed', 'start_time' => '10:00'],
            ['day_of_week' => 5],
        ]))->assertStatus(422)->assertJsonValidationErrors(['schedules']);
    }

    public function test_range_accepts_starts_on_the_step_and_rejects_others(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);

        // 12:00 آخر بداية تنتهي جلستها (60 د) داخل النطاق
        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '12:00'));
        $this->assertSame('pending_payment', $booking->status);
        $this->assertCount(1, $booking->sessions);

        $this->assertRejected($package, $this->slot('2026-12-09', '10:15'), 'ليست على خطوة 30 دقيقة');
        $this->assertRejected($package, $this->slot('2026-12-09', '12:30'), 'تنتهي بعد نهاية النطاق');
        $this->assertRejected($package, $this->slot('2026-12-10', '10:00'), 'يوم بلا أوقات');
    }

    public function test_fixed_hour_accepts_only_its_exact_start(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '18:00', 'end_time' => null]]);

        $this->assertRejected($package, $this->slot('2026-12-09', '18:30'), 'ليست الساعة المحددة');

        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '18:00'));
        $this->assertSame('pending_payment', $booking->status);
    }

    /** الأوقات بمنطقة المعلم وقت الإنشاء (schedule_timezone)، والطالب يرسل وقته المحلي */
    public function test_package_hours_are_matched_in_the_package_timezone(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '18:00', 'end_time' => null]], 'Asia/Riyadh');

        // 18:00 الرياض (UTC+3) = 15:00 UTC = 00:00 الخميس بطوكيو (UTC+9)
        $booking = app(BookingService::class)->requestIndividualBooking(
            $this->createStudent('Asia/Tokyo'), $package, $this->slot('2026-12-10', '00:00'),
        );

        $this->assertSame('2026-12-09 15:00:00', $booking->sessions->first()->scheduled_at->format('Y-m-d H:i:s'));
    }

    /** المواعيد تُفسَّر بالمنطقة المرسَلة صراحةً مع الطلب، وبلاها بمنطقة ملف الطالب */
    public function test_booking_uses_the_timezone_sent_with_the_request(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 1, 'start_time' => '14:00', 'end_time' => '20:00']], 'Asia/Damascus');
        $token = $this->createStudent('Asia/Dubai')->user->createToken('t')->plainTextToken;

        // 14:00 بتوقيت دبي = 13:00 دمشق — خارج النطاق
        $this->as($token)->postJson("/api/packages/{$package->id}/bookings/individual", ['slots' => $this->slot('2026-12-14', '14:00')])
            ->assertStatus(422);

        $this->as($token)->postJson("/api/packages/{$package->id}/bookings/individual", [
            'slots' => $this->slot('2026-12-14', '14:00'),
            'timezone' => 'Asia/Damascus',
        ])->assertStatus(201)->assertJsonPath('data.requested_timezone', 'Asia/Damascus');
    }

    public function test_slot_inside_the_min_notice_window_is_rejected(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '18:00']]);

        // الآن 08:00 الاثنين — 10:00 بعد ساعتين فقط (المهلة 3 ساعات)، 11:00 مقبولة
        $this->assertRejected($package, $this->slot('2026-12-07', '10:00'), 'داخل مهلة التحضير');

        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-07', '11:00'));
        $this->assertSame('pending_payment', $booking->status);
    }

    public function test_slot_beyond_max_advance_days_is_rejected(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);

        $this->assertRejected($package, $this->slot('2027-06-02', '10:00'), 'أبعد من 90 يوماً');
    }

    public function test_slot_during_teacher_blackout_is_rejected(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);
        $teacher->blackouts()->create(['start_date' => '2026-12-08', 'end_date' => '2026-12-10', 'reason' => 'سفر']);

        $this->assertRejected($package, $this->slot('2026-12-09', '10:00'), 'ضمن إجازة المعلم');

        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-16', '10:00'));
        $this->assertSame('pending_payment', $booking->status);
    }

    /** الموعد محجوز فوراً لأول طالب طوال مهلة الدفع — الثاني يُرفض بلا موافقة أحد */
    public function test_second_student_cannot_take_a_slot_held_by_a_pending_payment(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);

        app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '10:00'));

        $this->assertRejected($package, $this->slot('2026-12-09', '10:30'), 'متداخل مع موعد محجوز');
    }

    /** مهلة دفع انقضت ولم يحوّلها المجدول إلى expired بعد — الموعد لم يعد محجوزاً */
    public function test_lapsed_payment_hold_no_longer_blocks_the_slot(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);

        $first = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '10:00'));

        Carbon::setTestNow(now()->addMinutes(20));
        $this->assertSame('pending_payment', $first->fresh()->status);

        $second = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '10:00'));
        $this->assertSame('pending_payment', $second->status);

        // دفع الأول متأخراً — موعده ذهب لغيره، فلا يُؤكَّد (حجز مزدوج) بل يُبطَل للإدارة
        $confirmed = app(BookingService::class)->confirmBooking($first->fresh());
        $this->assertSame('expired', $confirmed->status);
    }

    /** دفع متأخر لموعد لم يأخذه أحد — يُؤكَّد كالمعتاد بدل ضياع ما دفعه الطالب */
    public function test_late_payment_is_confirmed_when_its_slots_are_still_free(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);

        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '10:00'));

        Carbon::setTestNow(now()->addMinutes(20));

        $this->assertSame('confirmed', app(BookingService::class)->confirmBooking($booking->fresh())->status);
    }

    public function test_student_cannot_hold_more_unpaid_bookings_than_the_limit(): void
    {
        $student = $this->createStudent();

        foreach (['10:00', '11:00', '12:00'] as $time) {
            [$teacher] = $this->createVerifiedTeacher();
            $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']]);
            app(BookingService::class)->requestIndividualBooking($student, $package, $this->slot('2026-12-09', $time));
        }

        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 4, 'start_time' => '10:00', 'end_time' => '13:00']]);

        try {
            app(BookingService::class)->requestIndividualBooking($student, $package, $this->slot('2026-12-10', '10:00'));
            $this->fail('يفترض رفض حجز رابع غير مدفوع');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('package', $e->errors());
        }
    }

    public function test_available_slots_lists_range_steps_and_fixed_hours_minus_busy_and_notice(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [
            ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '13:00'],
            ['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '12:00'],
            ['day_of_week' => 3, 'start_time' => '18:00', 'end_time' => null],
        ]);

        // 10:30 الأربعاء محجوز (حتى 11:30) — يُسقط 10:00 و10:30 و11:00 المتداخلة معه
        app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slot('2026-12-09', '10:30'));

        $response = $this->getJson("/api/packages/{$package->id}/available-slots?from=2026-12-07&to=2026-12-09&timezone=UTC");

        $response->assertOk()
            ->assertJsonPath('data.session_duration_minutes', 60)
            ->assertJsonPath('data.max_advance_days', 90);

        $slots = collect($response->json('data.slots'))->map(fn ($s) => "{$s['date']} {$s['start_time']}")->all();

        // الاثنين: الآن 08:00 ومهلة 3 ساعات → من 11:00، وآخر بداية 12:00 (تنتهي 13:00)
        $this->assertSame([
            '2026-12-07 11:00', '2026-12-07 11:30', '2026-12-07 12:00',
            '2026-12-09 18:00',
        ], $slots);
    }

    public function test_available_slots_are_returned_in_the_requested_timezone(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '18:00', 'end_time' => null]], 'Asia/Riyadh');

        $slots = $this->getJson("/api/packages/{$package->id}/available-slots?from=2026-12-09&to=2026-12-10&timezone=Asia/Tokyo")
            ->assertOk()->json('data.slots');

        $this->assertSame([['starts_at' => '2026-12-09T15:00:00+00:00', 'date' => '2026-12-10', 'start_time' => '00:00']], $slots);
    }

    public function test_available_slots_rejects_a_range_longer_than_a_month(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => '18:00', 'end_time' => null]]);

        $this->getJson("/api/packages/{$package->id}/available-slots?from=2026-12-07&to=2027-02-07")->assertStatus(422);
    }

    /** الباقة القديمة (أيام فقط) تُعرض من ساعات توفّر المعلم العامة */
    public function test_available_slots_for_a_day_only_package_use_teacher_availability_hours(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createPackage($teacher, [['day_of_week' => 3, 'start_time' => null, 'end_time' => null]]);
        $teacher->availabilityTimes()->create(['day_of_week' => 3, 'start_time' => '16:00', 'end_time' => '18:00']);

        $slots = collect($this->getJson("/api/packages/{$package->id}/available-slots?from=2026-12-09&to=2026-12-09&timezone=UTC")
            ->assertOk()->json('data.slots'))->pluck('start_time')->all();

        $this->assertSame(['16:00', '16:30', '17:00'], $slots);
    }

    private function assertRejected(Package $package, array $slots, string $why): void
    {
        try {
            app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $slots);
            $this->fail("يفترض رفض الموعد: {$why}");
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function slot(string $date, string $time): array
    {
        return [['date' => $date, 'start_time' => $time]];
    }

    private function packagePayload(array $schedules): array
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);

        return [
            'title' => 'باقة بأوقات',
            'description' => 'وصف',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 1,
            'teacher_price' => 100,
            'schedules' => $schedules,
        ];
    }

    /** @return array{0: Teacher, 1: string} */
    private function createVerifiedTeacher(): array
    {
        $teacherUser = User::factory()->teacher()->create(['timezone' => 'UTC']);
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'teacher_type' => 'school', 'status' => 'verified']);

        return [$teacher, $teacherUser->createToken('t')->plainTextToken];
    }

    private function createStudent(string $timezone = 'UTC'): Student
    {
        $user = User::factory()->student()->create(['timezone' => $timezone]);

        return Student::create(['user_id' => $user->id, 'education_type' => 'school']);
    }

    private function createPackage(Teacher $teacher, array $schedules, string $timezone = 'UTC'): Package
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);
        $computed = app(PricingService::class)->calculateStudentPrice(100, 60, 1);

        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة فردية',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 1,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => $computed['student_price'],
            'platform_revenue' => $computed['platform_revenue'],
            'schedule_timezone' => $timezone,
            'status' => 'active',
            'approved_at' => now(),
        ]);

        foreach ($schedules as $schedule) {
            $package->schedules()->create($schedule);
        }

        return $package;
    }
}
