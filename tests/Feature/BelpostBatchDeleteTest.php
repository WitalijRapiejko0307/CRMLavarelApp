<?php

namespace Tests\Feature;

use App\Models\BelpostLabelLog;
use App\Models\MailBatch;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BelpostBatchDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.belpost.by/api/v2/batch-mailing/list-delete';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    private function user(string $role = 'admin', ?Tenant $tenant = null): User
    {
        $tenant ??= Tenant::create([
            'name'                => 'Del Co',
            'type'                => Tenant::TYPE_STORE,
            'created_at'          => now(),
            'subscription_status' => Tenant::STATUS_ACTIVE,
            'subscribed_at'       => now(),
        ]);

        return User::create([
            'tenant_id' => $tenant->id,
            'name'      => ucfirst($role),
            'email'     => "{$role}-" . uniqid() . '@example.com',
            'password'  => Hash::make('password'),
            'role'      => $role,
        ]);
    }

    private function batch(User $user, array $o = []): MailBatch
    {
        return MailBatch::create(array_merge([
            'tenant_id'         => $user->tenant_id,
            'batch_id'          => '1357666',
            'type'              => 'ecommerce_light',
            'who_pays'          => 'Продавец',
            'label_size'        => '150x100',
            'belpost_committed' => true,
            'status'            => MailBatch::STATUS_COMMITTED,
        ], $o));
    }

    private function order(User $user, MailBatch $batch, array $o = []): Order
    {
        return Order::create(array_merge([
            'tenant_id'               => $user->tenant_id,
            'full_name'               => 'Иванов Иван Иванович',
            'status'                  => 'Оформлен',
            'delivery_type'           => 'belpost',
            'mail_batch_id'           => $batch->id,
            'track_number'            => 'BY123456789BY',
            'belpost_mailing_item_id' => 'item-1',
            'phone'                   => '291234567',
            'city'                    => 'Минск',
            'street'                  => 'Ленина',
            'building'                => '1',
            'goods'                   => ['Крем'],
            'quantities'              => [1],
            'prices'                  => [20],
        ], $o));
    }

    public function test_deletes_on_belpost_then_hides_batch_and_releases_orders(): void
    {
        Http::fake([self::URL => Http::response('', 204)]);
        $user  = $this->user();
        $batch = $this->batch($user);
        $order = $this->order($user, $batch);

        $this->actingAs($user)->postJson('/belpost/batches/delete', ['ids' => [$batch->id]])
            ->assertOk()->assertJson(['success' => true, 'deleted' => 1]);

        Http::assertSent(fn ($r) => $r->url() === self::URL && $r['ids'] === [1357666]);

        $this->assertSoftDeleted('mail_batches', ['id' => $batch->id]);
        $order->refresh();
        $this->assertSame('Отправить', $order->status);
        $this->assertNull($order->mail_batch_id);
        $this->assertNull($order->track_number);
        $this->assertNull($order->belpost_mailing_item_id);

        $history = OrderStatusHistory::where('order_id', $order->id)->latest('id')->first();
        $this->assertSame('Оформлен', $history->from_status);
        $this->assertSame('Отправить', $history->to_status);
        $this->assertSame($user->id, $history->user_id);
        $this->assertNotEmpty($history->note);

        $this->assertDatabaseHas('belpost_label_logs', [
            'mail_batch_id' => $batch->id,
            'user_id'       => $user->id,
            'kind'          => BelpostLabelLog::KIND_DELETE,
            'result'        => 'success',
            'orders_count'  => 1,
        ]);

        $this->actingAs($user)->get('/belpost')->assertOk()->assertInertia(fn ($p) => $p
            ->has('batches', 0)
            ->has('eligibleOrders', 1));
    }

    public function test_belpost_refusal_changes_nothing_in_crm(): void
    {
        Http::fake([self::URL => Http::response(['message' => 'Партия уже обработана'], 422)]);
        $user  = $this->user();
        $batch = $this->batch($user);
        $order = $this->order($user, $batch);

        $this->actingAs($user)->postJson('/belpost/batches/delete', ['ids' => [$batch->id]])
            ->assertStatus(422)->assertJson(['success' => false]);

        $this->assertNotSoftDeleted('mail_batches', ['id' => $batch->id]);
        $order->refresh();
        $this->assertSame('Оформлен', $order->status);
        $this->assertSame($batch->id, $order->mail_batch_id);
        $this->assertSame('BY123456789BY', $order->track_number);
        $this->assertDatabaseHas('belpost_label_logs', ['mail_batch_id' => $batch->id, 'kind' => 'delete', 'result' => 'error']);
    }

    public function test_batch_not_found_on_belpost_is_still_deleted_in_crm(): void
    {
        Http::fake([self::URL => Http::response(['message' => 'Not found'], 404)]);
        $user  = $this->user();
        $batch = $this->batch($user);
        $order = $this->order($user, $batch);

        $this->actingAs($user)->postJson('/belpost/batches/delete', ['ids' => [$batch->id]])
            ->assertOk()->assertJsonPath('results.0.already_deleted', true);

        $this->assertSoftDeleted('mail_batches', ['id' => $batch->id]);
        $this->assertSame('Отправить', $order->fresh()->status);
    }

    public function test_order_already_in_send_status_still_gets_history_note(): void
    {
        Http::fake([self::URL => Http::response('', 204)]);
        $user  = $this->user();
        $batch = $this->batch($user, ['belpost_committed' => false, 'status' => MailBatch::STATUS_DRAFT]);
        $order = $this->order($user, $batch, ['status' => 'Отправить', 'track_number' => null]);

        $this->actingAs($user)->postJson('/belpost/batches/delete', ['ids' => [$batch->id]])->assertOk();

        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id, 'from_status' => 'Отправить', 'to_status' => 'Отправить',
        ]);
        $this->assertNull($order->fresh()->mail_batch_id);
    }

    public function test_non_admin_cannot_delete(): void
    {
        Http::fake();
        $admin   = $this->user();
        $manager = $this->user('manager', Tenant::find($admin->tenant_id));
        $batch   = $this->batch($admin);

        $this->actingAs($manager)->postJson('/belpost/batches/delete', ['ids' => [$batch->id]])->assertForbidden();

        Http::assertNothingSent();
        $this->assertNotSoftDeleted('mail_batches', ['id' => $batch->id]);
    }

    public function test_cannot_delete_other_tenants_batch(): void
    {
        Http::fake();
        $user  = $this->user();
        $other = $this->user();
        $batch = $this->batch($other);

        $this->actingAs($user)->postJson('/belpost/batches/delete', ['ids' => [$batch->id]])
            ->assertStatus(422)->assertJsonPath('results.0.message', 'Партия не найдена');

        Http::assertNothingSent();
    }
}
