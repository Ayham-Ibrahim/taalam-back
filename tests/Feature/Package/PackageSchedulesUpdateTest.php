<?php

namespace Tests\Feature\Package;

use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** تعديل أوقات باقة فردية معتمدة — الأوقات فقط، والحجوزات القائمة لا تتأثر */
class PackageSchedulesUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_teacher_updates_times_of_an_active_individual_package_without_touching_existing_bookings(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);
        $booking = app(BookingService::class)->requestIndividualBooking($this->student(), $package, [['date' => '2026-12-09', 'start_time' => '10:00']]);
        $sessionAt = $booking->sessions->first()->scheduled_at->toIso8601String();
        $priceBefore = $package->student_price;

        $this->as($token)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [
            ['day_of_week' => 4, 'type' => 'range', 'start_time' => '16:00', 'end_time' => '18:00'],
            ['day_of_week' => 4, 'type' => 'fixed', 'start_time' => '20:00'],
        ]])->assertOk()->assertJsonCount(2, 'data.schedules');

        $package->refresh();
        $this->assertSame('active', $package->status);
        $this->assertEquals($priceBefore, $package->student_price);
        $this->assertSame(['4|16:00:00|18:00:00', '4|20:00:00|'], $package->schedules->map(fn ($s) => "{$s->day_of_week}|{$s->start_time}|{$s->end_time}")->sort()->values()->all());

        // الحجز السابق على الأربعاء باقٍ كما هو رغم أن الأربعاء لم يعد ضمن الأوقات
        $this->assertSame($sessionAt, $booking->fresh()->sessions->first()->scheduled_at->toIso8601String());
        $this->assertSame('pending_payment', $booking->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'package.schedules_updated', 'model_id' => $package->id]);

        // الحجز الجديد يتبع الأوقات الجديدة
        $this->as($this->student()->user->createToken('t')->plainTextToken)
            ->postJson("/api/packages/{$package->id}/bookings/individual", ['slots' => [['date' => '2026-12-16', 'start_time' => '10:00']], 'timezone' => 'UTC'])
            ->assertStatus(422);
    }

    public function test_group_packages_cannot_be_updated_here(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['session_format' => 'group', 'capacity' => 5]);

        $this->as($token)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [
            ['day_of_week' => 4, 'type' => 'fixed', 'start_time' => '20:00'],
        ]])->assertStatus(422)->assertJsonValidationErrors(['package']);
    }

    public function test_campaign_packages_are_forbidden(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['audience' => Package::AUDIENCE_CAMPAIGN]);

        $this->as($token)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [
            ['day_of_week' => 4, 'type' => 'fixed', 'start_time' => '20:00'],
        ]])->assertForbidden();
    }

    public function test_another_teacher_is_forbidden(): void
    {
        [$teacher] = $this->teacher();
        [, $otherToken] = $this->teacher();
        $package = $this->package($teacher);

        $this->as($otherToken)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [
            ['day_of_week' => 4, 'type' => 'fixed', 'start_time' => '20:00'],
        ]])->assertForbidden();
    }

    public function test_draft_is_edited_through_the_package_form_not_here(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['status' => 'draft']);

        $this->as($token)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [
            ['day_of_week' => 4, 'type' => 'fixed', 'start_time' => '20:00'],
        ]])->assertStatus(422)->assertJsonValidationErrors(['status']);
    }

    public function test_only_times_are_accepted_and_invalid_ranges_are_rejected(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);

        $this->as($token)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [['day_of_week' => 4]]])
            ->assertStatus(422)->assertJsonValidationErrors(['schedules.0.type', 'schedules.0.start_time']);

        $this->as($token)->putJson("/api/packages/{$package->id}/schedules", ['schedules' => [
            ['day_of_week' => 4, 'type' => 'range', 'start_time' => '10:00', 'end_time' => '10:30'],
        ]])->assertStatus(422)->assertJsonValidationErrors(['schedules']);

        // فشل الحفظ لا يمسح الأوقات القديمة (معاملة واحدة)
        $this->assertSame(1, $package->schedules()->count());
    }

    public function test_apply_availability_sets_all_individual_packages_and_skips_group_and_campaign(): void
    {
        [$teacher, $token] = $this->teacher();
        $teacher->availabilitySlots()->create(['day_of_week' => 1]);
        $teacher->availabilitySlots()->create(['day_of_week' => 3]);
        // الاثنين: 09:30–12:00 → الساعتان الكاملتان 10 و11 فقط. الأربعاء بلا نافذة → اليوم كله
        $teacher->availabilityTimes()->create(['day_of_week' => 1, 'start_time' => '09:30', 'end_time' => '12:00']);

        $active = $this->package($teacher);
        $draft = $this->package($teacher, ['status' => 'draft']);
        $group = $this->package($teacher, ['session_format' => 'group', 'capacity' => 5]);
        $campaign = $this->package($teacher, ['audience' => Package::AUDIENCE_CAMPAIGN]);
        $pending = $this->package($teacher, ['status' => 'pending_approval']);

        $this->as($token)->postJson('/api/packages/apply-availability')
            ->assertOk()->assertJsonPath('data.updated', 2);

        $expected = ['1|10:00:00|12:00:00', '3|00:00:00|23:00:00', '3|23:00:00|'];
        foreach ([$active, $draft] as $package) {
            $this->assertSame($expected, $package->schedules()->get()->map(fn ($s) => "{$s->day_of_week}|{$s->start_time}|{$s->end_time}")->sort()->values()->all());
        }

        // لم تُلمس: جماعية وحملة وقيد المراجعة
        foreach ([$group, $campaign, $pending] as $package) {
            $this->assertSame(['3|10:00:00|13:00:00'], $package->schedules()->get()->map(fn ($s) => "{$s->day_of_week}|{$s->start_time}|{$s->end_time}")->all());
        }
    }

    public function test_apply_availability_requires_profile_availability(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);

        $this->as($token)->postJson('/api/packages/apply-availability')
            ->assertStatus(422)->assertJsonValidationErrors(['availability']);

        $this->assertSame(1, $package->schedules()->count());
    }

    /** @return array{0: Teacher, 1: string} */
    private function teacher(): array
    {
        $user = User::factory()->teacher()->create(['timezone' => 'UTC']);
        $teacher = Teacher::create(['user_id' => $user->id, 'teacher_type' => 'school', 'status' => 'verified']);

        return [$teacher, $user->createToken('t')->plainTextToken];
    }

    private function student(): Student
    {
        $user = User::factory()->student()->create(['timezone' => 'UTC']);

        return Student::create(['user_id' => $user->id, 'education_type' => 'school']);
    }

    private function package(Teacher $teacher, array $overrides = []): Package
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);
        $computed = app(PricingService::class)->calculateStudentPrice(100, 60, 1);

        $package = Package::create(array_merge([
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
            'schedule_timezone' => 'UTC',
            'status' => 'active',
            'approved_at' => now(),
        ], $overrides));

        $package->schedules()->create(['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']);

        return $package;
    }
}
