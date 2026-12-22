<?php

namespace Tests\Feature\Package;

use App\Models\AvailabilitySlot;
use App\Models\Package;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\FlexiblePackageAddedByAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** الأدمن يضيف باقة حرة معتمدة باسم معلم (PackageService::createFlexibleForTeacher) */
class AdminTeacherFlexiblePackageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_adds_an_active_flexible_package_on_the_teachers_availability_days(): void
    {
        Notification::fake();
        [$teacher, $teacherToken] = $this->createVerifiedTeacher();
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 1]);
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 3]);
        $subject = Subject::create(['code' => 'flex-admin', 'name_ar' => 'رياضيات', 'education_type' => 'school']);
        [, $adminToken] = $this->createAdmin();

        $response = $this->as($adminToken)->postJson("/api/admin/teachers/{$teacher->id}/flexible-packages", $this->payload($subject));

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_flexible', true);

        $package = Package::findOrFail($response->json('data.id'));
        $this->assertSame($teacher->id, $package->teacher_id);
        $this->assertSame([1, 3], $package->schedules->pluck('day_of_week')->map(fn ($d) => (int) $d)->sort()->values()->all());
        $this->assertEquals(20.0, (float) $package->platform_margin_percent);
        $this->assertGreaterThan(0, (float) $package->student_price);
        $this->assertDatabaseHas('audit_logs', ['action' => 'package.flexible_created_by_admin']);
        Notification::assertSentTo($teacher->user, FlexiblePackageAddedByAdmin::class);

        // المعلم يعدّلها كأي باقة معتمدة
        $this->as($teacherToken)->putJson("/api/packages/{$package->id}/details", ['title' => 'باقتي الحرة', 'max_sessions' => 12])
            ->assertStatus(200);
        $this->assertDatabaseHas('packages', ['id' => $package->id, 'title' => 'باقتي الحرة', 'max_sessions' => 12]);
    }

    public function test_admin_decision_bypasses_the_flexible_quota(): void
    {
        Notification::fake();
        [$teacher] = $this->createVerifiedTeacher();
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 2]);
        $subject = Subject::create(['code' => 'flex-quota', 'name_ar' => 'فيزياء', 'education_type' => 'school']);
        // السقف الافتراضي باقة حرة واحدة — مستهلك
        Package::create([
            'teacher_id' => $teacher->id, 'title' => 'حرة المعلم', 'subject_id' => $subject->id, 'session_format' => 'individual',
            'capacity' => 1, 'sessions_count' => 1, 'max_sessions' => 5, 'is_flexible' => true, 'teacher_price' => 50, 'status' => 'draft',
        ]);
        [, $adminToken] = $this->createAdmin();

        $this->as($adminToken)->postJson("/api/admin/teachers/{$teacher->id}/flexible-packages", $this->payload($subject))
            ->assertStatus(201);
    }

    public function test_teacher_without_availability_days_is_refused(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        $subject = Subject::create(['code' => 'flex-nodays', 'name_ar' => 'كيمياء', 'education_type' => 'school']);
        [, $adminToken] = $this->createAdmin();

        $this->as($adminToken)->postJson("/api/admin/teachers/{$teacher->id}/flexible-packages", $this->payload($subject))
            ->assertStatus(422)->assertJsonValidationErrors('schedules');
        $this->assertSame(0, Package::count());
    }

    public function test_max_below_min_is_refused(): void
    {
        [$teacher] = $this->createVerifiedTeacher();
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 2]);
        $subject = Subject::create(['code' => 'flex-range', 'name_ar' => 'أحياء', 'education_type' => 'school']);
        [, $adminToken] = $this->createAdmin();

        $this->as($adminToken)->postJson("/api/admin/teachers/{$teacher->id}/flexible-packages", [
            ...$this->payload($subject), 'sessions_count' => 8, 'max_sessions' => 4,
        ])->assertStatus(422)->assertJsonValidationErrors('max_sessions');
    }

    public function test_only_admin_can_add_it(): void
    {
        [$teacher, $teacherToken] = $this->createVerifiedTeacher();
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 2]);
        $subject = Subject::create(['code' => 'flex-auth', 'name_ar' => 'تاريخ', 'education_type' => 'school']);

        $this->as($teacherToken)->postJson("/api/admin/teachers/{$teacher->id}/flexible-packages", $this->payload($subject))
            ->assertStatus(403);
    }

    private function payload(Subject $subject): array
    {
        return [
            'title' => 'باقة حرة',
            'subject_id' => $subject->id,
            'sessions_count' => 1,
            'max_sessions' => 10,
            'teacher_price' => 100,
            'platform_margin_percent' => 20,
        ];
    }

    /**
     * @return array{0: Teacher, 1: string}
     */
    private function createVerifiedTeacher(): array
    {
        $teacherUser = User::factory()->teacher()->create();
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'teacher_type' => 'school', 'status' => 'verified']);

        return [$teacher, $teacherUser->createToken('t')->plainTextToken];
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function createAdmin(): array
    {
        $admin = User::factory()->admin()->create();

        return [$admin, $admin->createToken('t')->plainTextToken];
    }
}
