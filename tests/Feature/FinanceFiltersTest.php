<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Income;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FinanceFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function storeUser(string $email = 'fin@example.com'): User
    {
        $tenant = Tenant::create([
            'name'                => 'Fin Store ' . $email,
            'type'                => Tenant::TYPE_STORE,
            'created_at'          => now(),
            'subscription_status' => Tenant::STATUS_ACTIVE,
            'subscribed_at'       => now(),
        ]);

        return User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Admin',
            'email'     => $email,
            'password'  => Hash::make('password'),
            'role'      => 'admin',
        ]);
    }

    private function expense(User $u, string $date, float $amount, string $cat = 'Реклама', ?string $desc = null): Expense
    {
        return Expense::create([
            'tenant_id' => $u->tenant_id, 'amount' => $amount, 'category' => $cat,
            'description' => $desc, 'date' => $date,
        ]);
    }

    private function income(User $u, string $date, float $amount, ?int $orderId = null, ?string $desc = null): Income
    {
        return Income::create([
            'tenant_id' => $u->tenant_id, 'amount' => $amount, 'date' => $date,
            'order_id' => $orderId, 'description' => $desc,
        ]);
    }

    private function props($response): array
    {
        return $response->inertiaPage()['props'];
    }

    public function test_month_filter_works_as_before(): void
    {
        $u = $this->storeUser();
        $this->expense($u, '2026-12-01', 100);
        $this->expense($u, '2026-12-31', 50);
        $this->expense($u, '2026-11-30', 999);
        $this->income($u, '2026-12-15', 300);

        $p = $this->props($this->actingAs($u)->get('/finances?month=2026-12'));

        $this->assertSame(150.0, (float) $p['totalExpenses']);
        $this->assertSame(300.0, (float) $p['totalIncome']);
        $this->assertSame(150.0, (float) $p['profit']);
        $this->assertSame('2026-12', $p['month']);
    }

    public function test_range_includes_boundary_dates_and_overrides_month(): void
    {
        $u = $this->storeUser();
        $this->expense($u, '2026-11-30', 10);
        $this->expense($u, '2026-12-01', 20);
        $this->expense($u, '2026-12-10', 30);
        $this->expense($u, '2026-12-11', 40);

        $p = $this->props($this->actingAs($u)->get('/finances?month=2026-01&from=2026-11-30&to=2026-12-10'));

        $this->assertSame(60.0, (float) $p['totalExpenses']);
        $this->assertSame('range', $p['filters']['mode']);
    }

    public function test_from_after_to_returns_error_and_falls_back_to_current_month(): void
    {
        $u = $this->storeUser();
        $this->expense($u, now()->toDateString(), 5);

        $p = $this->props($this->actingAs($u)->get('/finances?from=2026-12-10&to=2026-12-01'));

        $this->assertNotEmpty($p['filterErrors']);
        $this->assertSame('month', $p['filters']['mode']);
        $this->assertSame(now()->format('Y-m'), $p['filters']['month']);
    }

    public function test_invalid_month_does_not_crash(): void
    {
        $u = $this->storeUser();

        $this->actingAs($u)->get('/finances?month=garbage')->assertOk();
    }

    public function test_category_and_search_filters_and_chips(): void
    {
        $u = $this->storeUser();
        $this->expense($u, '2026-12-02', 100, 'Реклама', 'Facebook');
        $this->expense($u, '2026-12-03', 200, 'Связь', 'Телефон');
        $this->income($u, '2026-12-04', 70, null, 'Facebook partner');

        $p = $this->props($this->actingAs($u)->get('/finances?month=2026-12&category[]=Реклама'));
        $this->assertSame(100.0, (float) $p['totalExpenses']);
        // chips are computed without the category filter
        $this->assertEqualsCanonicalizing(['Реклама', 'Связь'], array_keys($p['byCategory']));

        $p = $this->props($this->actingAs($u)->get('/finances?month=2026-12&q=Facebook'));
        $this->assertSame(100.0, (float) $p['totalExpenses']);
        $this->assertSame(70.0, (float) $p['totalIncome']);
    }

    public function test_tenant_isolation(): void
    {
        $u1 = $this->storeUser('a@example.com');
        $u2 = $this->storeUser('b@example.com');
        $this->expense($u2, '2026-12-02', 500);

        $p = $this->props($this->actingAs($u1)->get('/finances?month=2026-12'));

        $this->assertSame(0.0, (float) $p['totalExpenses']);
    }

    public function test_update_own_expense_and_income(): void
    {
        $u = $this->storeUser();
        $e = $this->expense($u, '2026-12-02', 100);
        $i = $this->income($u, '2026-12-02', 100);

        $this->actingAs($u)->putJson("/finances/expenses/{$e->id}", [
            'amount' => 250, 'category' => 'Связь', 'description' => 'new', 'date' => '2026-12-05',
        ])->assertOk()->assertJson(['success' => true]);

        $this->actingAs($u)->putJson("/finances/income/{$i->id}", [
            'amount' => 321, 'source' => 'shop', 'description' => 'x', 'date' => '2026-12-06',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame(250.0, (float) $e->fresh()->amount);
        $this->assertSame('Связь', $e->fresh()->category);
        $this->assertSame(321.0, (float) $i->fresh()->amount);
    }

    public function test_update_validation_and_foreign_tenant(): void
    {
        $u1 = $this->storeUser('a@example.com');
        $u2 = $this->storeUser('b@example.com');
        $mine    = $this->expense($u1, '2026-12-02', 100);
        $foreign = $this->expense($u2, '2026-12-02', 100);

        $this->actingAs($u1)->putJson("/finances/expenses/{$mine->id}", [
            'amount' => 0, 'category' => 'Связь', 'date' => '2026-12-05',
        ])->assertStatus(422);

        $status = $this->actingAs($u1)->putJson("/finances/expenses/{$foreign->id}", [
            'amount' => 1, 'category' => 'Связь', 'date' => '2026-12-05',
        ])->status();
        $this->assertContains($status, [403, 404]);
        $this->assertSame(100.0, (float) $foreign->fresh()->amount);
    }

    public function test_automatic_income_cannot_be_edited_or_deleted(): void
    {
        $u = $this->storeUser();
        $order = Order::withoutGlobalScopes()->create([
            'tenant_id' => $u->tenant_id, 'full_name' => 'Иванов Иван', 'status' => 'Позвонить',
        ]);
        $auto = $this->income($u, '2026-12-02', 100, $order->id);

        $this->actingAs($u)->putJson("/finances/income/{$auto->id}", [
            'amount' => 1, 'date' => '2026-12-05',
        ])->assertStatus(403);

        $this->actingAs($u)->deleteJson("/finances/income/{$auto->id}")->assertStatus(403);

        $this->assertNotNull(Income::find($auto->id));
        $this->assertSame(100.0, (float) $auto->fresh()->amount);
    }

    public function test_manual_income_can_still_be_deleted(): void
    {
        $u = $this->storeUser();
        $i = $this->income($u, '2026-12-02', 100);

        $this->actingAs($u)->deleteJson("/finances/income/{$i->id}")
            ->assertOk()->assertJson(['success' => true]);

        $this->assertNull(Income::find($i->id));
    }
}
