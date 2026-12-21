<?php

namespace Tests\Feature\Taxonomy;

use App\Models\Curriculum;
use App\Models\CurriculumGradeSubject;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CurriculumSubjectsTest extends TestCase
{
    use RefreshDatabase;

    private Curriculum $curriculum;

    /** @var array<string, Subject> */
    private array $subjects = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->curriculum = Curriculum::create(['code' => 'cs-'.uniqid(), 'name_ar' => 'منهج الاختبار']);
        foreach (['أحياء', 'كيمياء', 'فيزياء'] as $name) {
            $this->subjects[$name] = Subject::create(['code' => uniqid('s-', true), 'name_ar' => $name]);
        }
    }

    public function test_import_accepts_long_group_names_and_keeps_the_group_together(): void
    {
        $label = 'مجموعة العلوم المتقدمة للصف الثاني عشر المسار المتقدم الاختيارية';

        $this->import("أحياء,{$label}", "كيمياء,{$label}")->assertStatus(200)->assertJsonPath('data.imported', 2);

        $rows = CurriculumGradeSubject::all();
        $this->assertCount(1, $rows->pluck('slot_key')->unique());
        $this->assertSame($label, $rows->first()->slot_label_ar);

        // إعادة الاستيراد مع مادة جديدة: لا تكرار، والجديدة تنضم للمجموعة نفسها
        $this->import("أحياء,{$label}", "فيزياء,{$label}")->assertJsonPath('data.imported', 1)->assertJsonPath('data.skipped_existing', 1);
        $this->assertCount(1, CurriculumGradeSubject::pluck('slot_key')->unique());
    }

    public function test_import_reports_a_too_long_group_name_with_its_row_number(): void
    {
        $response = $this->import('أحياء,', 'كيمياء,'.str_repeat('ا', 121))->assertStatus(200);

        $response->assertJsonPath('data.imported', 1)->assertJsonPath('data.errors.0.row', 3);
        $this->assertArrayHasKey('group_label', $response->json('data.errors.0.errors'));
    }

    public function test_import_saves_nothing_when_a_row_fails_midway(): void
    {
        $this->failWhenSaving('كيمياء');

        $this->import('أحياء,', 'كيمياء,', 'فيزياء,')->assertStatus(500);

        $this->assertSame(0, CurriculumGradeSubject::count());
    }

    public function test_slot_edit_replaces_subjects_in_one_request(): void
    {
        $rows = $this->createSlot('أحياء', 'كيمياء');

        $this->updateSlot($rows, ['كيمياء', 'فيزياء'], 'اسم جديد')->assertStatus(200);

        $saved = CurriculumGradeSubject::all();
        $this->assertEqualsCanonicalizing(
            [$this->subjects['كيمياء']->id, $this->subjects['فيزياء']->id],
            $saved->pluck('subject_id')->all(),
        );
        $this->assertSame(['slot_x'], $saved->pluck('slot_key')->unique()->values()->all());
        $this->assertSame(['اسم جديد'], $saved->pluck('slot_label_ar')->unique()->values()->all());
        $this->assertSame(['advanced'], $saved->pluck('role')->unique()->values()->all());
    }

    public function test_failed_slot_edit_keeps_the_original_slot_intact(): void
    {
        $rows = $this->createSlot('أحياء', 'كيمياء');
        $before = CurriculumGradeSubject::orderBy('id')->get()->toArray();
        $this->failWhenSaving('فيزياء');

        $this->updateSlot($rows, ['فيزياء'], null)->assertStatus(500);

        $this->assertSame($before, CurriculumGradeSubject::orderBy('id')->get()->toArray());
    }

    public function test_slot_edit_rejects_taken_subjects_and_stale_slots(): void
    {
        $rows = $this->createSlot('أحياء', 'كيمياء');
        $this->row('فيزياء');
        $before = CurriculumGradeSubject::orderBy('id')->get()->toArray();

        $this->updateSlot($rows, ['أحياء', 'فيزياء'], 'اسم')->assertStatus(422)->assertJsonValidationErrors('subject_ids');
        $this->updateSlot([$rows[0]], ['أحياء'], null)->assertStatus(422)->assertJsonValidationErrors('row_ids');
        $this->updateSlot([999999], ['أحياء'], null)->assertStatus(422)->assertJsonValidationErrors('row_ids');

        $this->assertSame($before, CurriculumGradeSubject::orderBy('id')->get()->toArray());
    }

    public function test_slot_edit_is_admin_only(): void
    {
        $rows = $this->createSlot('أحياء');

        $this->actingAs(User::factory()->teacher()->create(), 'sanctum')
            ->putJson('/api/admin/curriculum-subjects/slot', [
                'row_ids' => $rows, 'subject_ids' => [$this->subjects['أحياء']->id], 'role' => 'advanced',
            ])->assertStatus(403);
    }

    private function import(string ...$subjectAndGroup)
    {
        $lines = array_map(fn ($line) => "منهج الاختبار,12,advanced,{$line}", $subjectAndGroup);
        $csv = implode("\n", ['curriculum,grade,role,subject,group_label', ...$lines]);

        return $this->actingAs(User::factory()->admin()->create(), 'sanctum')->post(
            '/api/admin/curriculum-subjects/import',
            ['file' => UploadedFile::fake()->createWithContent('slots.csv', $csv)],
            ['Accept' => 'application/json'],
        );
    }

    private function updateSlot(array $rowIds, array $subjects, ?string $label)
    {
        return $this->actingAs(User::factory()->admin()->create(), 'sanctum')->putJson('/api/admin/curriculum-subjects/slot', [
            'row_ids' => $rowIds,
            'subject_ids' => array_map(fn ($name) => $this->subjects[$name]->id, $subjects),
            'role' => 'advanced',
            'slot_label_ar' => $label,
        ]);
    }

    /** @return int[] */
    private function createSlot(string ...$subjects): array
    {
        return array_map(fn ($name) => $this->row($name, 'slot_x', 'اسم قديم')->id, $subjects);
    }

    private function row(string $subject, ?string $key = null, ?string $label = null): CurriculumGradeSubject
    {
        return CurriculumGradeSubject::create([
            'curriculum_id' => $this->curriculum->id, 'grade' => 12, 'subject_id' => $this->subjects[$subject]->id,
            'role' => 'core', 'slot_key' => $key, 'slot_label_ar' => $label,
        ]);
    }

    private function failWhenSaving(string $subject): void
    {
        CurriculumGradeSubject::creating(function ($row) use ($subject) {
            if ((int) $row->subject_id === $this->subjects[$subject]->id) {
                throw new \RuntimeException('فشل متعمَّد');
            }
        });
    }
}
