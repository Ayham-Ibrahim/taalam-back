<?php

namespace Tests\Feature\Package;

use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PricingService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * الباقة الحرة: المعلم يحدد الحد الأدنى (sessions_count) والأعلى (max_sessions)، والطالب يختار
 * عدد جلساته بينهما ويدفع سعر الجلسة × العدد. كل المناطق UTC هنا.
 */
class FlexiblePackageTest extends TestCase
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

    public function test_teacher_creates_a_flexible_package_with_min_and_max_sessions(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', $this->payload(['is_flexible' => true, 'sessions_count' => 2, 'max_sessions' => 10]))
            ->assertStatus(201)
            ->assertJsonPath('data.is_flexible', true)
            ->assertJsonPath('data.sessions_count', 2)
            ->assertJsonPath('data.max_sessions', 10);
    }

    public function test_flexible_package_requires_a_max_not_below_the_min(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', $this->payload(['is_flexible' => true, 'sessions_count' => 2]))
            ->assertStatus(422)->assertJsonValidationErrors(['max_sessions']);

        $this->as($token)->postJson('/api/packages', $this->payload(['is_flexible' => true, 'sessions_count' => 5, 'max_sessions' => 3]))
            ->assertStatus(422)->assertJsonValidationErrors(['max_sessions']);
    }

    public function test_free_trial_package_cannot_be_flexible(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', [
            'title' => 'تجربة',
            'description' => 'وصف',
            'is_trial' => true,
            'is_flexible' => true,
            'capacity' => 1,
            'schedules' => [['day_of_week' => 3, 'type' => 'fixed', 'start_time' => '10:00']],
        ])->assertStatus(422)->assertJsonValidationErrors(['is_flexible']);
    }

    /** الجماعية جدولها تواريخ يحددها المعلم — لا تكون حرة، والحد الأعلى يُمسح */
    public function test_group_package_is_never_flexible(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $response = $this->as($token)->postJson('/api/packages', $this->payload([
            'session_format' => 'group',
            'capacity' => 5,
            'sessions_count' => 1,
            'is_flexible' => true,
            'max_sessions' => 4,
            'schedules' => [['date' => '2026-12-20', 'start_time' => '10:00']],
        ]))->assertStatus(201);

        $this->assertFalse($response->json('data.is_flexible'));
        $this->assertNull($response->json('data.max_sessions'));
    }

    /** student_price (سعر الحد الأدنى) مضاعف سعر الجلسة بالضبط — بلا فرق تقريب عمّا يراه الطالب */
    public function test_approval_prices_the_minimum_as_an_exact_multiple_of_the_session_price(): void
    {
        [, $token] = $this->createVerifiedTeacher();

        $id = $this->as($token)->postJson('/api/packages', $this->payload([
            'is_flexible' => true, 'sessions_count' => 7, 'max_sessions' => 10, 'teacher_price' => 10.03,
        ]))->assertStatus(201)->json('data.id');

        $this->as($token)->postJson("/api/packages/{$id}/submit")->assertOk();

        $admin = User::factory()->admin()->create();

        // جلسة: 10.03 × 1.15 = 11.5345 → 11.53، × 7 = 80.71 (الصيغة الثابتة تعطي 80.74)
        $this->as($admin->createToken('t')->plainTextToken)
            ->postJson("/api/packages/{$id}/approve", ['platform_margin_percent' => 15])
            ->assertOk()
            ->assertJsonPath('data.student_price', 80.71)
            ->assertJsonPath('data.platform_revenue', 10.5);
    }

    public function test_student_books_the_number_of_sessions_they_choose_and_pays_per_session(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createFlexiblePackage($teacher, min: 2, max: 4);

        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slots(3));

        $this->assertSame('pending_payment', $booking->status);
        $this->assertSame(3, $booking->sessions_total);
        $this->assertSame(3, $booking->sessions_remaining);
        $this->assertCount(3, $booking->sessions);
        // 100 للمعلم × 1.6 = 160 للجلسة
        $this->assertEquals(480, $booking->amount_paid);
        $this->assertEquals(300, $booking->teacher_amount);
        $this->assertEquals(180, $booking->platform_amount);
    }

    public function test_session_count_outside_the_range_is_rejected(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createFlexiblePackage($teacher, min: 2, max: 4);

        $this->assertRejected($package, $this->slots(1));
        $this->assertRejected($package, $this->slots(5));
    }

    public function test_fixed_package_still_requires_its_exact_session_count(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createFlexiblePackage($teacher, min: 2, max: 4);
        $package->update(['is_flexible' => false, 'max_sessions' => null]);

        $this->assertRejected($package, $this->slots(3));

        $booking = app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $this->slots(2));
        $this->assertEquals($package->student_price, $booking->amount_paid);
    }

    public function test_student_sees_the_session_price_and_range(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $package = $this->createFlexiblePackage($teacher, min: 2, max: 4);

        $this->getJson("/api/teachers/{$teacher->id}/packages")
            ->assertOk()
            ->assertJsonPath('data.0.is_flexible', true)
            ->assertJsonPath('data.0.max_sessions', 4)
            ->assertJsonPath('data.0.session_price', 160)
            ->assertJsonPath('data.0.student_price', 320)
            ->assertJsonMissingPath('data.0.teacher_price');
    }

    public function test_teacher_changes_the_max_of_an_approved_flexible_package(): void
    {
        [$teacher, $token] = $this->createVerifiedTeacher();
        $package = $this->createFlexiblePackage($teacher, min: 2, max: 4);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['max_sessions' => 8])
            ->assertOk()->assertJsonPath('data.max_sessions', 8);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['max_sessions' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['max_sessions']);

        $package->update(['is_flexible' => false, 'max_sessions' => null]);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['max_sessions' => 8])
            ->assertStatus(422)->assertJsonValidationErrors(['max_sessions']);
    }

    /** سقف الأدمن: الباقة الحرة الثانية تُرفض بحد 1، والمرفوضة لا تُحسب */
    public function test_teacher_cannot_exceed_the_admin_limit_of_flexible_packages(): void
    {
        $this->setFlexibleLimit(1);
        [$teacher, $token] = $this->createVerifiedTeacher();
        $flexible = ['is_flexible' => true, 'sessions_count' => 2, 'max_sessions' => 6];

        $firstId = $this->as($token)->postJson('/api/packages', $this->payload($flexible))->assertStatus(201)->json('data.id');

        $this->as($token)->postJson('/api/packages', $this->payload($flexible))
            ->assertStatus(422)->assertJsonValidationErrors(['is_flexible']);

        // الثابتة لا تتأثر بالسقف، وتحويلها لحرة يُرفض كذلك
        $fixedId = $this->as($token)->postJson('/api/packages', $this->payload())->assertStatus(201)->json('data.id');
        $this->as($token)->putJson("/api/packages/{$fixedId}", $this->payload($flexible))
            ->assertStatus(422)->assertJsonValidationErrors(['is_flexible']);

        // تعديل الحرة القائمة نفسها لا يستهلك من السقف
        $this->as($token)->putJson("/api/packages/{$firstId}", $this->payload([...$flexible, 'max_sessions' => 8]))
            ->assertOk()->assertJsonPath('data.max_sessions', 8);

        Package::whereKey($firstId)->update(['status' => 'rejected']);
        $this->as($token)->postJson('/api/packages', $this->payload($flexible))->assertStatus(201);
    }

    public function test_teacher_sees_their_flexible_quota(): void
    {
        $this->setFlexibleLimit(2);
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->getJson('/api/packages/flexible-quota')
            ->assertOk()->assertJsonPath('data', ['limit' => 2, 'used' => 0, 'remaining' => 2]);

        $this->as($token)->postJson('/api/packages', $this->payload(['is_flexible' => true, 'sessions_count' => 2, 'max_sessions' => 6]))->assertStatus(201);

        $this->as($token)->getJson('/api/packages/flexible-quota')
            ->assertOk()->assertJsonPath('data', ['limit' => 2, 'used' => 1, 'remaining' => 1]);

        $this->as(User::factory()->student()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/packages/flexible-quota')->assertStatus(403);
    }

    public function test_zero_limit_disables_flexible_packages(): void
    {
        $this->setFlexibleLimit(0);
        [, $token] = $this->createVerifiedTeacher();

        $this->as($token)->postJson('/api/packages', $this->payload(['is_flexible' => true, 'sessions_count' => 2, 'max_sessions' => 6]))
            ->assertStatus(422)->assertJsonValidationErrors(['is_flexible']);
    }

    private function setFlexibleLimit(int $limit): void
    {
        app(SettingsService::class)->set('max_flexible_packages_per_teacher', $limit);
    }

    private function assertRejected(Package $package, array $slots): void
    {
        try {
            app(BookingService::class)->requestIndividualBooking($this->createStudent(), $package, $slots);
            $this->fail('يفترض رفض عدد الجلسات');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('slots', $e->errors());
        }
    }

    /** مواعيد متتالية كل أربعاء 10:00 ابتداءً من 2026-12-09 */
    private function slots(int $count): array
    {
        return collect(range(0, $count - 1))
            ->map(fn (int $week) => ['date' => Carbon::parse('2026-12-09')->addWeeks($week)->toDateString(), 'start_time' => '10:00'])
            ->all();
    }

    private function payload(array $overrides = []): array
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);

        return array_merge([
            'title' => 'باقة حرة',
            'description' => 'وصف',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 1,
            'teacher_price' => 100,
            'schedules' => [['day_of_week' => 3, 'type' => 'fixed', 'start_time' => '10:00']],
        ], $overrides);
    }

    /** @return array{0: Teacher, 1: string} */
    private function createVerifiedTeacher(): array
    {
        $teacherUser = User::factory()->teacher()->create(['timezone' => 'UTC']);
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'teacher_type' => 'school', 'status' => 'verified']);

        return [$teacher, $teacherUser->createToken('t')->plainTextToken];
    }

    private function createStudent(): Student
    {
        $user = User::factory()->student()->create(['timezone' => 'UTC']);

        return Student::create(['user_id' => $user->id, 'education_type' => 'school']);
    }

    private function createFlexiblePackage(Teacher $teacher, int $min, int $max): Package
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);

        $package = new Package([
            'teacher_id' => $teacher->id,
            'title' => 'باقة حرة',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'is_flexible' => true,
            'capacity' => 1,
            'sessions_count' => $min,
            'max_sessions' => $max,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'schedule_timezone' => 'UTC',
            'status' => 'active',
            'approved_at' => now(),
        ]);
        $computed = app(PricingService::class)->calculatePackagePrice($package, 100, 60);
        $package->fill(['student_price' => $computed['student_price'], 'platform_revenue' => $computed['platform_revenue']])->save();

        $package->schedules()->create(['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => null]);

        return $package;
    }
}
