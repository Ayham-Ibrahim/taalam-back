<?php

namespace Tests\Feature\SupportPackagePurchase;

use App\Exports\FinanceBookingsExport;
use App\Exports\SupportPackagePurchasesExport;
use App\Models\AcademicSupporter;
use App\Models\Student;
use App\Models\SupportPackage;
use App\Models\SupportPackagePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class FinanceSupportPackagePurchasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_list_returns_purchases_shaped_like_bookings(): void
    {
        $package = $this->createPackage(price: 1000, supporterAmount: 300);
        $purchase = $this->purchase($package, amount: 900);

        $admin = User::factory()->admin()->create();
        $row = $this->as($admin->createToken('t')->plainTextToken)
            ->getJson('/api/support-package-purchases/finance')
            ->assertStatus(200)
            ->json('data.0');

        $this->assertSame($purchase->id, $row['id']);
        $this->assertSame('SP-'.str_pad((string) $purchase->id, 6, '0', STR_PAD_LEFT), $row['reference']);
        $this->assertSame($package->title, $row['package_title']);
        $this->assertEquals(900, $row['amount_paid']);
        $this->assertEquals(300, $row['supporter_amount']);
        $this->assertEquals(600, $row['platform_amount']);
        $this->assertSame('confirmed', $row['status']);
    }

    public function test_finance_list_filters_by_status_and_creation_date(): void
    {
        $package = $this->createPackage(price: 100, supporterAmount: 50);
        $inRange = $this->purchase($package, createdAt: '2026-11-10');
        $this->purchase($package, createdAt: '2026-11-16');
        $this->purchase($package, createdAt: '2026-11-12', status: 'expired');

        $admin = User::factory()->admin()->create();
        $ids = $this->as($admin->createToken('t')->plainTextToken)
            ->getJson('/api/support-package-purchases/finance?status=confirmed&date_from=2026-11-10&date_to=2026-11-15')
            ->assertStatus(200)
            ->json('data.*.id');

        $this->assertSame([$inRange->id], $ids);
    }

    public function test_only_finance_users_can_list_all_purchases(): void
    {
        $accountant = User::factory()->create(['role' => 'accountant']);
        $this->as($accountant->createToken('t')->plainTextToken)
            ->getJson('/api/support-package-purchases/finance')
            ->assertStatus(200);

        $this->as(User::factory()->student()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/support-package-purchases/finance')
            ->assertStatus(403);
    }

    public function test_bookings_export_adds_an_academic_support_sheet(): void
    {
        Excel::fake();

        $admin = User::factory()->admin()->create();
        $this->as($admin->createToken('t')->plainTextToken)
            ->get('/api/bookings/export')
            ->assertStatus(200);

        Excel::assertDownloaded('bookings.xlsx', fn (FinanceBookingsExport $export) => $export->sheets()[1] instanceof SupportPackagePurchasesExport);
    }

    private function createPackage(float $price, float $supporterAmount): SupportPackage
    {
        $supporterUser = User::factory()->create(['role' => 'academic_support']);
        $supporter = AcademicSupporter::create(['user_id' => $supporterUser->id]);

        return SupportPackage::create([
            'academic_supporter_id' => $supporter->id,
            'title' => 'باقة '.uniqid(),
            'tier' => 'basic',
            'description' => 'وصف',
            'student_price' => $price,
            'supporter_profit_percent' => $supporterAmount / $price * 100,
            'platform_margin_percent' => 100 - $supporterAmount / $price * 100,
            'teacher_price' => $supporterAmount,
            'platform_revenue' => $price - $supporterAmount,
            'status' => 'active',
        ]);
    }

    private function purchase(SupportPackage $package, ?float $amount = null, ?string $createdAt = null, string $status = 'confirmed'): SupportPackagePurchase
    {
        $student = Student::create([
            'user_id' => User::factory()->student()->create()->id,
            'education_type' => 'university',
        ]);

        $purchase = SupportPackagePurchase::create([
            'student_id' => $student->id,
            'academic_supporter_id' => $package->academic_supporter_id,
            'support_package_id' => $package->id,
            'amount' => $amount ?? $package->student_price,
            'status' => $status,
            'confirmed_at' => $status === 'confirmed' ? now() : null,
        ]);

        if ($createdAt) {
            $purchase->forceFill(['created_at' => $createdAt.' 12:00:00'])->save();
        }

        return $purchase;
    }
}
