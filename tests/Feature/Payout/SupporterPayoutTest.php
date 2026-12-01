<?php

namespace Tests\Feature\Payout;

use App\Exports\FinancePayoutsExport;
use App\Exports\SupporterPayoutsExport;
use App\Models\AcademicSupporter;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Student;
use App\Models\SupporterPayout;
use App\Models\SupportPackage;
use App\Models\SupportPackagePurchase;
use App\Models\User;
use App\Services\SupporterPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * مستحقات الداعمين الأكاديميين: يُستحق للداعم teacher_price الباقة عن كل اشتراك بمجرد تأكيد دفعه،
 * وزر التوليد الموحّد (finance/payouts/generate) يولّد للمعلمين والداعمين ورواتب الشهر معاً.
 */
class SupporterPayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-30 12:00:00'));
    }

    public function test_generation_creates_one_payout_per_supporter_with_every_unpaid_confirmed_purchase(): void
    {
        $first = $this->createSupporter('سارة');
        $package = $this->createPackage($first, 1000, 60);
        $this->purchase($package, '2026-10-05 10:00');
        // كوبون: مستحق الداعم يبقى 600
        $this->purchase($package, '2026-11-20 10:00', discount: 300);
        $this->purchase($package, null, status: 'pending_payment');
        $this->purchase($package, null, status: 'expired');

        $second = $this->createSupporter('خالد');
        $this->purchase($this->createPackage($second, 500, 50), '2026-11-29 09:00');

        $this->assertSame(2, app(SupporterPayoutService::class)->generateAll());

        $payout = SupporterPayout::where('academic_supporter_id', $first->id)->sole();
        $this->assertSame('2026-10-05', $payout->period_start->toDateString());
        $this->assertSame('2026-11-30', $payout->period_end->toDateString());
        $this->assertSame(2, $payout->purchases_count);
        $this->assertEquals(1200.0, (float) $payout->net_amount);
        $this->assertSame('pending', $payout->status);
        $this->assertCount(2, $payout->items);

        $this->assertEquals(250.0, (float) SupporterPayout::where('academic_supporter_id', $second->id)->value('net_amount'));
    }

    public function test_a_purchase_is_paid_out_only_once(): void
    {
        $supporter = $this->createSupporter('سارة');
        $package = $this->createPackage($supporter, 1000, 60);
        $this->purchase($package, '2026-11-10 10:00');

        $service = app(SupporterPayoutService::class);

        $this->assertSame(1, $service->generateAll());
        $this->assertSame(0, $service->generateAll());

        $this->purchase($package, '2026-11-30 11:00');

        $this->assertSame(1, $service->generateAll());
        $this->assertSame(2, SupporterPayout::count());
        $this->assertEquals(600.0, (float) SupporterPayout::latest('id')->value('net_amount'));
    }

    public function test_deleted_supporters_still_get_their_dues(): void
    {
        $supporter = $this->createSupporter('محذوف');
        $package = $this->createPackage($supporter, 400, 50);
        $this->purchase($package, '2026-11-10 10:00');
        $package->delete();
        $supporter->delete();

        $this->assertSame(1, app(SupporterPayoutService::class)->generateAll());
        $this->assertEquals(200.0, (float) SupporterPayout::sole()->net_amount);
    }

    public function test_finance_can_list_show_mark_paid_and_download_invoice(): void
    {
        $supporter = $this->createSupporter('سارة');
        $this->purchase($this->createPackage($supporter, 1000, 60), '2026-11-10 10:00');
        app(SupporterPayoutService::class)->generateAll();
        $payout = SupporterPayout::sole();

        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->as($token)->getJson('/api/supporter-payouts?status=pending&month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.0.supporterName', 'سارة')
            ->assertJsonPath('data.0.purchasesCount', 1);

        $this->as($token)->getJson("/api/supporter-payouts/{$payout->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.amount', 600);

        $this->as($token)->get("/api/supporter-payouts/{$payout->id}/invoice")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->as($token)->postJson("/api/supporter-payouts/{$payout->id}/mark-paid", ['transfer_reference' => 'TR-1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertSame('TR-1', $payout->fresh()->transfer_reference);

        $this->as($token)->postJson("/api/supporter-payouts/{$payout->id}/mark-paid")
            ->assertUnprocessable();
    }

    public function test_non_finance_users_are_forbidden(): void
    {
        $supporter = $this->createSupporter('سارة');
        $this->purchase($this->createPackage($supporter, 1000, 60), '2026-11-10 10:00');
        app(SupporterPayoutService::class)->generateAll();

        $token = $supporter->user->createToken('t')->plainTextToken;

        $this->as($token)->getJson('/api/supporter-payouts')->assertForbidden();
        $this->as($token)->postJson('/api/finance/payouts/generate')->assertForbidden();
    }

    public function test_export_downloads_excel(): void
    {
        Excel::fake();

        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->as($token)->get('/api/supporter-payouts/export')->assertOk();

        Excel::assertDownloaded('supporter-payouts.xlsx', fn ($export) => $export instanceof SupporterPayoutsExport);
    }

    public function test_comprehensive_export_downloads_one_workbook_with_three_sheets(): void
    {
        Excel::fake();

        $this->as(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->get('/api/finance/payouts/export?status=pending&month=2026-11')
            ->assertOk();

        Excel::assertDownloaded('finance-payouts.xlsx', fn (FinancePayoutsExport $export) => array_map(
            fn ($sheet) => $sheet->title(),
            $export->sheets(),
        ) === ['مستحقات المعلمين والمراكز', 'مستحقات الداعمين', 'كشف الرواتب']);
    }

    public function test_unified_button_generates_supporters_and_the_payroll_month(): void
    {
        $this->purchase($this->createPackage($this->createSupporter('سارة'), 1000, 60), '2026-11-10 10:00');
        Employee::create(['name' => 'موظف', 'base_salary' => 3000, 'currency' => 'AED']);

        $this->as(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->postJson('/api/finance/payouts/generate', ['month' => '2026-11'])
            ->assertCreated()
            ->assertJsonPath('data.teachers', 0)
            ->assertJsonPath('data.supporters', 1)
            ->assertJsonPath('data.employees', 1)
            ->assertJsonPath('data.month', '2026-11');

        $this->assertSame(1, SupporterPayout::count());
        $this->assertSame(1, EmployeeSalary::where('month', '2026-11')->count());
    }

    /** الزر الموحّد يولّد للشهر المختار فقط: اشتراك شهر آخر يبقى لتوليد شهره */
    public function test_unified_button_generates_supporters_of_the_chosen_month_only(): void
    {
        $package = $this->createPackage($this->createSupporter('سارة'), 1000, 60);
        $october = $this->purchase($package, '2026-10-20 10:00');
        $this->purchase($package, '2026-11-10 10:00');
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->as($token)->postJson('/api/finance/payouts/generate', ['month' => '2026-11'])
            ->assertJsonPath('data.supporters', 1);

        $november = SupporterPayout::sole();
        $this->assertSame(1, $november->purchases_count);
        $this->assertSame('2026-11-01', $november->period_start->toDateString());

        $this->as($token)->postJson('/api/finance/payouts/generate', ['month' => '2026-10'])
            ->assertJsonPath('data.supporters', 1);

        $this->assertNotNull($october->fresh()->supporterPayoutItem);
        $this->assertSame('2026-10-31', SupporterPayout::latest('id')->first()->period_end->toDateString());
    }

    /** عملة بلا سعر صرف ترفض التوليد كله قبل إنشاء أي كشف — لا معلمين/داعمين مولَّدين وحدهم */
    public function test_missing_exchange_rate_rejects_the_whole_generation(): void
    {
        $this->purchase($this->createPackage($this->createSupporter('سارة'), 1000, 60), '2026-11-10 10:00');
        Employee::create(['name' => 'موظف', 'base_salary' => 300, 'currency' => 'USD']);

        $this->as(User::factory()->admin()->create()->createToken('t')->plainTextToken)
            ->postJson('/api/finance/payouts/generate', ['month' => '2026-11'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rates.USD');

        $this->assertSame(0, SupporterPayout::count());
        $this->assertSame(0, EmployeeSalary::count());
    }

    private function createSupporter(string $name): AcademicSupporter
    {
        $user = User::factory()->create(['role' => 'academic_support', 'name' => $name]);

        return AcademicSupporter::create(['user_id' => $user->id]);
    }

    private function createPackage(AcademicSupporter $supporter, float $price, float $supporterPercent): SupportPackage
    {
        $supporterAmount = round($price * $supporterPercent / 100, 2);

        return SupportPackage::create([
            'academic_supporter_id' => $supporter->id,
            'title' => 'باقة '.uniqid(),
            'tier' => 'basic',
            'description' => 'وصف',
            'student_price' => $price,
            'supporter_profit_percent' => $supporterPercent,
            'platform_margin_percent' => 100 - $supporterPercent,
            'teacher_price' => $supporterAmount,
            'platform_revenue' => $price - $supporterAmount,
            'status' => 'active',
        ]);
    }

    private function purchase(SupportPackage $package, ?string $confirmedAt, float $discount = 0, string $status = 'confirmed'): SupportPackagePurchase
    {
        $student = Student::create([
            'user_id' => User::factory()->student()->create()->id,
            'education_type' => 'university',
        ]);

        return SupportPackagePurchase::create([
            'student_id' => $student->id,
            'academic_supporter_id' => $package->academic_supporter_id,
            'support_package_id' => $package->id,
            'amount' => (float) $package->student_price - $discount,
            'discount_amount' => $discount ?: null,
            'status' => $status,
            'confirmed_at' => $status === 'confirmed' ? $confirmedAt : null,
        ]);
    }
}
