<?php

namespace Tests\Feature\Search;

use App\Models\Course;
use App\Models\CourseField;
use App\Models\Curriculum;
use App\Models\Language;
use App\Models\Package;
use App\Models\Stage;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_returns_only_verified_teachers(): void
    {
        $this->createTeacher('school', 'verified', ranking: 10);
        $this->createTeacher('school', 'pending_verification', ranking: 90);

        $response = $this->getJson('/api/teachers/search');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
    }

    public function test_search_filters_by_teacher_type(): void
    {
        $this->createTeacher('school', 'verified', ranking: 10);
        $this->createTeacher('training_center', 'verified', ranking: 20);

        $response = $this->getJson('/api/teachers/search?teacher_type=training_center');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('training_center', $response->json('data.0.teacher_type'));
    }

    public function test_training_center_search_includes_university_teachers_with_published_courses(): void
    {
        $center = $this->createTeacher('training_center', 'verified', ranking: 30);
        $universityWithCourse = $this->createTeacher('university', 'verified', ranking: 20);
        $this->createCourse($universityWithCourse, 'active');

        // مدرس جامعي بلا دورة، وآخر دورته مسودة لم تُنشر — لا يظهران
        $this->createTeacher('university', 'verified', ranking: 10);
        $universityWithDraft = $this->createTeacher('university', 'verified', ranking: 5);
        $this->createCourse($universityWithDraft, 'draft');

        $this->createTeacher('school', 'verified', ranking: 40);

        $response = $this->getJson('/api/teachers/search?teacher_type=training_center');

        $response->assertStatus(200);
        // لا ترتيب ثابت هنا عمداً: teacher_type وحده لا يعطّل التقليب العشوائي
        // بالصفحة الأولى (راجع اختبارات التقليب بالأسفل) — نتحقق من مجموعة
        // المعلمين الظاهرين فقط، لا من ترتيبهم.
        $this->assertEqualsCanonicalizing([$center->id, $universityWithCourse->id], collect($response->json('data'))->pluck('id')->all());

        // بحث الجامعيين نفسه لا يتغيّر: كل المدرسين الجامعيين
        $this->assertCount(3, $this->getJson('/api/teachers/search?teacher_type=university')->json('data'));
    }

    /**
     * بفلتر فعلي (subject_id هنا) يتعطّل التقليب العشوائي (راجع الاختبارات
     * بالأسفل)، فيثبت ترتيب ranking_score المُتوقَّع — بخلاف البحث بلا أي
     * فلتر الذي بات عشوائياً عمداً بالصفحة الأولى.
     */
    public function test_search_orders_by_ranking_score_descending(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);
        $low = $this->createTeacher('school', 'verified', ranking: 10);
        $low->subjects()->attach($subject->id);
        $high = $this->createTeacher('school', 'verified', ranking: 90);
        $high->subjects()->attach($subject->id);

        $response = $this->getJson("/api/teachers/search?subject_id={$subject->id}");

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertSame([$high->id, $low->id], $ids);
    }

    /**
     * طلب الليدر: تقليب عشوائي بالصفحة الأولى فقط، وفقط حين لا يطبَّق أي
     * فلتر فعلي — teacher_type ليس فلتراً هنا (صفحات "أنواع التعليم" ترسله
     * دائماً)، فيجب أن يبقى التقليب فعّالاً معه أيضاً.
     */
    public function test_search_shuffles_only_first_page_with_no_active_filters(): void
    {
        $teachers = collect(range(1, 8))->map(fn ($i) => $this->createTeacher('school', 'verified', ranking: $i * 10));

        $orders = collect(range(1, 10))->map(
            fn () => collect($this->getJson('/api/teachers/search')->json('data'))->pluck('id')->all()
        );
        $this->assertTrue($orders->unique()->count() > 1, 'توقعنا ترتيبين مختلفين على الأقل خلال 10 طلبات بلا أي فلتر.');

        // teacher_type وحده لا يُعتبَر فلتراً يعطّل التقليب
        $typeOrders = collect(range(1, 10))->map(
            fn () => collect($this->getJson('/api/teachers/search?teacher_type=school')->json('data'))->pluck('id')->all()
        );
        $this->assertTrue($typeOrders->unique()->count() > 1, 'توقعنا تقليباً فعّالاً حتى مع teacher_type وحده.');

        // أي فلتر فعلي (min_rating هنا) يعطّل التقليب فوراً
        $filteredOrders = collect(range(1, 5))->map(
            fn () => collect($this->getJson('/api/teachers/search?min_rating=0')->json('data'))->pluck('id')->all()
        );
        $this->assertSame(1, $filteredOrders->unique()->count(), 'الفلتر الفعلي يجب أن يوقف التقليب.');

        // الصفحة الثانية لا تُقلَّب أبداً حتى بلا فلاتر
        $secondPageOrders = collect(range(1, 5))->map(
            fn () => collect($this->getJson('/api/teachers/search?page=2&per_page=4')->json('data'))->pluck('id')->all()
        );
        $this->assertSame(1, $secondPageOrders->unique()->count(), 'الصفحة الثانية يجب أن تبقى بترتيب ثابت.');

        unset($teachers);
    }

    public function test_search_filters_by_subject(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);
        $matching = $this->createTeacher('school', 'verified', ranking: 10);
        $matching->subjects()->attach($subject->id);

        $this->createTeacher('school', 'verified', ranking: 20);

        $response = $this->getJson("/api/teachers/search?subject_id={$subject->id}");

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($matching->id, $response->json('data.0.id'));
    }

    /**
     * المرحلة تُستنتَج من الباقات الفعلية القابلة للحجز (package_stage)، لا من
     * تصنيف عام يربط المادة بمرحلة (subject_stage) — راجع الاختبار التالي
     * الذي يثبت أن التصنيف العام وحده لم يعد كافياً لإظهار المعلم.
     */
    public function test_search_filters_by_stage(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);
        $stage = Stage::create(['code' => 'stg-'.uniqid(), 'name_ar' => 'مرحلة']);

        $matching = $this->createTeacher('school', 'verified', ranking: 10);
        $matchingPackage = $this->createPackage($matching, $subject, 100);
        $matchingPackage->stages()->attach($stage->id);

        $other = $this->createTeacher('school', 'verified', ranking: 20);
        $this->createPackage($other, $subject, 100);

        $response = $this->getJson("/api/teachers/search?stage_id={$stage->id}");

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($matching->id, $response->json('data.0.id'));
    }

    public function test_stage_filter_ignores_generic_subject_taxonomy_without_a_matching_package(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);
        $stage = Stage::create(['code' => 'stg-'.uniqid(), 'name_ar' => 'مرحلة']);
        $subject->stages()->attach($stage->id);

        $teacher = $this->createTeacher('school', 'verified', ranking: 10);
        $teacher->subjects()->attach($subject->id);
        $this->createPackage($teacher, $subject, 100);

        $response = $this->getJson("/api/teachers/search?stage_id={$stage->id}");

        $response->assertStatus(200);
        $this->assertCount(0, $response->json('data'));
    }

    public function test_search_filters_by_grade(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);

        $matching = $this->createTeacher('school', 'verified', ranking: 10);
        $matchingPackage = $this->createPackage($matching, $subject, 100);
        $matchingPackage->update(['grades' => [7, 8, 9]]);

        $other = $this->createTeacher('school', 'verified', ranking: 20);
        $otherPackage = $this->createPackage($other, $subject, 100);
        $otherPackage->update(['grades' => [10, 11, 12]]);

        $response = $this->getJson('/api/teachers/search?grade=8');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($matching->id, $response->json('data.0.id'));
    }

    public function test_search_filters_by_language(): void
    {
        $language = Language::create(['code' => substr(uniqid(), -6), 'name_ar' => 'لغة']);
        $matching = $this->createTeacher('school', 'verified', ranking: 10);
        $matching->languages()->attach($language->id);

        $this->createTeacher('school', 'verified', ranking: 20);

        $response = $this->getJson("/api/teachers/search?language_id={$language->id}");

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($matching->id, $response->json('data.0.id'));
    }

    public function test_search_filters_by_price_range(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);
        $cheap = $this->createTeacher('school', 'verified', ranking: 10);
        $this->createPackage($cheap, $subject, 100);

        $expensive = $this->createTeacher('school', 'verified', ranking: 20);
        $this->createPackage($expensive, $subject, 400);

        $response = $this->getJson('/api/teachers/search?min_price=200&max_price=500');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($expensive->id, $response->json('data.0.id'));
    }

    /**
     * فحص min_price/max_price يجب أن يتحقق من نفس الباقة لكلا الحدَّين معاً —
     * لا فحصين منفصلين (EXISTS باقة ≥ الحد الأدنى، وEXISTS باقة ≤ الحد الأقصى
     * بمعزل عن بعضهما). معلم لديه باقة رخيصة جداً وأخرى غالية جداً كلتاهما
     * خارج النطاق [200,500] يجب ألا يظهر، رغم أن كل حد على حدة "محقَّق" بباقة مختلفة.
     */
    public function test_search_price_range_requires_the_same_package_to_satisfy_both_bounds(): void
    {
        $subject = Subject::create(['code' => 'ts-'.uniqid(), 'name_ar' => 'مادة']);

        $straddling = $this->createTeacher('school', 'verified', ranking: 10);
        $this->createPackage($straddling, $subject, 50); // أقل من الحد الأدنى
        $this->createPackage($straddling, $subject, 1000); // أعلى من الحد الأقصى

        $withinRange = $this->createTeacher('school', 'verified', ranking: 20);
        $this->createPackage($withinRange, $subject, 300);

        $response = $this->getJson('/api/teachers/search?min_price=200&max_price=500');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($withinRange->id, $response->json('data.0.id'));
    }

    /** أولاً من لديه باقة واحدة تحقق كل الفلاتر، ثم من يطابق ملفه فقط — مهما كان تقييمه أعلى */
    public function test_teachers_with_a_matching_package_come_before_profile_only_matches(): void
    {
        [$math, $physics] = [$this->createSubject(), $this->createSubject()];
        [$british, $american] = [$this->createCurriculum(), $this->createCurriculum()];

        $withPackage = $this->createTeacher('school', 'verified', ranking: 10);
        $this->createPackage($withPackage, $math, 100, $american, [9]);

        // ملفه يطابق، وباقتاه متفرقتان: كل فلتر محقَّق بباقة مختلفة لا بباقة واحدة
        $mixed = $this->createTeacher('school', 'verified', ranking: 90);
        $mixed->forceFill(['rating_avg' => 5])->save();
        $mixed->subjects()->attach([$math->id, $physics->id]);
        $mixed->curricula()->attach([$british->id, $american->id]);
        $this->createPackage($mixed, $math, 100, $british, [9]);
        $this->createPackage($mixed, $physics, 100, $american, [9]);

        // نفس الباقات المتفرقة لكن ملفه لا يُعلن شيئاً — لا يظهر إطلاقاً
        $scattered = $this->createTeacher('school', 'verified', ranking: 95);
        $this->createPackage($scattered, $math, 100, $british, [9]);
        $this->createPackage($scattered, $physics, 100, $american, [9]);

        $url = "/api/teachers/search?subject_id={$math->id}&curriculum_id={$american->id}&grade=9";
        $response = $this->getJson($url)->assertStatus(200);

        $this->assertSame([$withPackage->id, $mixed->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertSame([true, false], collect($response->json('data'))->pluck('has_matching_package')->all());

        // الأولوية تسري عبر الصفحات لا داخل الصفحة فقط
        $this->getJson("{$url}&per_page=1&page=1")->assertJsonPath('data.0.id', $withPackage->id)->assertJsonPath('meta.total', 2);
        $this->getJson("{$url}&per_page=1&page=2")->assertJsonPath('data.0.id', $mixed->id);

        // السعر لا يحققه إلا باقة فعلية
        $priced = $this->getJson("{$url}&min_price=50")->assertStatus(200);
        $this->assertSame([$withPackage->id], collect($priced->json('data'))->pluck('id')->all());
    }

    private function createSubject(): Subject
    {
        return Subject::create(['code' => 'ts-'.uniqid('', true), 'name_ar' => 'مادة']);
    }

    private function createCurriculum(): Curriculum
    {
        return Curriculum::create(['code' => 'c-'.uniqid('', true), 'name_ar' => 'منهج']);
    }

    private function createPackage(Teacher $teacher, Subject $subject, float $studentPrice, ?Curriculum $curriculum = null, ?array $grades = null): Package
    {
        $package = Package::create([
            'grades' => $grades,
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => $subject->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 1,
            'teacher_price' => $studentPrice * 0.6,
            'platform_margin_percent' => 40,
            'student_price' => $studentPrice,
            'platform_revenue' => $studentPrice * 0.4,
            'status' => 'active',
            'approved_at' => now(),
        ]);

        if ($curriculum) {
            $package->curricula()->attach($curriculum->id);
        }

        return $package;
    }

    private function createCourse(Teacher $teacher, string $status): Course
    {
        return Course::create([
            'teacher_id' => $teacher->id,
            'title' => 'دورة',
            'course_field_id' => CourseField::create(['code' => 'cf-'.uniqid(), 'name_ar' => 'مجال'])->id,
            'start_date' => now()->addWeek()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'total_sessions' => 5,
            'max_seats' => 10,
            'provider_price' => 100,
            'platform_margin_percent' => 50,
            'student_price' => 150,
            'platform_revenue' => 50,
            'status' => $status,
            'requires_laptop' => false,
            'materials_included' => true,
            'has_practical_exercises' => true,
            'sessions_recorded' => false,
        ]);
    }

    private function createTeacher(string $type, string $status, float $ranking): Teacher
    {
        $user = User::factory()->teacher()->create();

        return Teacher::create([
            'user_id' => $user->id,
            'teacher_type' => $type,
            'status' => $status,
            'ranking_score' => $ranking,
        ]);
    }
}
