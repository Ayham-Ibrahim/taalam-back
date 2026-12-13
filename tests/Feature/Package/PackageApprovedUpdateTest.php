<?php

namespace Tests\Feature\Package;

use App\Models\Curriculum;
use App\Models\Package;
use App\Models\Stage;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** تعديل باقة معتمدة: العنوان/الوصف/عدد الجلسات فوراً، والسعر بانتظار موافقة الأدمن */
class PackageApprovedUpdateTest extends TestCase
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

    public function test_title_description_and_sessions_count_apply_immediately_without_touching_existing_bookings(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);
        $booking = app(BookingService::class)->requestIndividualBooking($this->student(), $package, [['date' => '2026-12-09', 'start_time' => '10:00']]);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", [
            'title' => 'عنوان جديد',
            'description' => 'وصف جديد',
            'sessions_count' => 4,
        ])->assertOk()->assertJsonPath('data.title', 'عنوان جديد')->assertJsonPath('data.pending_teacher_price', null);

        $package->refresh();
        $this->assertSame('active', $package->status);
        $this->assertSame(4, $package->sessions_count);
        // نفس سعر الساعة ونسبة المنصة × 4 جلسات
        $this->assertEquals(640, (float) $package->student_price);
        $this->assertEquals(240, (float) $package->platform_revenue);

        $booking->refresh();
        $this->assertSame(1, $booking->sessions_total);
        $this->assertEquals(160, (float) $booking->amount_paid);
    }

    public function test_price_change_waits_for_admin_and_package_stays_bookable_at_current_price(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['teacher_price' => 150])
            ->assertOk()->assertJsonPath('data.pending_teacher_price', 150)->assertJsonPath('data.teacher_price', 100);

        $package->refresh();
        $this->assertSame('active', $package->status);
        $this->assertTrue($package->isBookable());
        $this->assertEquals(160, (float) $package->student_price);

        $admin = User::factory()->admin()->create();
        $this->as($admin->createToken('t')->plainTextToken)
            ->getJson('/api/packages?pending_price_change=1')->assertOk()->assertJsonCount(1, 'data');

        $this->as($admin->createToken('t')->plainTextToken)
            ->postJson("/api/packages/{$package->id}/price-change/approve")->assertOk();

        $package->refresh();
        $this->assertEquals(150, (float) $package->teacher_price);
        $this->assertEquals(240, (float) $package->student_price);
        $this->assertNull($package->pending_teacher_price);
    }

    public function test_admin_rejects_price_change_and_current_price_stays(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);
        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['teacher_price' => 150])->assertOk();

        $admin = User::factory()->admin()->create();
        $this->as($admin->createToken('t')->plainTextToken)
            ->postJson("/api/packages/{$package->id}/price-change/reject", ['reason' => 'مرتفع'])->assertOk();

        $package->refresh();
        $this->assertEquals(100, (float) $package->teacher_price);
        $this->assertNull($package->pending_teacher_price);
        $this->assertSame('مرتفع', $package->price_change_rejection_reason);
    }

    public function test_sending_the_current_price_cancels_a_pending_change(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher);
        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['teacher_price' => 150])->assertOk();
        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['teacher_price' => 100])->assertOk();

        $this->assertNull($package->fresh()->pending_teacher_price);
    }

    public function test_group_sessions_count_cannot_change_once_booked(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['session_format' => 'group', 'capacity' => 5], withSchedule: false);
        $package->schedules()->create(['date' => '2026-12-10', 'day_of_week' => 4, 'start_time' => '10:00', 'end_time' => '11:00']);
        app(BookingService::class)->joinGroupPackage($this->student(), $package);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", [
            'sessions_count' => 2,
            'schedules' => [['date' => '2026-12-10', 'start_time' => '10:00'], ['date' => '2026-12-11', 'start_time' => '10:00']],
        ])->assertStatus(422)->assertJsonValidationErrors(['sessions_count']);
    }

    public function test_group_sessions_count_changes_with_new_dates_before_any_booking(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['session_format' => 'group', 'capacity' => 5], withSchedule: false);
        $package->schedules()->create(['date' => '2026-12-10', 'day_of_week' => 4, 'start_time' => '10:00', 'end_time' => '11:00']);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['sessions_count' => 2])
            ->assertStatus(422)->assertJsonValidationErrors(['schedules']);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", [
            'sessions_count' => 2,
            'schedules' => [['date' => '2026-12-10', 'start_time' => '10:00'], ['date' => '2026-12-11', 'start_time' => '10:00']],
        ])->assertOk()->assertJsonCount(2, 'data.schedules');
    }

    public function test_trial_package_only_title_and_description(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['is_trial' => true, 'teacher_price' => 0, 'student_price' => 0, 'platform_revenue' => 0]);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['teacher_price' => 50])
            ->assertStatus(422)->assertJsonValidationErrors(['package']);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['title' => 'تجربة'])->assertOk();
    }

    public function test_subject_curricula_stages_and_grades_apply_immediately(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['grades' => [9]]);
        $oldCurriculum = Curriculum::create(['code' => 'cur-old', 'name_ar' => 'منهج قديم']);
        $package->curricula()->sync([$oldCurriculum->id]);

        $subject = Subject::create(['code' => 'subj-new', 'name_ar' => 'فيزياء', 'education_type' => 'school']);
        $curriculum = Curriculum::create(['code' => 'cur-new', 'name_ar' => 'منهج وزاري']);
        $stage = Stage::create(['code' => 'stage-sec', 'name_ar' => 'الثانوية', 'education_type' => 'school']);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", [
            'subject_id' => $subject->id,
            'curriculum_ids' => [$curriculum->id],
            'stage_ids' => [$stage->id],
            'grades' => [10, 11],
        ])->assertOk();

        $package->refresh();
        $this->assertSame('active', $package->status);
        $this->assertSame($subject->id, $package->subject_id);
        $this->assertSame([10, 11], $package->grades);
        $this->assertSame([$curriculum->id], $package->curricula()->pluck('curricula.id')->all());
        $this->assertSame([$stage->id], $package->stages()->pluck('stages.id')->all());

        // مصفوفة فارغة تمسح الصفوف والمناهج
        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['curriculum_ids' => [], 'grades' => []])->assertOk();
        $package->refresh();
        $this->assertNull($package->grades);
        $this->assertSame(0, $package->curricula()->count());
    }

    public function test_trial_package_rejects_taxonomy_changes(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['is_trial' => true, 'teacher_price' => 0, 'student_price' => 0, 'platform_revenue' => 0]);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['grades' => [5]])
            ->assertStatus(422)->assertJsonValidationErrors(['package']);
    }

    public function test_campaign_package_and_other_teacher_are_forbidden(): void
    {
        [$teacher, $token] = $this->teacher();
        [, $otherToken] = $this->teacher();

        $campaign = $this->package($teacher, ['audience' => Package::AUDIENCE_CAMPAIGN]);
        $this->as($token)->putJson("/api/packages/{$campaign->id}/details", ['title' => 'x'])->assertForbidden();

        $package = $this->package($teacher);
        $this->as($otherToken)->putJson("/api/packages/{$package->id}/details", ['title' => 'x'])->assertForbidden();
    }

    public function test_draft_is_not_edited_here(): void
    {
        [$teacher, $token] = $this->teacher();
        $package = $this->package($teacher, ['status' => 'draft']);

        $this->as($token)->putJson("/api/packages/{$package->id}/details", ['title' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['status']);
    }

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

    private function package(Teacher $teacher, array $overrides = [], bool $withSchedule = true): Package
    {
        $subject = Subject::create(['code' => 'subj-'.uniqid(), 'name_ar' => 'مادة', 'education_type' => 'school']);
        $computed = app(PricingService::class)->calculateStudentPrice(100, 60, 1);

        $package = Package::create(array_merge([
            'teacher_id' => $teacher->id,
            'title' => 'باقة فردية',
            'description' => 'وصف',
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

        if ($withSchedule) {
            $package->schedules()->create(['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '13:00']);
        }

        return $package;
    }
}
