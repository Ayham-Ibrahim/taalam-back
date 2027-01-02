<?php

namespace Tests\Feature\Teacher;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CourseField;
use App\Models\Curriculum;
use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * status=pending في الفلتر يعني الحالة المبسّطة (AdminTeacherResource::displayStatus)
 * التي تجمع active_unverified وpending_verification معاً — لا القيمة الخام
 * الحرفية لعمود teachers.status (RULE، نفس نمط ClassSessionController).
 */
class AdminTeachersListTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_status_filter_matches_both_active_unverified_and_pending_verification(): void
    {
        [, $adminToken] = $this->createAdmin();

        $activeUnverified = $this->createTeacher('active_unverified');
        $pendingVerification = $this->createTeacher('pending_verification');
        $verified = $this->createTeacher('verified');
        $rejected = $this->createTeacher('rejected');

        $response = $this->as($adminToken)->getJson('/api/teachers?status=pending');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($activeUnverified->id, $ids);
        $this->assertContains($pendingVerification->id, $ids);
        $this->assertNotContains($verified->id, $ids);
        $this->assertNotContains($rejected->id, $ids);
    }

    #[DataProvider('literalStatusProvider')]
    public function test_other_statuses_still_filter_by_literal_match(string $status): void
    {
        [, $adminToken] = $this->createAdmin();

        $matching = $this->createTeacher($status);
        $other = $this->createTeacher('pending_verification');

        $response = $this->as($adminToken)->getJson("/api/teachers?status={$status}");

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($matching->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public static function literalStatusProvider(): array
    {
        return [
            'verified' => ['verified'],
            'rejected' => ['rejected'],
            'suspended' => ['suspended'],
        ];
    }

    public function test_teacher_type_filter_returns_only_matching_type(): void
    {
        [, $adminToken] = $this->createAdmin();

        $school = $this->createTeacher('verified', 'school');
        $university = $this->createTeacher('verified', 'university');
        $trainingCenter = $this->createTeacher('verified', 'training_center');

        $response = $this->as($adminToken)->getJson('/api/teachers?teacher_type=university');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($university->id, $ids);
        $this->assertNotContains($school->id, $ids);
        $this->assertNotContains($trainingCenter->id, $ids);
    }

    public function test_search_filter_matches_teacher_name_or_email(): void
    {
        [, $adminToken] = $this->createAdmin();

        $matchingByName = $this->createTeacher('verified', 'school', ['name' => 'أحمد الفاروقي']);
        $matchingByEmail = $this->createTeacher('verified', 'school', ['email' => 'farouqi.search@example.com']);
        $other = $this->createTeacher('verified', 'school', ['name' => 'خالد آخر', 'email' => 'other.search@example.com']);

        $response = $this->as($adminToken)->getJson('/api/teachers?search=فاروقي');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($matchingByName->id, $ids);
        $this->assertNotContains($matchingByEmail->id, $ids);
        $this->assertNotContains($other->id, $ids);

        $response = $this->as($adminToken)->getJson('/api/teachers?search=farouqi.search');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($matchingByEmail->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_has_sessions_filter_separates_teachers_with_and_without_sessions(): void
    {
        [, $adminToken] = $this->createAdmin();

        $withSessions = $this->createTeacher('verified');
        $this->classSessionViaBooking($withSessions, Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']));
        $withoutSessions = $this->createTeacher('verified');

        $response = $this->as($adminToken)->getJson('/api/teachers?has_sessions=yes');
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($withSessions->id, $ids);
        $this->assertNotContains($withoutSessions->id, $ids);

        $response = $this->as($adminToken)->getJson('/api/teachers?has_sessions=no');
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($withoutSessions->id, $ids);
        $this->assertNotContains($withSessions->id, $ids);
    }

    public function test_subject_id_filter_matches_teachers_with_a_session_in_that_subject_via_booking_or_course(): void
    {
        [, $adminToken] = $this->createAdmin();

        $math = Subject::create(['code' => 'math-'.uniqid(), 'name_ar' => 'رياضيات']);
        $physics = Subject::create(['code' => 'phys-'.uniqid(), 'name_ar' => 'فيزياء']);

        $teacherViaBooking = $this->createTeacher('verified');
        $this->classSessionViaBooking($teacherViaBooking, $math);

        $teacherViaCourse = $this->createTeacher('verified', 'training_center');
        $this->classSessionViaCourse($teacherViaCourse, $math);

        $teacherOtherSubject = $this->createTeacher('verified');
        $this->classSessionViaBooking($teacherOtherSubject, $physics);

        $response = $this->as($adminToken)->getJson("/api/teachers?subject_id={$math->id}");

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($teacherViaBooking->id, $ids);
        $this->assertContains($teacherViaCourse->id, $ids);
        $this->assertNotContains($teacherOtherSubject->id, $ids);
    }

    public function test_joined_date_range_filter_matches_teachers_created_within_range(): void
    {
        [, $adminToken] = $this->createAdmin();

        $inRange = $this->createTeacher('verified');
        Teacher::whereKey($inRange->id)->update(['created_at' => Carbon::parse('2026-11-10')]);

        $outOfRange = $this->createTeacher('verified');
        Teacher::whereKey($outOfRange->id)->update(['created_at' => Carbon::parse('2026-09-01')]);

        $response = $this->as($adminToken)->getJson('/api/teachers?joined_from=2026-11-01&joined_to=2026-11-30');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($inRange->id, $ids);
        $this->assertNotContains($outOfRange->id, $ids);
    }

    /** sessions_from/sessions_to وحدها (بلا has_sessions/subject_id) تكافئ has_sessions=yes بنفس الفترة */
    public function test_sessions_date_range_alone_matches_only_teachers_with_a_session_in_that_range(): void
    {
        [, $adminToken] = $this->createAdmin();

        $subject = Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']);

        $inRange = $this->createTeacher('verified');
        $this->classSessionViaBooking($inRange, $subject, '2026-11-15');

        $outOfRange = $this->createTeacher('verified');
        $this->classSessionViaBooking($outOfRange, $subject, '2026-09-01');

        $noSessions = $this->createTeacher('verified');

        $response = $this->as($adminToken)->getJson('/api/teachers?sessions_from=2026-11-01&sessions_to=2026-11-30');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($inRange->id, $ids);
        $this->assertNotContains($outOfRange->id, $ids);
        $this->assertNotContains($noSessions->id, $ids);
    }

    /**
     * has_sessions=yes بعمره (بلا sessions_from/sessions_to) يبقى "أي جلسة بأي تاريخ" كما كان — RULE:
     * لا يتأثر بإضافة sessions_from/sessions_to طالما لم يُرسَلا، فلا ينكسر أي استخدام حالي للفلتر.
     */
    public function test_has_sessions_yes_without_a_date_range_still_matches_any_session_ever(): void
    {
        [, $adminToken] = $this->createAdmin();

        $subject = Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']);

        $oldSession = $this->createTeacher('verified');
        $this->classSessionViaBooking($oldSession, $subject, '2025-01-01');

        $response = $this->as($adminToken)->getJson('/api/teachers?has_sessions=yes');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($oldSession->id, $ids);
    }

    /** has_sessions=yes مع sessions_from/sessions_to: تُحصر الجلسة بنفس الفترة، لا "أي وقت" رغم has_sessions=yes */
    public function test_has_sessions_yes_combined_with_sessions_date_range_excludes_sessions_outside_it(): void
    {
        [, $adminToken] = $this->createAdmin();

        $subject = Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']);

        $inRange = $this->createTeacher('verified');
        $this->classSessionViaBooking($inRange, $subject, '2026-11-15');

        $onlyOutsideRange = $this->createTeacher('verified');
        $this->classSessionViaBooking($onlyOutsideRange, $subject, '2025-01-01');

        $response = $this->as($adminToken)->getJson('/api/teachers?has_sessions=yes&sessions_from=2026-11-01&sessions_to=2026-11-30');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($inRange->id, $ids);
        $this->assertNotContains($onlyOutsideRange->id, $ids);
    }

    /**
     * has_sessions=no مع sessions_from/sessions_to: "ما عندو جلسة ضمن هالفترة تحديداً" — لا "صفر
     * جلسات بعمره". معلم نشيط بشهر تاني (برا الفترة) أو بلا جلسات إطلاقاً، الاتنين يطلعوا بالنتيجة؛
     * المعلم يلي إلو جلسة *داخل* الفترة المحددة هو الوحيد يلي يُستبعد.
     */
    public function test_has_sessions_no_combined_with_sessions_date_range_means_no_session_in_that_range_specifically(): void
    {
        [, $adminToken] = $this->createAdmin();

        $subject = Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']);

        $activeInRange = $this->createTeacher('verified');
        $this->classSessionViaBooking($activeInRange, $subject, '2026-11-15');

        $activeOnlyOutsideRange = $this->createTeacher('verified');
        $this->classSessionViaBooking($activeOnlyOutsideRange, $subject, '2025-01-01');

        $noSessionsEver = $this->createTeacher('verified');

        $response = $this->as($adminToken)->getJson('/api/teachers?has_sessions=no&sessions_from=2026-11-01&sessions_to=2026-11-30');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertNotContains($activeInRange->id, $ids);
        $this->assertContains($activeOnlyOutsideRange->id, $ids);
        $this->assertContains($noSessionsEver->id, $ids);
    }

    /** sessions_from/sessions_to مستقلة تماماً عن joined_from/joined_to — معلم قديم بجلسة حديثة لازم يظهر */
    public function test_sessions_date_range_is_independent_from_joined_date_range(): void
    {
        [, $adminToken] = $this->createAdmin();

        $subject = Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']);

        $oldTeacherRecentSession = $this->createTeacher('verified');
        Teacher::whereKey($oldTeacherRecentSession->id)->update(['created_at' => Carbon::parse('2024-01-01')]);
        $this->classSessionViaBooking($oldTeacherRecentSession, $subject, '2026-11-15');

        $response = $this->as($adminToken)->getJson('/api/teachers?sessions_from=2026-11-01&sessions_to=2026-11-30');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($oldTeacherRecentSession->id, $ids);
    }

    /** الفلترين سوا = تقاطع (AND) — لازم المعلم يحقق الشرطين، كل وحدة بفترتها الخاصة */
    public function test_joined_and_sessions_date_ranges_combine_as_an_intersection(): void
    {
        [, $adminToken] = $this->createAdmin();

        $subject = Subject::create(['code' => 'sub-'.uniqid(), 'name_ar' => 'مادة']);

        $matchesBoth = $this->createTeacher('verified');
        Teacher::whereKey($matchesBoth->id)->update(['created_at' => Carbon::parse('2024-06-01')]);
        $this->classSessionViaBooking($matchesBoth, $subject, '2026-11-15');

        $joinedInRangeButSessionOutside = $this->createTeacher('verified');
        Teacher::whereKey($joinedInRangeButSessionOutside->id)->update(['created_at' => Carbon::parse('2024-06-01')]);
        $this->classSessionViaBooking($joinedInRangeButSessionOutside, $subject, '2025-01-01');

        $sessionInRangeButJoinedOutside = $this->createTeacher('verified');
        Teacher::whereKey($sessionInRangeButJoinedOutside->id)->update(['created_at' => Carbon::parse('2023-01-01')]);
        $this->classSessionViaBooking($sessionInRangeButJoinedOutside, $subject, '2026-11-15');

        $response = $this->as($adminToken)->getJson(
            '/api/teachers?joined_from=2024-01-01&joined_to=2024-12-31&sessions_from=2026-11-01&sessions_to=2026-11-30',
        );

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($matchesBoth->id, $ids);
        $this->assertNotContains($joinedInRangeButSessionOutside->id, $ids);
        $this->assertNotContains($sessionInRangeButJoinedOutside->id, $ids);
    }

    public function test_curriculum_id_filter_matches_teachers_with_that_curriculum_in_their_profile(): void
    {
        [, $adminToken] = $this->createAdmin();

        $american = Curriculum::create(['code' => 'am-'.uniqid(), 'name_ar' => 'أمريكي']);
        $british = Curriculum::create(['code' => 'br-'.uniqid(), 'name_ar' => 'بريطاني']);

        $teacherWithAmerican = $this->createTeacher('verified');
        $teacherWithAmerican->curricula()->attach($american->id);

        $teacherWithBritish = $this->createTeacher('verified');
        $teacherWithBritish->curricula()->attach($british->id);

        $response = $this->as($adminToken)->getJson("/api/teachers?curriculum_id={$american->id}");

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($teacherWithAmerican->id, $ids);
        $this->assertNotContains($teacherWithBritish->id, $ids);
    }

    /** grades عمود JSON — whereJsonContains؛ معلم بلا grades (مثلاً غير مدرسي) ينحصر تلقائياً بلا حاجة لشرط teacher_type */
    public function test_grade_filter_matches_teachers_whose_grades_column_contains_it(): void
    {
        [, $adminToken] = $this->createAdmin();

        $teachesGrade9 = Teacher::create([
            'user_id' => User::factory()->teacher()->create()->id,
            'teacher_type' => 'school',
            'status' => 'verified',
            'grades' => [9, 10],
        ]);

        $teachesGrade5Only = Teacher::create([
            'user_id' => User::factory()->teacher()->create()->id,
            'teacher_type' => 'school',
            'status' => 'verified',
            'grades' => [5],
        ]);

        $noGrades = $this->createTeacher('verified', 'university');

        $response = $this->as($adminToken)->getJson('/api/teachers?grade=9');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($teachesGrade9->id, $ids);
        $this->assertNotContains($teachesGrade5Only->id, $ids);
        $this->assertNotContains($noGrades->id, $ids);
    }

    private function classSessionViaBooking(Teacher $teacher, Subject $subject, ?string $scheduledAt = null): ClassSession
    {
        $student = Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);

        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 4,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 640,
            'platform_revenue' => 240,
            'status' => 'active',
            'approved_at' => now(),
        ]);

        $booking = Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'package_id' => $package->id,
            'amount_paid' => 640,
            'teacher_amount' => 400,
            'platform_amount' => 240,
            'margin_percent_snapshot' => 60,
            'sessions_total' => 4,
            'sessions_remaining' => 4,
            'status' => 'confirmed',
        ]);

        return ClassSession::create([
            'teacher_id' => $teacher->id,
            'booking_id' => $booking->id,
            'scheduled_at' => $scheduledAt ? Carbon::parse($scheduledAt) : now(),
        ]);
    }

    private function classSessionViaCourse(Teacher $teacher, Subject $subject): ClassSession
    {
        $field = CourseField::create(['code' => 'field-'.uniqid(), 'name_ar' => 'مجال']);
        $course = Course::create([
            'teacher_id' => $teacher->id,
            'title' => 'دورة',
            'course_field_id' => $field->id,
            'subject_id' => $subject->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'total_sessions' => 4,
            'max_seats' => 20,
            'provider_price' => 100,
            'platform_margin_percent' => 50,
            'student_price' => 150,
            'platform_revenue' => 50,
            'status' => 'active',
            'approved_at' => now(),
            'requires_laptop' => false,
            'materials_included' => true,
            'has_practical_exercises' => true,
            'sessions_recorded' => false,
        ]);

        return ClassSession::create(['teacher_id' => $teacher->id, 'course_id' => $course->id, 'scheduled_at' => now()]);
    }

    private function createTeacher(string $status, string $teacherType = 'school', array $userAttributes = []): Teacher
    {
        $user = User::factory()->teacher()->create($userAttributes);

        return Teacher::create(['user_id' => $user->id, 'teacher_type' => $teacherType, 'status' => $status]);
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
