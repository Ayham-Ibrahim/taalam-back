<?php

namespace Tests\Feature\Report;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Employee;
use App\Models\Enrollment;
use App\Models\Expense;
use App\Models\Package;
use App\Models\Payment;
use App\Models\SessionAttendee;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Services\EmployeePayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * نمو المنصة: الفترة مقابل الفترة السابقة المماثلة، توزيع الرواتب بالأيام، نافذة تحويل التجربة،
 * والكاش، مع فصل المؤشرات غير المالية عن المحاسب.
 */
class GrowthReportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_compares_month_to_date_with_same_days_of_previous_month(): void
    {
        Carbon::setTestNow('2026-11-10 12:00:00');
        $admin = User::factory()->admin()->create();

        // تشرين الأول: طالب في 5 (ضمن المقارنة) وطالب في 20 (خارجها لأن المقارنة حتى 10)
        $this->student('2026-10-05');
        $this->student('2026-10-20');
        // تشرين الثاني: طالبان ذاتيان + مستورد + أنشأه الأدمن، وزائر حجز تجربة (لا يُحسب طالباً)
        $this->student('2026-11-02');
        $this->student('2026-11-03')->delete(); // المحذوف يبقى في أرقام التسجيل
        $this->student('2026-11-04', ['imported' => true, 'imported_by' => $admin->id, 'created_by' => $admin->id]);
        $this->student('2026-11-05', ['created_by' => $admin->id]);
        $this->student('2026-11-06', [], User::factory()->student()->create(['account_type' => User::ACCOUNT_GUEST]));

        // معلم سجّل بنفسه ووُثّق في تشرين الثاني + معلم دعاه الأدمن
        $teacher = $this->teacher('2026-11-01', '2026-11-06');
        $invited = $this->teacher('2026-11-03');
        AuditLog::create(['user_id' => $admin->id, 'action' => 'teacher.invited', 'model_type' => Teacher::class, 'model_id' => $invited->id]);

        // مدفوعات: 500 (100 للمنصة) في تشرين الأول، 800 + 400 (300 للمنصة) في تشرين الثاني
        $booking = $this->booking($teacher, $this->student('2026-09-01'));
        $this->payment($booking, 500, 100, '2026-10-04');
        $this->payment($booking, 800, 200, '2026-11-05');
        $this->payment($booking, 400, 100, '2026-11-08');

        $this->completedSession($booking, 1, '2026-11-07 10:00');

        $response = $this->withToken($admin->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk();

        $response->assertJsonPath('data.period.from', '2026-11-01')
            ->assertJsonPath('data.period.to', '2026-11-10')
            ->assertJsonPath('data.period.compareFrom', '2026-10-01')
            ->assertJsonPath('data.period.compareTo', '2026-10-10')
            ->assertJsonPath('data.kpis.finance.grossRevenue.current', 1200)
            ->assertJsonPath('data.kpis.finance.grossRevenue.previous', 500)
            ->assertJsonPath('data.kpis.finance.platformRevenue.changePct', 200)
            ->assertJsonPath('data.kpis.finance.averageOrderValue.current', 600)
            ->assertJsonPath('data.kpis.students.newStudents.current', 4)
            ->assertJsonPath('data.kpis.students.newStudents.previous', 1)
            ->assertJsonPath('data.kpis.students.newSelfRegistered.current', 2)
            ->assertJsonPath('data.kpis.students.newImported.current', 1)
            ->assertJsonPath('data.kpis.students.newByAdmin.current', 1)
            ->assertJsonPath('data.kpis.students.newSiblings.current', 0)
            ->assertJsonPath('data.kpis.students.newGuests.current', 1)
            ->assertJsonPath('data.kpis.students.activeStudents.current', 1)
            ->assertJsonPath('data.kpis.students.firstTimePayers.current', 0)
            ->assertJsonPath('data.kpis.students.firstTimePayers.previous', 1)
            ->assertJsonPath('data.kpis.teachers.newTeachers.current', 2)
            ->assertJsonPath('data.kpis.teachers.newTeachers.changePct', null)
            ->assertJsonPath('data.kpis.teachers.newSelfRegistered.current', 1)
            ->assertJsonPath('data.kpis.teachers.newByAdmin.current', 1)
            ->assertJsonPath('data.kpis.teachers.newlyVerified.current', 1)
            ->assertJsonPath('data.kpis.teachers.activeTeachers.current', 1)
            ->assertJsonPath('data.kpis.activity.completedSessions.current', 1)
            ->assertJsonCount(12, 'data.trend')
            ->assertJsonPath('data.trend.11.month', '2026-11')
            ->assertJsonPath('data.trend.11.platformRevenue', 300)
            ->assertJsonPath('data.trend.11.newStudents', 4)
            ->assertJsonPath('data.trend.10.newStudents', 2);
    }

    public function test_future_end_date_is_clamped_to_now(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        // ديسمبر "كاملاً" وهو لم يبدأ إلا اليوم ← يُقارن بنفس الجزء من نوفمبر لا بنوفمبر كاملاً
        $this->withToken($token)->getJson('/api/reports/growth?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.period.to', '2026-12-01')
            ->assertJsonPath('data.period.compareFrom', '2026-11-01')
            ->assertJsonPath('data.period.compareTo', '2026-11-01');

        $this->withToken($token)->getJson('/api/reports/growth?from=2026-12-05')->assertStatus(422);
    }

    public function test_months_after_last_generated_payroll_use_estimated_salaries(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        // كشف أكتوبر فقط مولَّد؛ نوفمبر لم يُولَّد بعد ← يُقدَّر بالراتب الأساسي (3000)
        Employee::create(['name' => 'سارة', 'base_salary' => 3000]);
        app(EmployeePayrollService::class)->generateMonth('2026-10');

        // اليوم الجاري لم ينتهِ: الأرباح حتى نهاية 19 في الفترتين
        // الحالية: 19/30 × 3000 (تقديري) = 1900؛ السابقة: 19/31 × 3000 (فعلي) = 1838.71
        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk()
            ->assertJsonPath('data.kpis.finance.salaries.current', 1900)
            ->assertJsonPath('data.kpis.finance.salaries.previous', 1838.71)
            ->assertJsonPath('data.kpis.finance.netProfit.current', -1900)
            ->assertJsonPath('data.kpis.finance.netProfit.previous', -1838.71)
            ->assertJsonPath('data.estimatedSalaryMonths.current', ['2026-11'])
            ->assertJsonPath('data.estimatedSalaryMonths.previous', [])
            ->assertJsonPath('data.trend.11.salariesEstimated', true)
            ->assertJsonPath('data.trend.11.netProfit', -1900)
            ->assertJsonPath('data.trend.10.salariesEstimated', false)
            ->assertJsonPath('data.trend.10.netProfit', -3000);
    }

    public function test_held_value_of_missed_sessions_is_separated_from_profit_growth(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        // حجز 4 جلسات: 100 للمعلم و60 للمنصة لكل جلسة
        $booking = $this->booking($this->teacher('2026-01-01'), $this->student('2026-01-01'));
        Booking::whereKey($booking->id)->update(['created_at' => Carbon::parse('2026-09-01')]);
        $booking->refresh();

        // أكتوبر: جلسة منعقدة (60). نوفمبر: منعقدة (60) + غياب معلم بلا تعويضية (100 + 60 محتجزة)
        // + غياب طالب بلا تعويضية (100 + 60 ربح فعلي للمنصة)
        $this->completedSession($booking, 1, '2026-10-05 10:00');
        $this->completedSession($booking, 2, '2026-11-05 10:00');
        $this->completedSession($booking, 3, '2026-11-06 10:00', ClassSession::OUTCOME_TEACHER_ABSENT, 0);
        $this->completedSession($booking, 4, '2026-11-07 10:00', ClassSession::OUTCOME_STUDENT_NO_SHOW, 0);

        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk()
            ->assertJsonPath('data.kpis.finance.heldSessionsProfit.current', 60)
            ->assertJsonPath('data.kpis.finance.studentNoShowProfit.current', 160)
            ->assertJsonPath('data.kpis.finance.teacherAbsentHeldValue.current', 160)
            ->assertJsonPath('data.kpis.finance.totalProfit.current', 380)
            ->assertJsonPath('data.kpis.finance.netProfit.current', 380)
            ->assertJsonPath('data.kpis.finance.netProfit.previous', 60)
            // بلا المحتجز لغياب المعلم وحده: غياب الطالب يبقى ربحاً
            ->assertJsonPath('data.kpis.finance.operatingNetProfit.current', 220)
            ->assertJsonPath('data.kpis.finance.operatingNetProfit.previous', 60)
            ->assertJsonPath('data.trend.11.teacherAbsentHeldValue', 160)
            ->assertJsonPath('data.trend.11.operatingNetProfit', 220);
    }

    public function test_expenses_are_subtracted_from_net_profit(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        // الحالية حتى نهاية 19 نوفمبر: 300 داخلها، و50 اليوم الجاري خارجها. السابقة (1-19 أكتوبر): 100
        Expense::create(['spent_on' => '2026-11-10', 'category' => 'marketing', 'amount' => 300]);
        Expense::create(['spent_on' => '2026-11-20', 'category' => 'tech', 'amount' => 50]);
        Expense::create(['spent_on' => '2026-10-05', 'category' => 'other', 'amount' => 100]);

        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk()
            ->assertJsonPath('data.kpis.finance.expenses.current', 300)
            ->assertJsonPath('data.kpis.finance.expenses.previous', 100)
            ->assertJsonPath('data.kpis.finance.netProfit.current', -300)
            ->assertJsonPath('data.kpis.finance.operatingNetProfit.current', -300)
            ->assertJsonPath('data.trend.10.netProfit', -100);
    }

    public function test_first_day_of_month_defaults_to_previous_full_month(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');

        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-11-01')
            ->assertJsonPath('data.period.to', '2026-11-30')
            ->assertJsonPath('data.period.compareFrom', '2026-10-01')
            ->assertJsonPath('data.period.compareTo', '2026-10-31');
    }

    public function test_profit_is_not_compared_for_a_partial_single_day(): void
    {
        Carbon::setTestNow('2026-11-20 09:00:00');

        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth?from=2026-11-20&to=2026-11-20')
            ->assertOk()
            ->assertJsonPath('data.kpis.finance.netProfit.current', null)
            ->assertJsonPath('data.kpis.finance.netProfit.previous', null)
            ->assertJsonPath('data.kpis.finance.paymentsCount.current', 0);
    }

    public function test_compares_two_chosen_months(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $booking = $this->booking($this->teacher('2026-01-01'), $this->student('2026-01-01'));
        $this->payment($booking, 300, 60, '2026-08-10');
        $this->payment($booking, 500, 100, '2026-11-03');
        $this->student('2026-08-15');

        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/reports/growth/months?first=2026-08&second=2026-11')
            ->assertOk()
            ->assertJsonPath('data.months.first.month', '2026-08')
            ->assertJsonPath('data.months.first.to', '2026-08-31')
            ->assertJsonPath('data.months.first.partial', false)
            ->assertJsonPath('data.months.second.to', '2026-11-20')
            ->assertJsonPath('data.months.second.partial', true)
            ->assertJsonPath('data.kpis.finance.grossRevenue.previous', 300)
            ->assertJsonPath('data.kpis.finance.grossRevenue.current', 500)
            ->assertJsonPath('data.kpis.finance.grossRevenue.change', 200)
            ->assertJsonPath('data.kpis.students.newStudents.previous', 1);

        $this->withToken($token)->getJson('/api/reports/growth/months?first=2026-11&second=2026-12')->assertStatus(422);
        $this->withToken($token)->getJson('/api/reports/growth/months?first=2026-13&second=2026-11')->assertStatus(422);
    }

    public function test_manual_subscriptions_are_counted_apart_from_paid_ones(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $teacher = $this->teacher('2026-01-01');

        $paid = $this->booking($teacher, $this->student('2026-01-01'));
        $manual = $this->booking($teacher, $this->student('2026-01-01'));
        Booking::whereKey($paid->id)->update(['confirmed_at' => Carbon::parse('2026-11-03')]);
        $admin = User::factory()->admin()->create();
        Booking::whereKey($manual->id)->update([
            'confirmed_at' => Carbon::parse('2026-11-04'),
            'is_manual' => true,
            'created_by_admin_id' => $admin->id,
            'manual_reason' => 'دفع نقدي',
        ]);

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk()
            ->assertJsonPath('data.kpis.activity.newBookings.current', 1)
            ->assertJsonPath('data.kpis.activity.manualSubscriptions.current', 1);
    }

    public function test_custom_range_compares_with_preceding_range_of_same_length(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth?from=2026-11-05&to=2026-11-14')
            ->assertOk()
            ->assertJsonPath('data.period.compareFrom', '2026-10-26')
            ->assertJsonPath('data.period.compareTo', '2026-11-04');
    }

    public function test_full_months_compare_with_the_same_number_of_full_months_before(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/reports/growth?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.period.compareFrom', '2026-10-01')
            ->assertJsonPath('data.period.compareTo', '2026-10-31');

        $this->withToken($token)->getJson('/api/reports/growth?from=2026-10-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.period.compareFrom', '2026-08-01')
            ->assertJsonPath('data.period.compareTo', '2026-09-30');
    }

    public function test_net_profit_prorates_monthly_salaries_by_days_in_period(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        Employee::create(['name' => 'سارة', 'base_salary' => 3000]);
        $payroll = app(EmployeePayrollService::class);
        $payroll->generateMonth('2026-10');
        $payroll->generateMonth('2026-11');

        // 5–14 نوفمبر: 10/30 من راتب نوفمبر = 1000
        // السابقة 26 أكتوبر – 4 نوفمبر: 6/31 من أكتوبر (580.65) + 4/30 من نوفمبر (400) — لا راتبا شهرين كاملين
        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth?from=2026-11-05&to=2026-11-14')
            ->assertOk()
            ->assertJsonPath('data.kpis.finance.netProfit.current', -1000)
            ->assertJsonPath('data.kpis.finance.netProfit.previous', -980.65);
    }

    public function test_trial_conversion_counts_payments_within_window_for_closed_windows_only(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $teacher = $this->teacher('2026-01-01');

        // السابقة (1–20 أكتوبر): دفع خلال 7 أيام (محوَّل) + دفع بعد 25 يوماً (خارج النافذة) = 50%
        $converted = $this->booking($teacher, $this->student('2026-01-01'), trial: true, createdAt: '2026-10-03');
        $this->payment($converted, 500, 100, '2026-10-10');
        $late = $this->booking($teacher, $this->student('2026-01-01'), trial: true, createdAt: '2026-10-05');
        $this->payment($late, 500, 100, '2026-10-30');

        // الحالية: تجربة 2 نوفمبر دفعت في 5 = 100%؛ تجربة 15 نوفمبر نافذتها مفتوحة فلا تدخل النسبة
        $current = $this->booking($teacher, $this->student('2026-01-01'), trial: true, createdAt: '2026-11-02');
        $this->payment($current, 500, 100, '2026-11-05');
        $this->booking($teacher, $this->student('2026-01-01'), trial: true, createdAt: '2026-11-15');

        $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk()
            ->assertJsonPath('data.kpis.activity.trialBookings.current', 2)
            ->assertJsonPath('data.kpis.activity.trialConversionRate.current', 100)
            ->assertJsonPath('data.kpis.activity.trialConversionRate.previous', 50);
    }

    public function test_fresh_bypasses_cache(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/reports/growth')->assertJsonPath('data.kpis.students.newStudents.current', 0);
        $this->student('2026-11-10');

        $this->withToken($token)->getJson('/api/reports/growth')->assertJsonPath('data.kpis.students.newStudents.current', 0);
        $this->withToken($token)->getJson('/api/reports/growth?fresh=1')
            ->assertJsonPath('data.kpis.students.newStudents.current', 1)
            ->assertJsonPath('data.trend.11.newStudents', 1);

        // الأشهر المنتهية تُمسح أيضاً (لا الشهر الحالي وحده)
        $this->student('2026-10-10');
        $this->withToken($token)->getJson('/api/reports/growth?fresh=1')->assertJsonPath('data.trend.10.newStudents', 1);

        // حد إعادة الحساب: 3 في الدقيقة لكل مستخدم
        $this->withToken($token)->getJson('/api/reports/growth?fresh=1')->assertOk();
        $this->withToken($token)->getJson('/api/reports/growth?fresh=1')->assertStatus(429);
    }

    public function test_accountant_sees_finance_only_and_others_are_forbidden(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $accountant = User::factory()->create(['role' => 'accountant']);
        $response = $this->withToken($accountant->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk();

        $this->assertSame(['finance'], array_keys($response->json('data.kpis')));
        $this->assertArrayNotHasKey('newStudents', $response->json('data.trend.0'));
        $this->assertNull($response->json('data.breakdowns'));

        $this->app['auth']->forgetGuards();
        $teacher = User::factory()->teacher()->create();
        $this->withToken($teacher->createToken('t')->plainTextToken)->getJson('/api/reports/growth')->assertForbidden();
    }

    public function test_breakdowns_show_new_teachers_and_students_by_curriculum_subject_and_grade(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $american = Curriculum::create(['code' => 'american', 'name_ar' => 'أمريكي']);
        $british = Curriculum::create(['code' => 'british', 'name_ar' => 'بريطاني']);
        $math = Subject::create(['code' => 'math-bd', 'name_ar' => 'رياضيات']);
        $physics = Subject::create(['code' => 'physics-bd', 'name_ar' => 'فيزياء']);

        // معلم جديد يدرّس منهجين ومادة واحدة لصفين
        $teacher = $this->teacher('2026-11-05');
        $teacher->curricula()->sync([$american->id, $british->id]);
        $teacher->subjects()->sync([$math->id]);
        $teacher->update(['grades' => [9, 10]]);

        // معلم قديم خارج الفترة — لا يُحتسب بالتوزيع
        $oldTeacher = $this->teacher('2026-01-01');
        $oldTeacher->curricula()->sync([$american->id]);

        // طالب 1: منهج وصف محدَّدان + أول حجز بمادة الفيزياء
        $student1 = $this->student('2026-11-03', ['curriculum_id' => $american->id, 'grade' => 9]);
        $this->bookingWithSubject($this->teacher('2026-01-01'), $student1, $physics, '2026-11-04');

        // طالب 2: بلا منهج/صف محدَّد وبلا أي حجز — يدخل توزيع المنهج/الصف بخانة "غير محدَّد"، ويغيب عن توزيع المادة
        $this->student('2026-11-06');

        // طالب 3: حجزان بمادتين مختلفتين — يُحتسب بالمادة الأسبق (رياضيات) لا الأحدث (فيزياء)
        $student3 = $this->student('2026-11-07');
        $sameTeacher = $this->teacher('2026-01-01');
        $this->bookingWithSubject($sameTeacher, $student3, $physics, '2026-11-10');
        $this->bookingWithSubject($sameTeacher, $student3, $math, '2026-11-08');

        // طالب 4: بلا حجز باقة إطلاقاً، بس مسجَّل بدورة (رياضيات) — يُحتسب أيضاً من Enrollment لا Booking فقط
        // (الدورات حصراً لمراكز التدريب/معلمي الجامعات — قيد DB trigger)
        $student4 = $this->student('2026-11-09');
        $trainingCenter = Teacher::create(['user_id' => User::factory()->teacher()->create()->id, 'teacher_type' => 'training_center', 'status' => 'verified']);
        $this->enrollmentWithSubject($trainingCenter, $student4, $math, '2026-11-09');

        $response = $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk();

        $teacherCurricula = collect($response->json('data.breakdowns.teachers.curricula'));
        $this->assertEqualsCanonicalizing([$american->id, $british->id], $teacherCurricula->pluck('id')->all());
        $this->assertSame(1, $teacherCurricula->firstWhere('id', $american->id)['count']);
        $this->assertSame(1, $teacherCurricula->firstWhere('id', $british->id)['count']);

        $teacherSubjects = collect($response->json('data.breakdowns.teachers.subjects'));
        $this->assertSame([$math->id], $teacherSubjects->pluck('id')->all());
        $this->assertSame(1, $teacherSubjects->first()['count']);

        $teacherGrades = collect($response->json('data.breakdowns.teachers.grades'));
        $this->assertSame([9, 10], $teacherGrades->pluck('grade')->all());
        $this->assertSame([1, 1], $teacherGrades->pluck('count')->all());

        $studentCurricula = collect($response->json('data.breakdowns.students.curricula'));
        $this->assertSame(1, $studentCurricula->firstWhere('id', $american->id)['count']);
        $this->assertSame(3, $studentCurricula->firstWhere('id', null)['count']);

        $studentGrades = collect($response->json('data.breakdowns.students.grades'));
        $this->assertSame(1, $studentGrades->firstWhere('grade', 9)['count']);
        $this->assertSame(3, $studentGrades->firstWhere('grade', null)['count']);

        $studentSubjects = collect($response->json('data.breakdowns.students.subjects'));
        $this->assertCount(2, $studentSubjects);
        $this->assertSame(1, $studentSubjects->firstWhere('id', $physics->id)['count']);
        $this->assertSame(2, $studentSubjects->firstWhere('id', $math->id)['count']);
    }

    /**
     * نفس منطق has_sessions بصفحة "إدارة المعلمين" بالضبط: يشمل كل المعلمين (مش بس المسجَّلين حديثاً
     * بالفترة)، ويعتمد وجود حصة مجدوَلة ضمن الفترة بغض النظر عن حالتها.
     */
    public function test_breakdowns_show_teacher_session_activity_for_the_period(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        // معلم قديم (انضم قبل سنة) بس عنده حصة داخل الفترة الحالية — يُحتسب "لديهم جلسات"
        $activeOldTeacher = $this->teacher('2025-01-01');
        $this->classSession($activeOldTeacher, '2026-11-10');

        // معلم جديد بالفترة، بس حصته خارج الفترة تماماً — يُحتسب "ليس لديهم جلسات"
        $newTeacherNoSessionInRange = $this->teacher('2026-11-05');
        $this->classSession($newTeacherNoSessionInRange, '2026-01-01');

        // معلم بلا أي حصة إطلاقاً — "ليس لديهم جلسات"
        $this->teacher('2026-11-06');

        $response = $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk();

        $activity = collect($response->json('data.breakdowns.teachers.sessionActivity'))->keyBy('key');
        $this->assertSame(1, $activity['with_sessions']['count']);
        $this->assertSame(2, $activity['without_sessions']['count']);
    }

    /**
     * كل عنصر بتوزيعات المعلمين الجدد (منهج/مادة/صف) لازم ينقسم لديهم/ليس لديهم جلسات بنفس منطق
     * "نشاط الجلسات" أعلاه، ومجموعهما يساوي العدد الكلي للعنصر دائماً.
     */
    public function test_breakdowns_split_each_teacher_item_by_session_activity(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $american = Curriculum::create(['code' => 'american-sa', 'name_ar' => 'أمريكي']);
        $math = Subject::create(['code' => 'math-sa', 'name_ar' => 'رياضيات']);

        // معلمان جديدان بنفس المنهج/المادة/الصف — واحد عنده حصة بالفترة، والتاني بلا أي حصة
        $active = $this->teacher('2026-11-05');
        $active->curricula()->sync([$american->id]);
        $active->subjects()->sync([$math->id]);
        $active->update(['grades' => [9]]);
        $this->classSession($active, '2026-11-10');

        $inactive = $this->teacher('2026-11-06');
        $inactive->curricula()->sync([$american->id]);
        $inactive->subjects()->sync([$math->id]);
        $inactive->update(['grades' => [9]]);

        $response = $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk();

        $curricula = collect($response->json('data.breakdowns.teachers.curricula'))->firstWhere('id', $american->id);
        $this->assertSame(2, $curricula['count']);
        $this->assertSame(1, $curricula['withSessions']);
        $this->assertSame(1, $curricula['withoutSessions']);

        $subjects = collect($response->json('data.breakdowns.teachers.subjects'))->firstWhere('id', $math->id);
        $this->assertSame(2, $subjects['count']);
        $this->assertSame(1, $subjects['withSessions']);
        $this->assertSame(1, $subjects['withoutSessions']);

        $grades = collect($response->json('data.breakdowns.teachers.grades'))->firstWhere('grade', 9);
        $this->assertSame(2, $grades['count']);
        $this->assertSame(1, $grades['withSessions']);
        $this->assertSame(1, $grades['withoutSessions']);
    }

    /** نفس اختبار المعلمين أعلاه، بس لتوزيعات الطلاب — "حضور" الطالب يُحتسب عبر SessionAttendee لا ClassSession.teacher_id */
    public function test_breakdowns_split_each_student_item_by_session_activity(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $american = Curriculum::create(['code' => 'american-ssa', 'name_ar' => 'أمريكي']);
        $math = Subject::create(['code' => 'math-ssa', 'name_ar' => 'رياضيات']);
        $teacher = $this->teacher('2026-01-01');

        // طالبان جديدان بنفس المنهج/الصف/المادة (أول حجز) — واحد حاضر حصة بالفترة، والتاني لأ
        $attending = $this->student('2026-11-05', ['curriculum_id' => $american->id, 'grade' => 9]);
        $attendingBooking = $this->bookingWithSubject($teacher, $attending, $math, '2026-11-06');
        $session = ClassSession::create(['teacher_id' => $teacher->id, 'booking_id' => $attendingBooking->id, 'scheduled_at' => Carbon::parse('2026-11-10')]);
        SessionAttendee::create(['class_session_id' => $session->id, 'student_id' => $attending->id, 'booking_id' => $attendingBooking->id, 'attendance' => 'registered']);

        $notAttending = $this->student('2026-11-06', ['curriculum_id' => $american->id, 'grade' => 9]);
        $this->bookingWithSubject($teacher, $notAttending, $math, '2026-11-07');

        $response = $this->withToken(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth')
            ->assertOk();

        $curricula = collect($response->json('data.breakdowns.students.curricula'))->firstWhere('id', $american->id);
        $this->assertSame(2, $curricula['count']);
        $this->assertSame(1, $curricula['withSessions']);
        $this->assertSame(1, $curricula['withoutSessions']);

        $grades = collect($response->json('data.breakdowns.students.grades'))->firstWhere('grade', 9);
        $this->assertSame(2, $grades['count']);
        $this->assertSame(1, $grades['withSessions']);
        $this->assertSame(1, $grades['withoutSessions']);

        $subjects = collect($response->json('data.breakdowns.students.subjects'))->firstWhere('id', $math->id);
        $this->assertSame(2, $subjects['count']);
        $this->assertSame(1, $subjects['withSessions']);
        $this->assertSame(1, $subjects['withoutSessions']);
    }

    private function classSession(Teacher $teacher, string $scheduledAt): ClassSession
    {
        $student = Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);
        $subject = Subject::create(['code' => 'cs-'.uniqid(), 'name_ar' => 'مادة']);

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
            'scheduled_at' => Carbon::parse($scheduledAt),
        ]);
    }

    /**
     * درج "نمو المنصة" الجانبي — كل فلتر هون لازم يرجّع بالضبط نفس الطلاب يلي بنى عليهم breakdowns
     * عدّه (curriculum_id/grade بما فيها "none"، subject_id عبر أول حجز، has_sessions).
     */
    public function test_students_drilldown_matches_breakdown_filters(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $american = Curriculum::create(['code' => 'american-sd', 'name_ar' => 'أمريكي']);
        $math = Subject::create(['code' => 'math-sd', 'name_ar' => 'رياضيات']);
        $physics = Subject::create(['code' => 'physics-sd', 'name_ar' => 'فيزياء']);
        $teacher = $this->teacher('2026-01-01');

        // مطابق تماماً: منهج+صف، أول حجز بالرياضيات، وحصة داخل الفترة
        $matching = $this->student('2026-11-05', ['curriculum_id' => $american->id, 'grade' => 9]);
        $matchingBooking = $this->bookingWithSubject($teacher, $matching, $math, '2026-11-06');
        $session = ClassSession::create(['teacher_id' => $teacher->id, 'booking_id' => $matchingBooking->id, 'scheduled_at' => Carbon::parse('2026-11-10')]);
        SessionAttendee::create(['class_session_id' => $session->id, 'student_id' => $matching->id, 'booking_id' => $matchingBooking->id, 'attendance' => 'registered']);

        // نفس منهج/صف/مادة، بس بلا أي حصة إطلاقاً
        $noSession = $this->student('2026-11-06', ['curriculum_id' => $american->id, 'grade' => 9]);
        $this->bookingWithSubject($teacher, $noSession, $math, '2026-11-07');

        // نفس منهج/صف، بس أول مادة فيزياء لا رياضيات
        $differentSubject = $this->student('2026-11-07', ['curriculum_id' => $american->id, 'grade' => 9]);
        $this->bookingWithSubject($teacher, $differentSubject, $physics, '2026-11-08');

        // بلا منهج ولا صف محدَّدين إطلاقاً
        $unspecified = $this->student('2026-11-08');

        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;
        $period = 'joined_from=2026-11-01&joined_to=2026-11-30';

        $byCurriculumGrade = $this->withToken($token)
            ->getJson("/api/reports/growth/students?curriculum_id={$american->id}&grade=9&{$period}")
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$matching->id, $noSession->id, $differentSubject->id],
            collect($byCurriculumGrade->json('data'))->pluck('id')->all(),
        );

        $bySubject = $this->withToken($token)
            ->getJson("/api/reports/growth/students?subject_id={$math->id}&{$period}")
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$matching->id, $noSession->id],
            collect($bySubject->json('data'))->pluck('id')->all(),
        );

        $withSessions = $this->withToken($token)
            ->getJson("/api/reports/growth/students?has_sessions=yes&{$period}&sessions_from=2026-11-01&sessions_to=2026-11-30")
            ->assertOk();
        $this->assertSame([$matching->id], collect($withSessions->json('data'))->pluck('id')->all());

        $none = $this->withToken($token)
            ->getJson("/api/reports/growth/students?curriculum_id=none&grade=none&{$period}")
            ->assertOk();
        $this->assertSame([$unspecified->id], collect($none->json('data'))->pluck('id')->all());

        $this->app['auth']->forgetGuards();
        $accountant = User::factory()->create(['role' => 'accountant']);
        $this->withToken($accountant->createToken('t')->plainTextToken)
            ->getJson('/api/reports/growth/students')
            ->assertForbidden();
    }

    public function test_period_validation(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/reports/growth?from=2026-11-10&to=2026-11-01')->assertStatus(422);
        $this->withToken($token)->getJson('/api/reports/growth?from=2024-01-01&to=2026-11-01')->assertStatus(422);
    }

    private function student(string $createdAt, array $attributes = [], ?User $user = null): Student
    {
        $user ??= User::factory()->student()->create();
        $student = Student::create(['user_id' => $user->id, 'education_type' => 'school'] + $attributes);
        Student::whereKey($student->id)->update(['created_at' => Carbon::parse($createdAt)]);

        return $student->fresh();
    }

    private function teacher(string $createdAt, ?string $verifiedAt = null): Teacher
    {
        $teacher = Teacher::create(['user_id' => User::factory()->teacher()->create()->id, 'teacher_type' => 'school', 'status' => 'verified']);
        Teacher::whereKey($teacher->id)->update([
            'created_at' => Carbon::parse($createdAt),
            'verified_at' => $verifiedAt ? Carbon::parse($verifiedAt) : null,
        ]);

        return $teacher->fresh();
    }

    private function booking(Teacher $teacher, Student $student, bool $trial = false, ?string $createdAt = null): Booking
    {
        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => Subject::create(['code' => 'g-'.uniqid(), 'name_ar' => 'مادة'])->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 4,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 640,
            'platform_revenue' => 240,
            'status' => 'active',
            'approved_at' => now(),
            'is_trial' => $trial,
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

        if ($createdAt) {
            Booking::whereKey($booking->id)->update(['created_at' => Carbon::parse($createdAt)]);
        }

        return $booking->fresh();
    }

    private function bookingWithSubject(Teacher $teacher, Student $student, Subject $subject, string $createdAt): Booking
    {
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
        Booking::whereKey($booking->id)->update(['created_at' => Carbon::parse($createdAt)]);

        return $booking->fresh();
    }

    private function enrollmentWithSubject(Teacher $teacher, Student $student, Subject $subject, string $createdAt): Enrollment
    {
        $field = \App\Models\CourseField::create(['code' => 'field-'.uniqid(), 'name_ar' => 'مجال']);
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

        $enrollment = Enrollment::create([
            'reference' => 'EN-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'course_id' => $course->id,
            'teacher_id' => $teacher->id,
            'amount_paid' => 150,
            'provider_amount' => 100,
            'platform_amount' => 50,
            'margin_percent_snapshot' => 50,
            'status' => 'confirmed',
        ]);
        Enrollment::whereKey($enrollment->id)->update(['created_at' => Carbon::parse($createdAt)]);

        return $enrollment->fresh();
    }

    private function payment(Booking $booking, float $amount, float $platform, string $paidAt): void
    {
        Payment::create([
            'booking_id' => $booking->id,
            'student_id' => $booking->student_id,
            'amount' => $amount,
            'provider_amount' => $amount - $platform,
            'platform_amount' => $platform,
            'currency' => 'AED',
            'method' => 'stripe',
            'status' => 'paid',
            'paid_at' => Carbon::parse($paidAt),
        ]);
    }

    private function completedSession(Booking $booking, int $sequence, string $scheduledAt, string $outcome = ClassSession::OUTCOME_ATTENDED, float $percent = 100): void
    {
        $session = $booking->sessions()->create([
            'teacher_id' => $booking->teacher_id,
            'sequence_no' => $sequence,
            'scheduled_at' => Carbon::parse($scheduledAt),
            'duration_min' => 60,
            'status' => 'completed',
            'attendance_outcome' => $outcome,
            'teacher_payout_percent' => $percent,
        ]);

        $attendee = SessionAttendee::create([
            'class_session_id' => $session->id,
            'student_id' => $booking->student_id,
            'booking_id' => $booking->id,
            'attendance' => 'registered',
        ]);
        // سطر الحضور أُنشئ عند الحجز — وإلا عُدّ منضماً بعد الجلسة
        SessionAttendee::whereKey($attendee->id)->update(['created_at' => $booking->created_at]);
    }
}
