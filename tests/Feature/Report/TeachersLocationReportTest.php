<?php

namespace Tests\Feature\Report;

use App\Models\Booking;
use App\Models\Country;
use App\Models\Curriculum;
use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** تقرير التسويق للمعلمين: الدولة × المنهج/المادة، مع البيع والتدريس الجاري والإيراد */
class TeachersLocationReportTest extends TestCase
{
    use RefreshDatabase;

    private Country $countryA;

    private Country $countryB;

    private Curriculum $british;

    private Curriculum $american;

    private Subject $math;

    protected function setUp(): void
    {
        parent::setUp();

        $this->countryA = Country::create(['code' => 'XA', 'name_ar' => 'دولة أ']);
        $this->countryB = Country::create(['code' => 'XB', 'name_ar' => 'دولة ب']);
        $this->british = Curriculum::create(['code' => 'british', 'name_ar' => 'بريطاني']);
        $this->american = Curriculum::create(['code' => 'american', 'name_ar' => 'أمريكي']);
        $this->math = Subject::create(['code' => 'tloc-math', 'name_ar' => 'رياضيات']);
    }

    public function test_report_groups_teachers_by_country_curriculum_and_subject(): void
    {
        // معلم في الدولة أ بمنهجين: باع لطالبين (أحدهما مرتين) — جارٍ
        $seller = $this->teacher($this->countryA, [$this->british, $this->american]);
        $shared = $this->student();
        $this->booking($seller, $shared, 'confirmed', 100);
        $this->booking($seller, $shared, 'completed', 50);
        $this->booking($seller, $this->student(), 'completed', 80);
        $this->booking($seller, $this->student(), 'cancelled', 999); // ملغى لا يُحسب

        // معلم في الدولة أ بحجز مجاني فقط — لا يُعد بائعاً
        $free = $this->teacher($this->countryA, [$this->british]);
        $free->curricula()->attach($this->american->id); // منهج ملفه يُضاف لمنهج باقته
        $this->booking($free, $this->student(), 'confirmed', 0);

        // معلم في الدولة ب باع لنفس الطالب المشترك
        $other = $this->teacher($this->countryB, [$this->british]);
        $this->booking($other, $shared, 'completed', 30);

        // معلم بلا دولة ولا باقة — منهجه ومادته من ملفه
        $this->teacher(null, [])->curricula()->attach($this->british->id);

        // باقة غير معتمدة (مسودة) لا تُحسب مناهجها، ولا منهج في ملفه — فهو "بدون منهج"
        $draft = $this->teacher($this->countryB, []);
        $this->package($draft, 'draft')->curricula()->attach($this->american->id);

        $response = $this->as($this->adminToken())->getJson('/api/reports/teachers-location')->assertStatus(200);

        $response->assertJsonPath('data.totals.teachers', 5)
            ->assertJsonPath('data.totals.selling', 2)
            ->assertJsonPath('data.totals.running', 1)
            ->assertJsonPath('data.totals.students', 2) // الطالب المشترك يُعد مرة
            ->assertJsonPath('data.totals.withoutLocation', 1)
            ->assertJsonPath('data.totals.conversionRate', 40);
        $this->assertEquals(260, $response->json('data.totals.revenue'));

        $a = collect($response->json('data.byLocation'))->firstWhere('country', 'دولة أ');
        $this->assertSame(2, $a['teachers']);
        $this->assertSame(1, $a['selling']);
        $this->assertSame(2, $a['students']);
        $this->assertEquals(230, $a['revenue']);
        $this->assertNotNull(collect($response->json('data.byLocation'))->firstWhere('countryId', null));

        // المعلم يُعد في كل منهج له
        $british = collect($response->json('data.byCurriculum'))->firstWhere('curriculum', 'بريطاني');
        $this->assertSame(4, $british['teachers']);
        $this->assertSame(2, $british['selling']);
        $american = collect($response->json('data.byCurriculum'))->firstWhere('curriculum', 'أمريكي');
        $this->assertSame(2, $american['teachers']); // $seller من باقته و$free من ملفه — لا صاحب المسودة
        $this->assertSame(1, collect($response->json('data.byCurriculum'))->firstWhere('curriculumId', null)['teachers']);

        // 3 من باقاتهم و2 من ملفهم
        $this->assertSame(5, collect($response->json('data.bySubject'))->firstWhere('subject', 'رياضيات')['teachers']);
        $this->assertNull(collect($response->json('data.bySubject'))->firstWhere('subjectId', null));

        $matrix = $response->json('data.matrix');
        $britishCol = collect($matrix['columns'])->search(fn ($c) => $c['curriculum'] === 'بريطاني');
        $rowA = collect($matrix['rows'])->firstWhere('country', 'دولة أ');
        $this->assertSame(2, $rowA['counts'][$britishCol]);
        $this->assertSame(2, $rowA['total']);

        // الفلتر بنفس القاعدة: الملف أو الباقة
        $token = $this->adminToken();
        $this->as($token)->getJson("/api/reports/teachers-location?curriculum_id={$this->british->id}")->assertJsonPath('data.totals.teachers', 4);
        $this->as($token)->getJson("/api/reports/teachers-location?curriculum_id={$this->american->id}")->assertJsonPath('data.totals.teachers', 2);
        $this->as($token)->getJson("/api/reports/teachers-location?subject_id={$this->math->id}")->assertJsonPath('data.totals.teachers', 5);
    }

    public function test_filters_and_teachers_list(): void
    {
        $seller = $this->teacher($this->countryA, [$this->british]);
        $this->booking($seller, $this->student(), 'completed', 120);
        $this->teacher($this->countryA, [$this->american]);
        $this->teacher(null, [$this->british]);

        $token = $this->adminToken();

        $this->as($token)->getJson("/api/reports/teachers-location?country_id={$this->countryA->id}&curriculum_id={$this->british->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.totals.teachers', 1);

        $this->as($token)->getJson('/api/reports/teachers-location?country_id=none')
            ->assertJsonPath('data.totals.teachers', 1);

        $list = $this->as($token)->getJson("/api/reports/teachers-location/teachers?country_id={$this->countryA->id}")->assertStatus(200);
        $row = collect($list->json('data'))->firstWhere('teacherId', $seller->id);
        $this->assertTrue($row['isSelling']);
        $this->assertSame(1, $row['students']);
        $this->assertEquals(120, $row['revenue']);
        $this->assertSame(['بريطاني'], $row['curricula']);
        $this->assertSame(['رياضيات'], $row['subjects']);
        $this->assertSame('دولة أ', $row['country']);

        $this->as($token)->get('/api/reports/teachers-location/export')->assertStatus(200);
    }

    public function test_non_admin_cannot_view_report(): void
    {
        $token = User::factory()->student()->create()->createToken('t')->plainTextToken;

        $this->as($token)->getJson('/api/reports/teachers-location')->assertStatus(403);
    }

    private function teacher(?Country $country, array $curricula): Teacher
    {
        $teacher = Teacher::create([
            'user_id' => User::factory()->teacher()->create()->id,
            'teacher_type' => 'school',
            'status' => 'verified',
            'country_id' => $country?->id,
        ]);
        // مادة الملف تُضاف لمادة الباقة (subject_id)
        $teacher->subjects()->attach($this->math->id);
        if ($curricula) {
            $this->package($teacher)->curricula()->attach(collect($curricula)->pluck('id'));
        }

        return $teacher;
    }

    private function student(): Student
    {
        return Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);
    }

    private function booking(Teacher $teacher, Student $student, string $status, float $amount): Booking
    {
        $package = $this->package($teacher);

        return Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'package_id' => $package->id,
            'amount_paid' => $amount,
            'teacher_amount' => $amount,
            'platform_amount' => 0,
            'margin_percent_snapshot' => 60,
            'sessions_total' => 4,
            'sessions_remaining' => 4,
            'status' => $status,
        ]);
    }

    private function package(Teacher $teacher, string $status = 'active'): Package
    {
        return Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => $this->math->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 4,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 160,
            'platform_revenue' => 60,
            'status' => $status,
            'approved_at' => now(),
        ]);
    }

    private function adminToken(): string
    {
        return User::factory()->admin()->create()->createToken('t')->plainTextToken;
    }
}
