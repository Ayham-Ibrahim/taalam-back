<?php

namespace Tests\Feature\AcademicSupport;

use App\Models\AcademicSupporter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** الأدمن يصحح بريد الداعم الأكاديمي ورقمه — الداعم نفسه لا يغيّرهما من نفس المسار */
class AdminUpdatesAcademicSupporterAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_updates_the_supporter_email_and_phone(): void
    {
        $supporter = $this->supporter(['email' => 'old@example.com', 'phone' => '+949494949']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->putJson("/api/academic-supporters/{$supporter->id}", [
            'email' => 'new@example.com',
            'phone' => '0944123456',
        ])->assertOk();

        $user = $supporter->user->fresh();
        $this->assertSame('new@example.com', $user->email);
        $this->assertSame('0944123456', $user->phone);
        $this->assertSame('963944123456', $user->normalized_phone);
        $this->assertDatabaseHas('audit_logs', ['action' => 'academic_supporter.account_updated_by_admin']);
    }

    public function test_admin_cannot_use_a_taken_phone_or_email(): void
    {
        $supporter = $this->supporter(['email' => 'mine@example.com']);
        User::factory()->create(['email' => 'taken@example.com', 'phone' => '0501234567']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->putJson("/api/academic-supporters/{$supporter->id}", [
            'email' => 'taken@example.com',
            'phone' => '+971501234567',
        ])->assertStatus(422)->assertJsonValidationErrors(['email', 'phone']);
    }

    public function test_the_supporter_cannot_change_their_own_email_or_phone_here(): void
    {
        $supporter = $this->supporter(['email' => 'mine@example.com', 'phone' => '+971501234567']);

        $this->actingAs($supporter->user)->putJson("/api/academic-supporters/{$supporter->id}", [
            'bio' => 'نبذة',
            'email' => 'hijack@example.com',
            'phone' => '+971507654321',
        ])->assertOk();

        $user = $supporter->user->fresh();
        $this->assertSame('mine@example.com', $user->email);
        $this->assertSame('+971501234567', $user->phone);
    }

    private function supporter(array $user): AcademicSupporter
    {
        $user = User::factory()->create(['role' => 'academic_support', ...$user]);

        return AcademicSupporter::create(['user_id' => $user->id, 'status' => 'active']);
    }
}
