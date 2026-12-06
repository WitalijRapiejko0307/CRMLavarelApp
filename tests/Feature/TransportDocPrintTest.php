<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PrintedDocument;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TransportDocs\TransportDocSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TransportDocPrintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    public function test_creating_an_order_redirects_to_the_orders_list(): void
    {
        $user = $this->createUser('admin');

        $this->actingAs($user)->post('/orders', [
            'full_name'  => 'Иванов Иван',
            'phone'      => '291234567',
            'status'     => 'Позвонить',
            'goods'      => ['Товар А'],
            'quantities' => [1],
            'prices'     => [10],
        ])->assertRedirect(route('orders.index'))
          ->assertSessionHas('message', 'Заказ создан.');
    }

    public function test_only_admin_and_manager_of_a_store_may_print(): void
    {
        $admin    = $this->createUser('admin');
        $tenantId = $admin->tenant_id;
        $manager  = $this->createUser('manager', $tenantId);
        $operator = $this->createUser('operator', $tenantId);
        $order    = $this->createOrder($tenantId);

        $this->actingAs($operator)->postJson('/transport-docs/check', ['type' => 'tn', 'ids' => [$order->id]])->assertForbidden();
        $this->actingAs($manager)->postJson('/transport-docs/check', ['type' => 'tn', 'ids' => [$order->id]])->assertOk();
        $this->actingAs($admin)->postJson('/transport-docs/check', ['type' => 'tn', 'ids' => [$order->id]])->assertOk();
    }

    public function test_call_center_cannot_print(): void
    {
        $cc = $this->createUser('admin', null, Tenant::TYPE_CALL_CENTER);

        $this->actingAs($cc)->postJson('/transport-docs/check', ['type' => 'tn', 'ids' => [1]])->assertForbidden();
        $this->actingAs($cc)->get('/transport-docs/print.pdf?type=tn&ids=1')->assertForbidden();
    }

    public function test_check_requires_shipper_settings(): void
    {
        $user  = $this->createUser('admin');
        $order = $this->createOrder($user->tenant_id);

        $this->actingAs($user)->postJson('/transport-docs/check', ['type' => 'tn', 'ids' => [$order->id]])
            ->assertOk()
            ->assertJsonCount(3, 'errors')
            ->assertJsonCount(0, 'orders');
    }

    public function test_check_skips_orders_with_wrong_status_any_delivery(): void
    {
        $user = $this->createUser('admin');
        $this->fillSettings($user->tenant_id);

        $good    = $this->createOrder($user->tenant_id);
        $status  = $this->createOrder($user->tenant_id, ['status' => 'Позвонить']);
        $courier = $this->createOrder($user->tenant_id, ['delivery_type' => 'courier']);
        $broken  = $this->createOrder($user->tenant_id, ['quantities' => [1, 2]]);

        $this->actingAs($user)->postJson('/transport-docs/check', [
            'type' => 'tn',
            'ids'  => [$good->id, $status->id, $courier->id, $broken->id],
        ])->assertOk()
          ->assertJsonCount(2, 'orders')
          ->assertJsonCount(2, 'problems')
          ->assertJsonPath('orders.0.id', $good->id)
          ->assertJsonPath('orders.1.id', $courier->id);
    }

    public function test_pdf_is_generated_and_logged(): void
    {
        $user = $this->createUser('admin');
        $this->fillSettings($user->tenant_id);
        $order = $this->createOrder($user->tenant_id);

        $response = $this->actingAs($user)->get('/transport-docs/print.pdf?type=tn&ids=' . $order->id);

        $response->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $this->assertDatabaseHas('printed_documents', [
            'tenant_id' => $user->tenant_id,
            'order_id'  => $order->id,
            'doc_type'  => 'tn',
            'copies'    => 2,
            'user_id'   => $user->id,
        ]);

        // повторная проверка сообщает, что документ уже печатался
        $this->actingAs($user)->postJson('/transport-docs/check', ['type' => 'tn', 'ids' => [$order->id]])
            ->assertJsonPath('orders.0.printed.by', 'Admin');
    }

    public function test_ttn_prints_four_copies_and_uses_product_weight(): void
    {
        $user = $this->createUser('admin');
        $this->fillSettings($user->tenant_id);
        Product::create(['tenant_id' => $user->tenant_id, 'name' => 'Товар А', 'weight' => 500]);
        $order = $this->createOrder($user->tenant_id);

        $this->actingAs($user)->get('/transport-docs/print.pdf?type=ttn&ids=' . $order->id)->assertOk();

        $log = PrintedDocument::withoutGlobalScopes()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(4, (int) $log->copies);
        $this->assertEqualsWithDelta(500.0, (float) $log->snapshot['weight_g'], 0.001);
    }

    public function test_order_that_needs_more_appendix_sheets_than_configured_is_not_printed(): void
    {
        $user = $this->createUser('admin');
        $this->fillSettings($user->tenant_id, ['appendix_sheets' => '0']);
        $order = $this->createOrder($user->tenant_id, [
            'goods' => ['A', 'B', 'C', 'D'], 'quantities' => [1, 1, 1, 1], 'prices' => [1, 1, 1, 1],
        ]);

        $this->actingAs($user)->get('/transport-docs/print.pdf?type=tn&ids=' . $order->id)->assertStatus(422);
        $this->assertSame(0, PrintedDocument::withoutGlobalScopes()->count());
    }

    public function test_settings_can_be_cleared_and_are_validated(): void
    {
        $user = $this->createUser('admin');
        $this->fillSettings($user->tenant_id, ['basis' => 'Договор 1']);

        $data = TransportDocSettings::load($user->tenant_id);
        $data['tn']['basis'] = '';

        $this->actingAs($user)->post('/settings/transport-docs', $data)->assertSessionHasNoErrors();
        $this->assertSame('', TransportDocSettings::load($user->tenant_id)['tn']['basis']);

        $data['tn']['vat'] = '15';
        $this->actingAs($user)->post('/settings/transport-docs', $data)->assertSessionHasErrors(['tn.vat']);
    }

    public function test_manager_cannot_change_settings(): void
    {
        $admin   = $this->createUser('admin');
        $manager = $this->createUser('manager', $admin->tenant_id);

        $this->actingAs($manager)
            ->post('/settings/transport-docs', TransportDocSettings::load($admin->tenant_id))
            ->assertForbidden();
    }

    // ─── helpers ─────────────────────────────────────────────────────────────

    private function createUser(string $role, ?int $tenantId = null, string $type = Tenant::TYPE_STORE): User
    {
        if ($tenantId === null) {
            $tenantId = Tenant::create([
                'name'                => 'Docs ' . uniqid(),
                'type'                => $type,
                'created_at'          => now(),
                'subscription_status' => Tenant::STATUS_ACTIVE,
                'subscribed_at'       => now(),
            ])->id;
        }

        return User::create([
            'tenant_id' => $tenantId,
            'name'      => ucfirst($role),
            'email'     => $role . '-' . uniqid() . '@example.com',
            'password'  => Hash::make('password'),
            'role'      => $role,
        ]);
    }

    /** @param array<string, string> $tn */
    private function fillSettings(int $tenantId, array $tn = []): void
    {
        $data = TransportDocSettings::load($tenantId);
        foreach (['tn', 'ttn'] as $doc) {
            $data[$doc]['shipper_name']    = 'ООО «Тест»';
            $data[$doc]['shipper_address'] = 'г. Минск, ул. Мира, 1';
            $data[$doc]['shipper_unp']     = '123456789';
            $data[$doc]['vat']             = '20';
        }
        $data['tn'] = array_merge($data['tn'], $tn);
        TransportDocSettings::save($tenantId, $data);
    }

    /** @param array<string, mixed> $overrides */
    private function createOrder(int $tenantId, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'tenant_id'     => $tenantId,
            'full_name'     => 'Иванов Иван',
            'status'        => 'Оформлен',
            'delivery_type' => 'belpost',
            'phone'         => '375291234567',
            'city'          => 'Минск',
            'street'        => 'Ленина',
            'building'      => '1',
            'goods'         => ['Товар А'],
            'quantities'    => [1],
            'prices'        => [10],
        ], $overrides));
    }
}
