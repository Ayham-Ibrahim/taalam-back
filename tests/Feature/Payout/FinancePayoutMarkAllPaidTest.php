<?php

namespace Tests\Feature\Payout;

use App\Models\AcademicSupporter;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Payout;
use App\Models\SupporterPayout;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** زر "تحديد الكل كمدفوع" في صفحة المستحقات المالية (finance/payouts/mark-paid) — تبويب واحد أو الثلاثة بفلتر الشهر */
class FinancePayoutMarkAllPaidTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_scope_marks_every_pending_statement_of_the_month(): void
    {
        $november = $this->teacherPayout('2026-11-01', '2026-11-30');
        $october = $this->teacherPayout('2026-10-01', '2026-10-31');
        $supporter = $this->supporterPayout('2026-11-01', '2026-11-30');
        $salary = $this->salary('2026-11');
        $octoberSalary = $this->salary('2026-10');

        $this->as($this->adminToken())
            ->postJson('/api/finance/payouts/mark-paid', ['scope' => 'all', 'month' => '2026-11'])
            ->assertOk()
            ->assertJsonPath('data.teachers', 1)
            ->assertJsonPath('data.supporters', 1)
            ->assertJsonPath('data.employees', 1);

        $this->assertSame('paid', $november->fresh()->status);
        $this->assertSame('paid', $supporter->fresh()->status);
        $this->assertSame('paid', $salary->fresh()->status);
        $this->assertSame('pending', $october->fresh()->status);
        $this->assertSame('pending', $octoberSalary->fresh()->status);
    }

    public function test_tab_scope_touches_only_that_tab_and_no_month_means_all_months(): void
    {
        $november = $this->teacherPayout('2026-11-01', '2026-11-30');
        $october = $this->teacherPayout('2026-10-01', '2026-10-31');
        $supporter = $this->supporterPayout('2026-11-01', '2026-11-30');
        $salary = $this->salary('2026-11');

        $this->as($this->adminToken())
            ->postJson('/api/finance/payouts/mark-paid', ['scope' => 'teachers'])
            ->assertOk()
            ->assertJsonPath('data.teachers', 2)
            ->assertJsonPath('data.supporters', 0)
            ->assertJsonPath('data.employees', 0);

        $this->assertSame('paid', $november->fresh()->status);
        $this->assertSame('paid', $october->fresh()->status);
        $this->assertSame('pending', $supporter->fresh()->status);
        $this->assertSame('pending', $salary->fresh()->status);
    }

    public function test_already_paid_statements_are_left_as_they_were(): void
    {
        $paidAt = now()->subWeek()->startOfSecond();
        $paid = $this->teacherPayout('2026-11-01', '2026-11-30', ['status' => 'paid', 'paid_at' => $paidAt]);

        $this->as($this->adminToken())
            ->postJson('/api/finance/payouts/mark-paid', ['scope' => 'teachers'])
            ->assertOk()
            ->assertJsonPath('data.teachers', 0);

        $this->assertTrue($paid->fresh()->paid_at->equalTo($paidAt));
    }

    public function test_scope_is_required_and_non_finance_users_are_forbidden(): void
    {
        $this->as($this->adminToken())
            ->postJson('/api/finance/payouts/mark-paid', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scope');

        $this->as(User::factory()->teacher()->create()->createToken('t')->plainTextToken)
            ->postJson('/api/finance/payouts/mark-paid', ['scope' => 'all'])
            ->assertForbidden();
    }

    private function adminToken(): string
    {
        return User::factory()->admin()->create()->createToken('t')->plainTextToken;
    }

    private function teacherPayout(string $start, string $end, array $attributes = []): Payout
    {
        $teacher = Teacher::create(['user_id' => User::factory()->teacher()->create()->id, 'teacher_type' => 'school', 'status' => 'verified']);

        return Payout::create([
            'teacher_id' => $teacher->id,
            'period_start' => $start,
            'period_end' => $end,
            'gross_amount' => 100,
            'net_amount' => 100,
            'sessions_count' => 1,
            'status' => 'pending',
            ...$attributes,
        ]);
    }

    private function supporterPayout(string $start, string $end): SupporterPayout
    {
        $supporter = AcademicSupporter::create(['user_id' => User::factory()->create(['role' => 'academic_support'])->id]);

        return SupporterPayout::create([
            'academic_supporter_id' => $supporter->id,
            'period_start' => $start,
            'period_end' => $end,
            'purchases_count' => 1,
            'net_amount' => 100,
        ]);
    }

    private function salary(string $month): EmployeeSalary
    {
        $employee = Employee::create(['name' => 'موظف '.uniqid(), 'base_salary' => 3000, 'currency' => 'AED']);

        return EmployeeSalary::create([
            'employee_id' => $employee->id,
            'month' => $month,
            'base_salary' => 3000,
            'net_amount' => 3000,
            'currency' => 'AED',
            'exchange_rate' => 1,
            'base_salary_aed' => 3000,
            'net_amount_aed' => 3000,
        ]);
    }
}
