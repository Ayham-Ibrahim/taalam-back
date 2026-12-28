<?php

namespace Tests\Feature\SupportPackagePurchase;

use App\Models\AcademicSupporter;
use App\Models\SupportPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * رابط مشاركة مباشر لباقة دعم واحدة — بلا تسجيل دخول، وبلا كشف أي شيء عن الداعم
 * نفسه (لا اسمه، لا باقاته الأخرى)، راجع PublicSupportPackageController.
 */
class PublicSupportPackageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_view_an_active_support_package_by_its_direct_link(): void
    {
        $package = $this->packageWithStatus('active');

        $response = $this->getJson("/api/support-packages/{$package->id}/public")->assertOk();

        $response->assertJsonFragment([
            'id' => $package->id,
            'title' => $package->title,
            'tier' => 'basic',
            'price' => 1000.0,
        ]);
        $response->assertJsonMissing(['name', 'bio', 'teacherId', 'qualification']);
    }

    public function test_a_disabled_support_package_is_not_viewable_via_its_public_link(): void
    {
        $package = $this->packageWithStatus('disabled');

        $this->getJson("/api/support-packages/{$package->id}/public")->assertStatus(404);
    }

    public function test_the_endpoint_requires_no_authentication(): void
    {
        $package = $this->packageWithStatus('active');

        // بلا أي Authorization header أو Sanctum guard — تماماً متل زائر حقيقي
        $this->getJson("/api/support-packages/{$package->id}/public")
            ->assertOk()
            ->assertJsonPath('data.id', $package->id);
    }

    private function packageWithStatus(string $status): SupportPackage
    {
        $supporterUser = User::factory()->create(['role' => 'academic_support']);
        $supporter = AcademicSupporter::create(['user_id' => $supporterUser->id, 'status' => 'active']);

        return SupportPackage::create([
            'academic_supporter_id' => $supporter->id,
            'title' => 'باقة '.uniqid(),
            'tier' => 'basic',
            'description' => 'وصف',
            'student_price' => 1000,
            'supporter_profit_percent' => 30,
            'platform_margin_percent' => 70,
            'teacher_price' => 300,
            'platform_revenue' => 700,
            'status' => $status,
        ]);
    }
}
