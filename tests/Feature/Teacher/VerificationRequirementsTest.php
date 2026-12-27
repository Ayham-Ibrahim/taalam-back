<?php

namespace Tests\Feature\Teacher;

use App\Models\AvailabilitySlot;
use App\Models\Curriculum;
use App\Models\Language;
use App\Models\Major;
use App\Models\Package;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** الحقول الإلزامية قبل الإرسال للمراجعة حسب نوع المعلم (TeacherService::missingForVerification) */
class VerificationRequirementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_qualification_experience_and_languages_are_required(): void
    {
        [$teacher, $token] = $this->teacherWithBioAndDocuments('school');
        $teacher->update(['qualifications' => null, 'experience_years' => null]);
        $teacher->languages()->detach();

        $message = $this->as($token)->postJson("/api/teachers/{$teacher->id}/submit-for-verification")
            ->assertStatus(422)->json('errors.profile.0');
        foreach (['المؤهل العلمي', 'سنوات الخبرة', 'اللغات'] as $item) {
            $this->assertStringContainsString($item, $message);
        }
    }

    public function test_school_teacher_needs_subjects_curriculum_grades_and_days(): void
    {
        [$teacher, $token] = $this->teacherWithBioAndDocuments('school');

        $response = $this->as($token)->postJson("/api/teachers/{$teacher->id}/submit-for-verification");
        $response->assertStatus(422);
        $message = $response->json('errors.profile.0');
        foreach (['المواد', 'المنهج', 'الصفوف التي تدرّسها', 'أيام العمل'] as $item) {
            $this->assertStringContainsString($item, $message);
        }

        $teacher->subjects()->attach(Subject::create(['code' => 's1', 'name_ar' => 'رياضيات', 'education_type' => 'school'])->id);
        $teacher->curricula()->attach(Curriculum::create(['code' => 'c1', 'name_ar' => 'وطني'])->id);
        $teacher->update(['grades' => [9]]);
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 2]);

        $this->as($token)->postJson("/api/teachers/{$teacher->id}/submit-for-verification")->assertStatus(200);
    }

    public function test_university_teacher_needs_majors_and_days_but_no_curriculum_or_grades(): void
    {
        [$teacher, $token] = $this->teacherWithBioAndDocuments('university');
        $teacher->subjects()->attach(Subject::create(['code' => 's2', 'name_ar' => 'برمجة', 'education_type' => 'university'])->id);

        $message = $this->as($token)->postJson("/api/teachers/{$teacher->id}/submit-for-verification")
            ->assertStatus(422)->json('errors.profile.0');
        $this->assertStringContainsString('التخصصات', $message);
        $this->assertStringContainsString('أيام العمل', $message);
        $this->assertStringNotContainsString('المنهج', $message);
        $this->assertStringNotContainsString('الصفوف', $message);

        $teacher->majors()->attach(Major::create(['name_ar' => 'هندسة'])->id);
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 2]);

        $this->as($token)->postJson("/api/teachers/{$teacher->id}/submit-for-verification")->assertStatus(200);
    }

    public function test_training_center_needs_only_subjects_beyond_bio_and_documents(): void
    {
        [$teacher, $token] = $this->teacherWithBioAndDocuments('training_center');
        $teacher->subjects()->attach(Subject::create(['code' => 's3', 'name_ar' => 'تصميم', 'education_type' => 'school'])->id);

        $this->as($token)->postJson("/api/teachers/{$teacher->id}/submit-for-verification")->assertStatus(200);
    }

    /** معلم أُرسل قبل فرض الشروط (أو فُرّغ ملفه بعدها) لا يُوثَّق حتى يكتمل */
    public function test_admin_cannot_approve_a_pending_teacher_with_an_incomplete_profile(): void
    {
        [$teacher] = $this->teacherWithBioAndDocuments('training_center');
        $teacher->update(['status' => 'pending_verification']);
        $teacher->verificationDocuments()->update(['status' => 'approved']);
        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('t')->plainTextToken;

        $message = $this->as($adminToken)->postJson("/api/teachers/{$teacher->id}/approve")
            ->assertStatus(422)->json('errors.profile.0');
        $this->assertStringContainsString('المواد', $message);

        $teacher->subjects()->attach(Subject::create(['code' => 's4', 'name_ar' => 'تسويق', 'education_type' => 'school'])->id);

        $this->as($adminToken)->postJson("/api/teachers/{$teacher->id}/approve")->assertStatus(200);
        $this->assertSame('verified', $teacher->fresh()->status);
    }

    /** التوثيق ينشئ باقة حرة نشطة لكل مادة: 10 للمعلم + 150% = 25 للطالب، جلسات 1–10، ضمن سقف الحرة */
    public function test_approval_creates_a_flexible_package_per_subject_within_the_quota(): void
    {
        app(SettingsService::class)->set('max_flexible_packages_per_teacher', 2);
        [$teacher] = $this->teacherWithBioAndDocuments('school');
        foreach (['رياضيات', 'فيزياء', 'كيمياء'] as $i => $name) {
            $teacher->subjects()->attach(Subject::create(['code' => "auto{$i}", 'name_ar' => $name, 'education_type' => 'school'])->id);
        }
        $teacher->curricula()->attach(Curriculum::create(['code' => 'c-auto', 'name_ar' => 'وطني'])->id);
        $teacher->update(['grades' => [10], 'status' => 'pending_verification']);
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 0]);
        AvailabilitySlot::create(['teacher_id' => $teacher->id, 'day_of_week' => 3]);
        $teacher->verificationDocuments()->update(['status' => 'approved']);
        $admin = User::factory()->admin()->create();

        $this->as($admin->createToken('t')->plainTextToken)->postJson("/api/teachers/{$teacher->id}/approve")->assertStatus(200);

        // 3 مواد والسقف 2 — باقتان فقط
        $packages = Package::with('schedules')->where('teacher_id', $teacher->id)->where('is_flexible', true)->get();
        $this->assertCount(2, $packages);
        $this->assertSame(['باقة حرة – رياضيات', 'باقة حرة – فيزياء'], $packages->pluck('title')->sort()->values()->all());

        foreach ($packages as $package) {
            $this->assertSame('active', $package->status);
            $this->assertSame(1, (int) $package->sessions_count);
            $this->assertSame(10, (int) $package->max_sessions);
            $this->assertEquals(10.0, (float) $package->teacher_price);
            $this->assertEquals(150.0, (float) $package->platform_margin_percent);
            // سعر الحد الأدنى (جلسة واحدة) = سعر الجلسة للطالب
            $this->assertEquals(25.0, (float) $package->student_price);
            $this->assertSame([0, 3], $package->schedules->pluck('day_of_week')->map(fn ($d) => (int) $d)->sort()->values()->all());
            $this->assertSame([10], $package->grades);
        }
    }

    /**
     * @return array{0: Teacher, 1: string}
     */
    private function teacherWithBioAndDocuments(string $type): array
    {
        $user = User::factory()->teacher()->create();
        $teacher = Teacher::create([
            'user_id' => $user->id, 'teacher_type' => $type, 'status' => 'active_unverified', 'bio' => 'نبذة',
            'qualifications' => $type === 'training_center' ? null : ['bachelor'], 'experience_years' => '3_5',
        ]);
        $teacher->languages()->attach(Language::firstOrCreate(['code' => 'ar'], ['name_ar' => 'العربية'])->id);

        foreach (Teacher::REQUIRED_DOCUMENT_TYPES as $docType) {
            VerificationDocument::create([
                'teacher_id' => $teacher->id,
                'type' => $docType,
                's3_path' => "docs/{$docType}.pdf",
                'original_name' => "{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size_bytes' => 1000,
                'status' => 'pending',
            ]);
        }

        return [$teacher, $user->createToken('t')->plainTextToken];
    }
}
