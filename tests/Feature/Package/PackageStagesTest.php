<?php

namespace Tests\Feature\Package;

use App\Models\Curriculum;
use App\Models\Package;
use App\Models\Stage;
use App\Models\Teacher;
use App\Models\User;
use App\Services\PackageService;
use App\Support\CurriculumStageGrades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** المراحل تُشتق من الصفوف والمناهج عند الحفظ — والباقات القديمة لا تُمس إلا بتغيير صفوفها/مناهجها */
class PackageStagesTest extends TestCase
{
    use RefreshDatabase;

    private Teacher $teacher;

    private User $user;

    private PackageService $service;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['الابتدائية' => [1, 6], 'الاعدادية' => [7, 9], 'الثانوية' => [10, 12]] as $name => [$from, $to]) {
            Stage::updateOrCreate(['name_ar' => $name], [
                'code' => uniqid('st-', true), 'education_type' => 'school', 'grade_from' => $from, 'grade_to' => $to, 'is_active' => true,
            ]);
        }
        foreach ([CurriculumStageGrades::BRITISH_CURRICULUM_ID, CurriculumStageGrades::AMERICAN_CURRICULUM_ID] as $id) {
            if (! Curriculum::find($id)) {
                (new Curriculum)->forceFill(['id' => $id, 'code' => "cur-{$id}", 'name_ar' => "منهج {$id}"])->save();
            }
        }

        $this->user = User::factory()->teacher()->create();
        $this->teacher = Teacher::create(['user_id' => $this->user->id, 'teacher_type' => 'school', 'status' => 'verified']);
        $this->service = app(PackageService::class);
    }

    public function test_new_package_stages_come_from_all_its_curricula_not_from_the_request(): void
    {
        // الصف 6: "إعدادي" بالأمريكي و"ثانوي" بالبريطاني
        $package = $this->service->createDraft($this->teacher, [
            'title' => 'باقة', 'session_format' => 'individual', 'capacity' => 1, 'sessions_count' => 1, 'teacher_price' => 50,
            'grades' => [6], 'curriculum_ids' => [4, 5], 'stage_ids' => [$this->stage('الابتدائية')],
        ]);

        $this->assertStages(['الاعدادية', 'الثانوية'], $package);
    }

    public function test_editing_an_old_package_never_touches_its_stages_unless_grades_or_curricula_change(): void
    {
        $package = $this->oldPackage('active');

        // حتى لو أرسلت الواجهة مراحل مختلفة
        $this->service->updateApproved($package, ['title' => 'عنوان جديد', 'stage_ids' => [$this->stage('الثانوية')]], $this->user);
        $this->assertStages(['الاعدادية'], $package);

        $this->service->updateApproved($package->fresh(), ['grades' => [10]], $this->user);
        $this->assertStages(['الثانوية'], $package);

        $draft = $this->oldPackage('draft');
        $this->service->updateDraft($draft, ['title' => 'عنوان', 'grades' => [9], 'curriculum_ids' => [5], 'stage_ids' => [$this->stage('الثانوية')]]);
        $this->assertStages(['الاعدادية'], $draft);
    }

    public function test_public_profile_and_search_show_the_same_stages_without_writing(): void
    {
        $package = $this->oldPackage('active');
        $this->teacher->curricula()->attach(5);

        $profile = $this->getJson("/api/teachers/{$this->teacher->id}")->assertStatus(200);
        $this->assertSame(['الثانوية'], array_column($profile->json('data.stages'), 'name_ar'));
        $this->assertSame(['الثانوية'], $profile->json('data.curriculum_stages.0.stages'));
        $this->assertSame(['الثانوية'], $this->getJson('/api/teachers/search')->json('data.0.stages'));

        $this->assertStages(['الاعدادية'], $package);
    }

    /** الصف 9 الأمريكي "ثانوي"، ومخزَّن بالتقسيم القديم "إعدادي" */
    private function oldPackage(string $status): Package
    {
        $package = Package::create([
            'teacher_id' => $this->teacher->id, 'title' => 'قديمة', 'session_format' => 'individual', 'capacity' => 1,
            'sessions_count' => 1, 'teacher_price' => 50, 'platform_margin_percent' => 50, 'student_price' => 100, 'platform_revenue' => 50,
            'grades' => [9], 'status' => $status, 'approved_at' => now(),
        ]);
        $package->curricula()->attach(5);
        $package->stages()->attach($this->stage('الاعدادية'));

        return $package->fresh();
    }

    private function stage(string $name): int
    {
        return Stage::where('name_ar', $name)->value('id');
    }

    private function assertStages(array $names, Package $package): void
    {
        $this->assertEqualsCanonicalizing($names, $package->stages()->pluck('name_ar')->all());
    }
}
