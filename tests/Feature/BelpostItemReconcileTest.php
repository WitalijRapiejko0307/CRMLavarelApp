<?php

namespace Tests\Feature;

use App\Models\BelpostItemLog;
use App\Models\MailBatch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BelpostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BelpostItemReconcileTest extends TestCase
{
    use RefreshDatabase;

    private function setup3(): array
    {
        $tenant = Tenant::create([
            'name' => 'Recon Co', 'type' => Tenant::TYPE_STORE, 'created_at' => now(),
            'subscription_status' => Tenant::STATUS_ACTIVE, 'subscribed_at' => now(),
        ]);
        $user = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Admin', 'email' => 'recon-' . uniqid() . '@example.com',
            'password' => Hash::make('password'), 'role' => 'admin',
        ]);
        $batch = MailBatch::create([
            'tenant_id' => $tenant->id, 'batch_id' => '1235736', 'type' => 'ecommerce_light', 'who_pays' => 'Продавец',
            'label_size' => '150x100', 'belpost_committed' => false, 'status' => MailBatch::STATUS_DRAFT,
        ]);
        $this->actingAs($user);

        return [$tenant, $batch];
    }

    private function order(Tenant $t, MailBatch $b, array $o = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $t->id, 'full_name' => 'Иванов Иван Иванович', 'status' => 'Оформлен',
            'delivery_type' => 'belpost', 'mail_batch_id' => $b->id, 'phone' => '291234567',
            'city' => 'Минск', 'street' => 'Ленина', 'building' => '1',
            'goods' => ['Крем'], 'quantities' => [1], 'prices' => [20],
        ], $o));
    }

    public function test_create_item_is_idempotent_for_order_already_in_batch(): void
    {
        [$t, $batch] = $this->setup3();
        $order = $this->order($t, $batch, ['track_number' => 'PC111BY']);
        Http::fake();

        $r = (new BelpostService($t->id))->createItem($batch, $order, '1');

        $this->assertTrue($r['success']);
        $this->assertSame('PC111BY', $r['track_number']);
        Http::assertNothingSent();
    }

    public function test_reconcile_deletes_only_own_unlinked_items(): void
    {
        [$t, $batch] = $this->setup3();
        $this->order($t, $batch, ['track_number' => 'PC111BY']);
        BelpostItemLog::create(['tenant_id' => $t->id, 'mail_batch_id' => $batch->id, 'belpost_item_id' => '1',
            's10code' => 'PC111BY', 'status' => BelpostItemLog::LINKED]);
        BelpostItemLog::create(['tenant_id' => $t->id, 'mail_batch_id' => $batch->id, 'belpost_item_id' => '2',
            's10code' => 'PC222BY', 'status' => BelpostItemLog::DELETE_FAILED]);

        Http::fake([
            '*/item/batch-delete' => Http::response('', 204),
            '*/item*' => Http::response(['data' => [
                ['id' => 1, 's10code' => 'PC111BY'],
                ['id' => 2, 's10code' => 'PC222BY'],
                ['id' => 3, 's10code' => 'PC333BY', 'recipient_contact_widget_data' => ['person' => ['last_name' => 'Ручной']]],
            ]], 200),
        ]);

        $res = (new BelpostService($t->id))->reconcileBatch($batch);

        $this->assertSame(1, $res['deleted']);
        $this->assertCount(1, $res['foreign']);
        $this->assertSame('3', $res['foreign'][0]['id']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/item/batch-delete') && $req['ids'] === [2]);
        $this->assertSame(BelpostItemLog::DELETED, BelpostItemLog::where('belpost_item_id', '2')->value('status'));
    }

    public function test_reconcile_recognises_own_item_after_lost_response_by_fingerprint(): void
    {
        [$t, $batch] = $this->setup3();
        BelpostItemLog::create(['tenant_id' => $t->id, 'mail_batch_id' => $batch->id, 'status' => BelpostItemLog::PENDING,
            'phone' => '375291234567', 'last_name' => 'иванов', 'weight' => 100]);

        Http::fake([
            '*/item/batch-delete' => Http::response('', 204),
            '*/item*' => Http::response(['data' => [[
                'id' => 9, 's10code' => 'PC999BY', 'weight' => 100,
                'recipient_contact_widget_data' => ['person' => ['last_name' => 'Иванов', 'phone' => '375291234567']],
            ]]], 200),
        ]);

        $res = (new BelpostService($t->id))->reconcileBatch($batch);

        $this->assertSame(1, $res['deleted']);
        $this->assertSame([], $res['foreign']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/item/batch-delete') && $req['ids'] === [9]);
    }

    public function test_process_order_endpoint_does_not_resend_already_tracked_order(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        [$t, $batch] = $this->setup3();
        $order = $this->order($t, $batch, ['track_number' => 'PC111BY', 'phone' => '375291234567']);
        Http::fake();

        $this->postJson("/belpost/batches/{$batch->id}/items", ['order_id' => $order->id])
            ->assertOk()
            ->assertJson(['success' => true, 'track_number' => 'PC111BY']);

        Http::assertNothingSent();
        $this->assertSame(0, BelpostItemLog::count());
    }

    // ── createItem end-to-end (poste restante keeps the address step trivial) ──

    private function flowOrder(Tenant $t, MailBatch $b): Order
    {
        \App\Models\Product::create(['tenant_id' => $t->id, 'name' => 'Крем', 'stock' => 10, 'weight' => 100]);
        \App\Models\TenantSetting::put($t->id, 'auth_token_bp', 'fake');
        \App\Models\TenantSetting::put($t->id, 'belpost_sender_email', 'shop@example.com');

        return $this->order($t, $b, [
            'status' => 'Отправить', 'phone' => '375291234567', 'poste_restante' => true,
            'street' => Order::POSTE_RESTANTE_STREET, 'building' => null, 'belpost_address_id' => '123',
        ]);
    }

    private function okItem(int $id, string $code, string $city = 'Минск'): array
    {
        return [
            'id' => $id, 's10code' => $code, 'weight' => 100,
            'recipient_contact_widget_data' => [
                'person'  => ['last_name' => 'Иванов', 'first_name' => 'Иван', 'phone' => '375291234567'],
                'address' => ['id' => '999', 'city' => $city, 'street' => '', 'postcode' => '220000'],
            ],
        ];
    }

    public function test_address_mismatch_keeps_item_records_track_and_returns_warning(): void
    {
        [$t, $batch] = $this->setup3();
        $order = $this->flowOrder($t, $batch);

        Http::fake([
            '*/item/batch-delete' => Http::response('', 204),
            '*/item' => Http::response($this->okItem(77, 'PC777BY', 'Гомель'), 201),
        ]);

        $r = (new BelpostService($t->id))->createItem($batch, $order);

        $this->assertTrue($r['success']);
        $this->assertSame('PC777BY', $r['track_number']);
        $this->assertStringContainsString('Гомель', $r['address_warning']);
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/item/batch-delete'));

        $order->refresh();
        $this->assertSame('PC777BY', $order->track_number);
        $this->assertSame('Оформлен', $order->status);
        $this->assertSame($batch->id, $order->mail_batch_id);
        $this->assertSame('77', $order->belpost_mailing_item_id);
        $this->assertSame(BelpostItemLog::LINKED, BelpostItemLog::first()->status);

        // retry must not create a second item
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake();
        $again = (new BelpostService($t->id))->createItem($batch, $order->fresh());
        $this->assertTrue($again['success']);
        Http::assertNothingSent();
    }

    public function test_incomplete_address_with_s10code_still_records_track_with_warning(): void
    {
        [$t, $batch] = $this->setup3();
        $order = $this->flowOrder($t, $batch);
        $item = $this->okItem(78, 'PC778BY');
        $item['recipient_contact_widget_data']['address'] = [];

        Http::fake(['*/item' => Http::response($item, 201)]);

        $r = (new BelpostService($t->id))->createItem($batch, $order);

        $this->assertTrue($r['success']);
        $this->assertNotEmpty($r['address_warning']);
        $this->assertSame('PC778BY', $order->fresh()->track_number);
    }

    public function test_response_without_s10code_deletes_created_item_and_fails(): void
    {
        [$t, $batch] = $this->setup3();
        $order = $this->flowOrder($t, $batch);
        $item = $this->okItem(79, '');
        $item['s10code'] = null;

        Http::fake([
            '*/item/batch-delete' => Http::response('', 204),
            '*/item' => Http::response($item, 201),
        ]);

        $r = (new BelpostService($t->id))->createItem($batch, $order);

        $this->assertFalse($r['success']);
        $this->assertSame('invalid_response', $r['error']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/item/batch-delete') && $req['ids'] === [79]);
        $this->assertNull($order->fresh()->track_number);
        $this->assertSame(BelpostItemLog::DELETED, BelpostItemLog::first()->status);
    }

    public function test_retry_after_timeout_removes_orphan_then_creates_exactly_one_item(): void
    {
        [$t, $batch] = $this->setup3();
        $order = $this->flowOrder($t, $batch);
        $svc = new BelpostService($t->id);

        // 1st attempt: connection lost, outcome unknown
        Http::fake(['*' => fn () => new \GuzzleHttp\Promise\RejectedPromise(new \GuzzleHttp\Exception\ConnectException('timeout', new \GuzzleHttp\Psr7\Request('POST', 'http://x')))]);
        try {
            $svc->createItem($batch, $order);
            $this->fail('expected exception');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('timeout', $e->getMessage());
        }
        $this->assertSame(BelpostItemLog::PENDING, BelpostItemLog::first()->status);

        Http::swap(new \Illuminate\Http\Client\Factory());
        // Belpost actually created item 50; retry must delete it and create a single new one
        Http::fake([
            '*/item/batch-delete' => Http::response('', 204),
            '*/item?*' => Http::response(['data' => [$this->okItem(50, 'PC050BY')], 'meta' => ['last_page' => 1]], 200),
            '*/item' => Http::response($this->okItem(51, 'PC051BY'), 201),
        ]);

        $r = $svc->createItem($batch, $order->fresh());

        $this->assertTrue($r['success']);
        $this->assertSame('PC051BY', $r['track_number']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/item/batch-delete') && $req['ids'] === [50]);
        $this->assertSame('PC051BY', $order->fresh()->track_number);
        $this->assertSame(BelpostItemLog::DELETED, BelpostItemLog::where('belpost_item_id', '50')->value('status'));
        $this->assertSame(BelpostItemLog::LINKED, BelpostItemLog::where('belpost_item_id', '51')->value('status'));

        // third click must not create anything
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake();
        $again = $svc->createItem($batch, $order->fresh());
        $this->assertTrue($again['success']);
        Http::assertNothingSent();
    }
}
