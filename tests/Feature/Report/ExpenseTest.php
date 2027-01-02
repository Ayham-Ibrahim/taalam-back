<?php

namespace Tests\Feature\Report;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** مصاريف المنصة: إضافة وتعديل وحذف وفلترة للأدمن والمحاسب فقط */
class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_user_manages_expenses(): void
    {
        $token = User::factory()->create(['role' => 'accountant'])->createToken('t')->plainTextToken;

        $id = $this->withToken($token)->postJson('/api/expenses', [
            'spent_on' => '2026-10-15', 'category' => 'marketing', 'amount' => 750.5, 'note' => 'Meta — حملة الصف الرابع',
        ])->assertCreated()
            ->assertJsonPath('data.spentOn', '2026-10-15')
            ->assertJsonPath('data.category', 'marketing')
            ->assertJsonPath('data.amount', 750.5)
            ->json('data.id');

        Expense::create(['spent_on' => '2026-10-20', 'category' => 'tech', 'amount' => 40]);
        Expense::create(['spent_on' => '2026-11-02', 'category' => 'marketing', 'amount' => 100]);

        $this->withToken($token)->getJson('/api/expenses?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('additional_data.total', 790.5);

        $this->withToken($token)->getJson('/api/expenses?from=2026-10-01&to=2026-10-31&category=tech')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('additional_data.total', 40);

        $this->withToken($token)->putJson("/api/expenses/{$id}", ['spent_on' => '2026-10-16', 'category' => 'other', 'amount' => 800, 'note' => null])
            ->assertOk()
            ->assertJsonPath('data.amount', 800)
            ->assertJsonPath('data.category', 'other')
            ->assertJsonPath('data.note', null);

        $this->withToken($token)->postJson('/api/expenses', ['spent_on' => '2026-10-15', 'category' => 'marketing', 'amount' => 0])->assertStatus(422);
        $this->withToken($token)->postJson('/api/expenses', ['spent_on' => '2026-10-15', 'category' => 'food', 'amount' => 10])->assertStatus(422);

        $this->withToken($token)->deleteJson("/api/expenses/{$id}")->assertOk();
        $this->assertDatabaseMissing('expenses', ['id' => $id]);
    }

    public function test_non_finance_users_are_forbidden(): void
    {
        $token = User::factory()->teacher()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/expenses')->assertForbidden();
        $this->withToken($token)->postJson('/api/expenses', ['spent_on' => '2026-10-15', 'category' => 'other', 'amount' => 10])->assertForbidden();
    }
}
