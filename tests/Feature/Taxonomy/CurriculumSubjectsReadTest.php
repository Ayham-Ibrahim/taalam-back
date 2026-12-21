<?php

namespace Tests\Feature\Taxonomy;

use App\Models\Curriculum;
use App\Models\CurriculumGradeSubject;
use App\Models\Package;
use App\Models\Stage;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Support\CurriculumStageGrades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** القراءة العامة للخانات والمراحل، إضافة الخانات وحذفها، وتحديث الكاش */
class CurriculumSubjectsReadTest extends TestCase
{
    use RefreshDatabase;

    private Curriculum $curriculum;

    private Subject $biology;

    private Subject $chemistry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->curriculum = Curriculum::create(['code' => 'cs-'.uniqid(), 'name_ar' => 'منهج']);
        $this->biology = Subject::create(['code' => uniqid('s-', true), 'name_ar' => 'أحياء', 'education_type' => 'school']);
        $this->chemistry = Subject::create(['code' => uniqid('s-', true), 'name_ar' => 'كيمياء', 'education_type' => 'school']);
    }

    public function test_public_slots_are_grouped_and_skip_inactive_rows_and_other_grades(): void
    {
        $physics = Subject::create(['code' => uniqid('s-', true), 'name_ar' => 'فيزياء']);
        $this->row($this->biology, 12, 'slot_a', 'علوم متقدمة');
        $this->row($this->chemistry, 12, 'slot_a', 'علوم متقدمة');
        $this->row($physics, 11);
        $this->row($physics, 12)->update(['is_active' => false]);

        $slots = $this->slots(12);

        $this->assertCount(1, $slots);
        $this->assertSame('علوم متقدمة', $slots[0]['slot_label_ar']);
        $this->assertSame(['أحياء', 'كيمياء'], array_column($slots[0]['options'], 'name_ar'));
        $this->assertCount(1, $this->slots(11));
        // بلا تصنيف، أو بلا صف: فارغة (الواجهة تعرض كل المواد)
        $this->assertSame([], $this->slots(3));
        $this->getJson("/api/curriculum-subjects?curriculum_id={$this->curriculum->id}")->assertStatus(200)->assertJsonPath('data', []);
        $this->getJson("/api/curriculum-subjects?curriculum_id={$this->curriculum->id}&grade=13")->assertStatus(422);
    }

    public function test_stage_ranges_are_returned_only_for_curricula_with_their_own_rules(): void
    {
        foreach (['الابتدائية' => [1, 6], 'الاعدادية' => [7, 9], 'الثانوية' => [10, 12]] as $name => [$from, $to]) {
            Stage::updateOrCreate(['name_ar' => $name], [
                'code' => uniqid('st-', true), 'education_type' => 'school', 'grade_from' => $from, 'grade_to' => $to, 'is_active' => true,
            ]);
        }
        $british = CurriculumStageGrades::BRITISH_CURRICULUM_ID;
        if (! Curriculum::find($british)) {
            (new Curriculum)->forceFill(['id' => $british, 'code' => 'british', 'name_ar' => 'بريطاني'])->save();
        }

        $this->getJson("/api/curriculum-stage-grades?curriculum_id={$this->curriculum->id}")->assertStatus(200)->assertJsonPath('data', []);

        $grades = collect($this->getJson("/api/curriculum-stage-grades?curriculum_id={$british}")->json('data'))->pluck('grades', 'stage_id');
        $this->assertSame([], $grades[Stage::where('name_ar', 'الاعدادية')->value('id')]);
        $this->assertSame(['6', '7', '8', '9', '10', '11', '12'], $grades[Stage::where('name_ar', 'الثانوية')->value('id')]);
    }

    public function test_admin_adds_a_group_to_several_grades_and_lists_it(): void
    {
        $this->store([11, 12], [$this->biology, $this->chemistry], 'علوم متقدمة')->assertStatus(201);

        $this->assertSame(4, CurriculumGradeSubject::count());
        $this->asAdmin()->getJson("/api/admin/curriculum-subjects?curriculum_id={$this->curriculum->id}&grade=11")
            ->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('data.0.subject.name_ar', 'أحياء');
    }

    public function test_duplicate_is_rejected_with_its_location_and_nothing_is_saved(): void
    {
        $this->row($this->biology, 12);

        $response = $this->store([11, 12], [$this->biology, $this->chemistry], 'علوم')->assertStatus(422)->assertJsonValidationErrors('subject_ids');

        $message = $response->json('errors.subject_ids.0');
        $this->assertStringContainsString('أحياء (الصف 12)', $message);
        $this->assertStringNotContainsString('كيمياء', $message);
        $this->assertSame(1, CurriculumGradeSubject::count());
    }

    public function test_only_admins_can_manage_slots(): void
    {
        $row = $this->row($this->biology, 12);
        $payload = ['curriculum_id' => $this->curriculum->id, 'grades' => [12], 'subject_ids' => [$this->chemistry->id], 'role' => 'core'];

        $this->postJson('/api/admin/curriculum-subjects', $payload)->assertStatus(401);

        $this->actingAs(User::factory()->teacher()->create(), 'sanctum');
        $this->postJson('/api/admin/curriculum-subjects', $payload)->assertStatus(403);
        $this->deleteJson("/api/admin/curriculum-subjects/{$row->id}")->assertStatus(403);
        $this->postJson('/api/admin/curriculum-subjects/import')->assertStatus(403);
        $this->assertSame(1, CurriculumGradeSubject::count());
    }

    public function test_cached_slots_refresh_after_adding_deleting_and_renaming_a_subject(): void
    {
        $this->assertSame([], $this->slots(12));

        $this->store([12], [$this->biology])->assertStatus(201);
        $this->assertSame('أحياء', $this->slots(12)[0]['options'][0]['name_ar']);

        $this->asAdmin()->putJson("/api/taxonomy/subjects/{$this->biology->id}", [
            'code' => $this->biology->code, 'name_ar' => 'علم الأحياء', 'education_type' => 'school',
        ])->assertStatus(200);
        $this->assertSame('علم الأحياء', $this->slots(12)[0]['options'][0]['name_ar']);

        $this->asAdmin()->deleteJson('/api/admin/curriculum-subjects/'.CurriculumGradeSubject::value('id'))->assertStatus(200);
        $this->assertSame([], $this->slots(12));
    }

    public function test_stage_changes_show_on_teacher_cards_immediately(): void
    {
        $stage = Stage::create(['code' => uniqid('st-', true), 'name_ar' => 'مرحلة قديمة', 'education_type' => 'school', 'grade_from' => 1, 'grade_to' => 12]);
        $this->teacherWithPackages(1);
        $names = fn () => $this->getJson('/api/teachers/search')->assertStatus(200)->json('data.0.stages');
        $this->assertContains('مرحلة قديمة', $names());

        $this->asAdmin()->putJson("/api/taxonomy/stages/{$stage->id}", [
            'code' => $stage->code, 'name_ar' => 'مرحلة جديدة', 'education_type' => 'school', 'grade_from' => 1, 'grade_to' => 12,
        ])->assertStatus(200);

        $this->assertContains('مرحلة جديدة', $names());
        $this->assertNotContains('مرحلة قديمة', $names());
    }

    public function test_slot_label_appears_on_packages_and_search(): void
    {
        $this->row($this->biology, 12, 'slot_a', 'علوم متقدمة');
        $this->row($this->chemistry, 12, 'slot_a', 'علوم متقدمة');
        $teacher = $this->teacherWithPackages(1);

        $this->getJson("/api/teachers/{$teacher->id}/packages")->assertStatus(200)
            ->assertJsonPath('data.0.subject_slot_labels', ['علوم متقدمة']);

        $url = "/api/teachers/search?curriculum_id={$this->curriculum->id}&subject_id={$this->biology->id}";
        $this->getJson("{$url}&grade=12")->assertJsonPath('additional_data.filter_subject_slot_label_ar', 'علوم متقدمة');
        $this->getJson($url)->assertJsonPath('additional_data.filter_subject_slot_label_ar', null);
    }

    public function test_package_list_reads_the_cache_once_per_curriculum_not_per_package(): void
    {
        config(['cache.default' => 'database']);
        $teacher = $this->teacherWithPackages(6);
        $this->getJson("/api/teachers/{$teacher->id}/packages")->assertStatus(200); // يعبّئ الكاش
        $this->app->forgetScopedInstances(); // طلب جديد: ذاكرة الطلب السابق لا تبقى
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += (int) (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from `cache`')
                && str_contains(implode(' ', $query->bindings), 'curriculum-slots'));
        });

        $this->getJson("/api/teachers/{$teacher->id}/packages")->assertStatus(200)->assertJsonCount(6, 'data');

        $this->assertSame(1, $reads);
    }

    private function asAdmin(): static
    {
        return $this->actingAs(User::factory()->admin()->create(), 'sanctum');
    }

    private function slots(int $grade): array
    {
        return $this->getJson("/api/curriculum-subjects?curriculum_id={$this->curriculum->id}&grade={$grade}")->assertStatus(200)->json('data');
    }

    /** @param Subject[] $subjects */
    private function store(array $grades, array $subjects, ?string $label = null)
    {
        return $this->asAdmin()->postJson('/api/admin/curriculum-subjects', [
            'curriculum_id' => $this->curriculum->id,
            'grades' => $grades,
            'subject_ids' => array_map(fn ($s) => $s->id, $subjects),
            'role' => 'core',
            'slot_key' => $label ? 'slot_new' : null,
            'slot_label_ar' => $label,
        ]);
    }

    private function row(Subject $subject, int $grade, ?string $key = null, ?string $label = null): CurriculumGradeSubject
    {
        return CurriculumGradeSubject::create([
            'curriculum_id' => $this->curriculum->id, 'grade' => $grade, 'subject_id' => $subject->id,
            'role' => 'core', 'slot_key' => $key, 'slot_label_ar' => $label,
        ]);
    }

    private function teacherWithPackages(int $count): Teacher
    {
        $teacher = Teacher::create(['user_id' => User::factory()->teacher()->create()->id, 'teacher_type' => 'school', 'status' => 'verified']);

        for ($i = 0; $i < $count; $i++) {
            Package::create([
                'teacher_id' => $teacher->id, 'title' => "باقة {$i}", 'subject_id' => $this->biology->id, 'session_format' => 'individual',
                'capacity' => 1, 'sessions_count' => 1, 'teacher_price' => 50, 'platform_margin_percent' => 50, 'student_price' => 100,
                'platform_revenue' => 50, 'grades' => [11, 12], 'status' => 'active', 'approved_at' => now(),
            ])->curricula()->attach($this->curriculum->id);
        }

        return $teacher;
    }
}
