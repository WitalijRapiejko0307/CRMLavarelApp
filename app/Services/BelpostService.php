<?php

namespace App\Services;

use App\Models\BelpostItemLog;
use App\Models\MailBatch;
use App\Models\Order;
use App\Models\Product;
use App\Models\TenantSetting;
use App\Support\BelpostBatchRules;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BelpostService
{
    private const API_BASE         = 'https://api.belpost.by';
    private const LIST_V1          = '/api/v1/batch-mailing/list';
    private const ITEM_V2          = '/api/v2/batch-mailing/list/{id}/item';
    private const COMMIT_V2        = '/api/v2/batch-mailing/list/{id}/commit';
    private const DELETE_V2        = '/api/v2/batch-mailing/list-delete';
    private const LIST_ITEMS_V2    = '/api/v2/batch-mailing/list/{id}/item';
    private const DELETE_ITEMS_V2  = '/api/v2/batch-mailing/list/{id}/item/batch-delete';

    private string $authToken;
    private string $elc;
    private int    $tenantId;

    public function __construct(int $tenantId)
    {
        $this->tenantId  = $tenantId;
        $this->authToken = TenantSetting::get('auth_token_bp', '');
        $this->elc       = TenantSetting::get('elc', '');
    }

    // ─── createList ───────────────────────────────────────────────────────────

    /**
     * Create a new batch-mailing list on Belpost API v1.
     * Mirrors GAS createList().
     *
     * @param  string $postalDeliveryType  Belpost type code (e.g. "parcel", "ecommerce")
     * @param  string $whoPays             'Покупатель' | 'Продавец'
     * @return MailBatch  Created and persisted batch record
     * @throws \RuntimeException on API or parsing error
     */
    public function createList(string $postalDeliveryType, string $whoPays, bool $isPartialReceipt = false): MailBatch
    {
        $response = Http::timeout(30)
            ->withHeaders($this->headers())
            ->post(self::API_BASE . self::LIST_V1, [
                'direction'            => 'internal',
                'payment_type'         => 'electronic_personal_account',
                'postal_delivery_type' => $postalDeliveryType,
                'negotiated_rate'      => '1',
                'is_declared_value'    => false,
                'is_partial_receipt'   => $isPartialReceipt,
                'is_priority'          => 0,
                'card_number'          => $this->elc,
            ]);

        if (!$response->successful()) {
            $this->throwApiError('createList', $response);
        }

        $data    = $response->json();
        $batchId = (string)($data['id'] ?? '');

        if (!$batchId) {
            // Полный ответ (часто HTML-страница сайта) — только в лог, клиенту — понятное пояснение.
            Log::error('Belpost createList: no batch id in response', [
                'tenant_id'    => $this->tenantId,
                'status'       => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'body'         => mb_substr($response->body(), 0, 1000),
            ]);

            throw new \RuntimeException(
                'Белпочта не вернула номер партии. Проверьте в Настройках токен Белпочты и ЭЛС '
                . '(должны быть заполнены и сохранены — рядом с токеном отображается «сохранено»). '
                . 'Если с ними всё в порядке, возможно, сервис Белпочты временно недоступен по техническим причинам — попробуйте позже.'
            );
        }

        return MailBatch::withoutGlobalScopes()->create([
            'tenant_id'          => $this->tenantId,
            'batch_id'           => $batchId,
            'type'               => $postalDeliveryType,
            'who_pays'           => $whoPays,
            'is_partial_receipt' => $isPartialReceipt,
            'label_size'         => TenantSetting::get('belpost_label_size', '150x100'),
            'status'             => MailBatch::STATUS_DRAFT,
        ]);
    }

    // ─── createItem ───────────────────────────────────────────────────────────

    /**
     * Create a single item in the batch on Belpost API v2.
     * Mirrors GAS createItem() payload construction.
     *
     * @param  MailBatch   $batch
     * @param  Order       $order
     * @param  string|null $belpostAddressId  Pre-resolved Belpost address id (from manual modal)
     * @return array  ['success' => bool, 'track_number' => string|null, 'error' => string|null]
     */
    public function createItem(MailBatch $batch, Order $order, ?string $belpostAddressId = null): array
    {
        $batch->refresh();

        // Idempotency: this order already has an item in this batch — a second POST would issue a new barcode.
        if (filled($order->track_number) && (int) $order->mail_batch_id === (int) $batch->id) {
            return ['success' => true, 'track_number' => $order->track_number, 'error' => null, 'error_message' => null, 'already_done' => true];
        }

        // A previous request may have ended with an unknown outcome (timeout) — clean up our own leftovers first.
        if (BelpostItemLog::withoutGlobalScopes()->where('mail_batch_id', $batch->id)
            ->whereIn('status', [BelpostItemLog::PENDING, BelpostItemLog::DELETE_FAILED])->exists()) {
            try {
                $this->reconcileBatch($batch);
            } catch (\Throwable $e) {
                Log::warning('BelpostService::createItem reconcile failed', ['batch_id' => $batch->id, 'error' => $e->getMessage()]);
            }
        }

        // ── 1. Address resolution ──
        // Priority: explicit param → persisted on order → autoResolve
        $addressId = $belpostAddressId ?? ($order->belpost_address_id ?: null);
        $resolvedItem = null;
        $isPosteRestante = (bool) $order->poste_restante;

        if (!$addressId) {
            /** @var AddressService $addressService */
            $addressService = app(AddressService::class);

            if ($isPosteRestante) {
                $resolvedItem = $addressService->autoResolveOnDemand((string) ($order->city ?? ''));
            } else {
                $streetForResolve = (string) ($order->street ?? '');
                $resolvedItem = $addressService->autoResolve(
                    (string) ($order->city ?? ''),
                    $streetForResolve,
                    (string) ($order->building ?? '')
                );
            }

            if (!$resolvedItem) {
                return [
                    'success'      => false,
                    'track_number' => null,
                    'error'        => 'address_not_found',
                    'error_message' => 'Адрес не найден в справочнике Белпочты',
                ];
            }

            $addressId = (string)$resolvedItem['id'];
        }

        // ── 2. Weight + cash_on_delivery + pre-API validation ──
        $totals = $this->calculateWeightAndCod($order);
        if (!$totals['ok']) {
            return [
                'success'       => false,
                'track_number'  => null,
                'error'         => 'goods_mismatch',
                'error_message' => $totals['error_message'],
            ];
        }

        $fullWeight      = $totals['weight'];
        $cashOnDelivery  = $totals['cod'];

        $batchType = (string) $batch->type;
        if ($error = BelpostBatchRules::validateWeight($batchType, $fullWeight)) {
            return [
                'success'       => false,
                'track_number'  => null,
                'error'         => 'validation',
                'error_message' => $error,
            ];
        }

        $isEcommerce  = str_contains($batchType, 'ecommerce');
        $senderEmail  = $isEcommerce ? (TenantSetting::get('belpost_sender_email', '') ?: '') : '';
        $shelfLifeRaw = $isEcommerce ? TenantSetting::get('shelf_life', '10') : null;

        if ($error = BelpostBatchRules::validateShelfLife($batchType, $shelfLifeRaw)) {
            return [
                'success'       => false,
                'track_number'  => null,
                'error'         => 'validation',
                'error_message' => $error,
            ];
        }

        if ($error = BelpostBatchRules::validateEcommerceEmail($batchType, $senderEmail)) {
            return [
                'success'       => false,
                'track_number'  => null,
                'error'         => 'validation',
                'error_message' => $error,
            ];
        }

        if ($batch->is_partial_receipt) {
            $linesCheck = $this->buildPartialReceiptLines($order);
            if (!$linesCheck['ok']) {
                return [
                    'success'       => false,
                    'track_number'  => null,
                    'error'         => 'validation',
                    'error_message' => $linesCheck['message'],
                ];
            }
        }

        // ── 3. FIO split ──
        [$lastName, $firstName, $secondName] = $this->splitFio((string)$order->full_name);

        // ── 4. Notification + email (ecommerce) ──
        $notification = $isEcommerce ? '5' : '0';
        $shelfLife    = $isEcommerce ? (string) (is_numeric($shelfLifeRaw) ? (int) $shelfLifeRaw : 10) : null;

        // ── 5. Recipient payment ──
        $whoPays          = $batch->who_pays ?? 'Покупатель';
        $recipientPayment = $whoPays !== 'Продавец';

        Log::info('BelpostService::createItem payment', [
            'batch_id'          => $batch->batch_id,
            'who_pays'          => $whoPays,
            'recipient_payment' => $recipientPayment,
            'order_id'          => $order->id,
        ]);

        // ── 6. Build payload (mirrors GAS createItem v2) ──
        $payload = [
            'recipient_contact_widget_data' => [
                'person' => [
                    'type'        => 'individual',
                    'first_name'  => $firstName,
                    'last_name'   => $lastName,
                    'second_name' => $secondName,
                    'email'       => null,
                    'phone'       => PhoneNormalizer::toInternationalDigits($order->phone),
                ],
                'address' => [
                    'id'           => $addressId,
                    'country_code' => 'BY',
                    'type'         => $isPosteRestante ? 'on_demand' : 'address',
                    'house'        => $isPosteRestante ? '' : trim((string) ($order->building ?? '')),
                    'cell_number'  => null,
                    'block'        => $isPosteRestante ? null : (($order->housing  ?? '') ?: null),
                    'flat'         => $isPosteRestante ? null : (($order->apartment ?? '') ?: null),
                ],
            ],
            's10code'               => '',
            'notification_s10code'  => '',
            'notification'          => $notification,
            'weight'                => $fullWeight,
            'count'                 => 1,
            'addons' => [
                'phone'                       => '',
                'email'                       => $senderEmail,
                'shelf_life'                  => $shelfLife,
                'declared_value'              => '',
                'cash_on_delivery'            => $cashOnDelivery,
                'careful_fragile'             => '',
                'hand_over_personally'        => null,
                'subpoena'                    => null,
                'service'                     => null,
                'government'                  => null,
                'military'                    => null,
                'description'                 => '',
                'bulky'                       => '',
                'recipient_payment'           => $recipientPayment,
                'partial_return'              => null,
                'documents_return'            => null,
                'deliver_to_work'             => null,
                'open_upon_delivery'          => null,
                'time_of_delivery'            => null,
                'free_return'                 => null,
                'notification'                => null,
                'coordinate_delivery_interval' => null,
            ],
        ];

        // ── 7. POST to Belpost (journal first: if the response is lost we still know we may own an item) ──
        $log = BelpostItemLog::withoutGlobalScopes()->create([
            'tenant_id'     => $this->tenantId,
            'mail_batch_id' => $batch->id,
            'order_id'      => $order->id,
            'status'        => BelpostItemLog::PENDING,
            'phone'         => $this->digits($payload['recipient_contact_widget_data']['person']['phone'] ?? ''),
            'last_name'     => mb_strtolower((string) $lastName),
            'weight'        => $fullWeight,
        ]);

        $url = self::API_BASE . str_replace('{id}', $batch->batch_id, self::ITEM_V2);
        // Timeout / connection error propagates: the journal row stays «pending» (unknown outcome).
        $response = Http::timeout(30)
            ->withHeaders($this->headers())
            ->post($url, $payload);

        if (!$response->successful()) {
            $log->update(['status' => BelpostItemLog::FAILED, 'error' => mb_substr($response->body(), 0, 500)]);
            $body   = $response->body();
            $detail = $this->extractErrorDetail($body);
            Log::warning('BelpostService::createItem HTTP error', [
                'order_id' => $order->id,
                'status'   => $response->status(),
                'body'     => $body,
            ]);
            return [
                'success'       => false,
                'track_number'  => null,
                'error'         => 'api_error',
                'error_message' => $this->formatApiErrorMessage($response->status(), $detail),
            ];
        }

        // ── 8. Parse v2 response ──
        $obj    = $response->json();
        $s10code = $obj['s10code'] ?? null;
        $widget  = $obj['recipient_contact_widget_data'] ?? null;
        $addr    = $widget['address'] ?? null;
        $respCity   = (string) ($addr['city'] ?? '');
        $respStreet = (string) ($addr['street'] ?? '');
        $respPostcode = (string) ($addr['postcode'] ?? '');
        $respAddressId = (string) ($addr['id'] ?? '');

        /** @var AddressService $addressService */
        $addressService = app(AddressService::class);

        $log->update([
            'belpost_item_id' => ($obj['id'] ?? null) !== null ? (string) $obj['id'] : null,
            's10code'         => $s10code ?: null,
        ]);

        $addressComplete = $s10code && $addr && $respCity && ($isPosteRestante || $respStreet);

        if ($s10code) {
            // The item exists on Belpost with a barcode: always record it in CRM (never leave an invisible blank).
            // An address that differs from the order is only a warning — the address id was sent by CRM itself,
            // so a mismatch is almost always a string-format difference, not a substituted address.
            $addressWarning = null;

            if ($addressComplete) {
                $sheetPostcode = $addressService->extractPostcodeFromCity((string) ($order->city ?? ''));
                $cityMatches = $isPosteRestante
                    ? (
                        ($respAddressId !== '' && $respAddressId === (string) $addressId)
                        || ($sheetPostcode && $respPostcode === $sheetPostcode)
                        || $addressService->addressPartsMatch((string) ($order->city ?? ''), $respCity)
                        || ($resolvedItem && $addressService->addressPartsMatch((string) ($resolvedItem['city'] ?? ''), $respCity))
                    )
                    : $addressService->addressPartsMatch((string) ($order->city ?? ''), $respCity);
                $streetMatches = $isPosteRestante
                    || $addressService->addressPartsMatch((string) ($order->street ?? ''), $respStreet);

                if (!($cityMatches && $streetMatches)) {
                    $addressWarning = "Белпочта вернула другой адрес: {$respCity}, {$respStreet}. Проверьте адрес в кабинете Белпочты";
                }
            } else {
                $addressWarning = 'Белпочта вернула неполный адрес. Проверьте адрес в кабинете Белпочты';
            }

            $itemId = (string) ($obj['id'] ?? '');

            // ── 9. Update order ──
            $order->update([
                'status'                  => 'Оформлен',
                'status_changed_at'       => now(),
                'track_number'            => $s10code,
                'mail_batch_id'           => $batch->id,
                'belpost_mailing_item_id' => $itemId !== '' ? $itemId : null,
            ]);

            $log->update(['status' => BelpostItemLog::LINKED]);

            Log::info('BelpostService::createItem success', [
                'order_id'        => $order->id,
                'track_number'    => $s10code,
                'item_id'         => $obj['id'] ?? null,
                'address_warning' => $addressWarning,
            ]);

            $result = ['success' => true, 'track_number' => $s10code, 'error' => null, 'error_message' => null];
            if ($addressWarning !== null) {
                $result['address_warning'] = $addressWarning;
            }

            return $result;
        }

        $this->discardCreatedItem($batch, $log, 'invalid_response');

        return [
            'success'       => false,
            'track_number'  => null,
            'error'         => 'invalid_response',
            'error_message' => 'Белпочта вернула неполный ответ (нет s10code или адреса)',
        ];
    }

    // ─── commitActiveList ─────────────────────────────────────────────────────

    /**
     * Commit the batch on Belpost API v2.
     * A successful HTTP response means the batch is formed; blanks are built in CRM.
     *
     * @throws \RuntimeException
     */
    public function commitActiveList(MailBatch $batch): void
    {
        $url = self::API_BASE . str_replace('{id}', $batch->batch_id, self::COMMIT_V2);

        $response = Http::timeout(30)
            ->withHeaders($this->headers())
            ->post($url);

        if (!$response->successful()) {
            $this->throwApiError('commitActiveList', $response);
        }
    }

    // ─── deleteList ───────────────────────────────────────────────────────────

    /**
     * Delete a batch on Belpost: POST /api/v2/batch-mailing/list-delete {"ids":[id]} → 204.
     *
     * @return bool true  — deleted now; false — Belpost reports the batch does not exist (already gone)
     * @throws \RuntimeException when Belpost refuses (e.g. batch is already being processed) or on API error
     */
    public function deleteList(MailBatch $batch): bool
    {
        $id = ctype_digit((string) $batch->batch_id) ? (int) $batch->batch_id : $batch->batch_id;

        $response = Http::timeout(30)
            ->withHeaders($this->headers())
            ->post(self::API_BASE . self::DELETE_V2, ['ids' => [$id]]);

        if ($response->successful()) {
            return true;
        }

        if ($response->status() === 404) {
            return false;
        }

        $this->throwApiError('deleteList', $response);
    }

    // ─── Item journal: delete / list / reconcile ─────────────────────────────

    /**
     * Delete items of a batch on Belpost: POST /api/v2/batch-mailing/list/{id}/item/batch-delete {"ids":[...]} → 204.
     *
     * @param  array<int|string> $itemIds
     * @throws \RuntimeException
     */
    public function deleteItems(MailBatch $batch, array $itemIds): void
    {
        $ids = array_values(array_map(fn ($i) => ctype_digit((string) $i) ? (int) $i : $i, $itemIds));
        if ($ids === []) {
            return;
        }

        $url      = self::API_BASE . str_replace('{id}', $batch->batch_id, self::DELETE_ITEMS_V2);
        $response = Http::timeout(30)->withHeaders($this->headers())->post($url, ['ids' => $ids]);

        if (!$response->successful()) {
            $this->throwApiError('deleteItems', $response);
        }
    }

    /**
     * All items currently in the batch on Belpost: GET /api/v2/batch-mailing/list/{id}/item.
     *
     * @return array<int, array>  raw items (keys used: id, s10code, recipient_contact_widget_data.person)
     * @throws \RuntimeException
     */
    public function listItems(MailBatch $batch): array
    {
        $url   = self::API_BASE . str_replace('{id}', $batch->batch_id, self::LIST_ITEMS_V2);
        $items = [];

        for ($page = 1; $page <= 50; $page++) {
            $response = Http::timeout(30)->withHeaders($this->headers())->get($url, ['page' => $page, 'perPage' => 100, 'per_page' => 100]);
            if (!$response->successful()) {
                $this->throwApiError('listItems', $response);
            }

            $json  = $response->json();
            $chunk = is_array($json) ? ($json['data'] ?? $json) : [];
            $chunk = array_values(array_filter($chunk, 'is_array'));
            foreach ($chunk as $it) {
                $items[(string) ($it['id'] ?? spl_object_id((object) $it))] = $it;
            }

            $last = is_array($json) ? ($json['meta']['last_page'] ?? $json['last_page'] ?? null) : null;
            if ($chunk === [] || $last === null || $page >= (int) $last) {
                break;
            }
        }

        return array_values($items);
    }

    /**
     * Compare the Belpost batch with CRM. CRM is the source of truth:
     *  - item is legit when its s10code equals track_number of an order linked to this batch;
     *  - an unlinked item that is OUR own (in the journal by id / s10code, or matching a pending
     *    journal fingerprint after a lost response) is deleted;
     *  - any other unlinked item is foreign (e.g. added by hand in the cabinet) — never touched, only reported.
     *
     * Call under the batch lock (no item creation may run concurrently).
     *
     * @return array{deleted: int, foreign: array<int, array{id: string, s10code: string, recipient: string}>}
     * @throws \RuntimeException
     */
    public function reconcileBatch(MailBatch $batch): array
    {
        $items = $this->listItems($batch);

        $linkedCodes = Order::withoutGlobalScopes()
            ->where('mail_batch_id', $batch->id)
            ->whereNotNull('track_number')
            ->pluck('track_number')
            ->map(fn ($c) => (string) $c)
            ->all();

        $logs = BelpostItemLog::withoutGlobalScopes()
            ->where('mail_batch_id', $batch->id)
            ->whereIn('status', [BelpostItemLog::PENDING, BelpostItemLog::DELETE_FAILED, BelpostItemLog::LINKED])
            ->get();

        $deleted = 0;
        $foreign = [];
        $matchedLogIds = [];

        foreach ($items as $it) {
            $id   = (string) ($it['id'] ?? '');
            $code = (string) ($it['s10code'] ?? '');
            if ($id === '' || ($code !== '' && in_array($code, $linkedCodes, true))) {
                continue; // legit
            }

            $person = $it['recipient_contact_widget_data']['person'] ?? [];
            $phone  = $this->digits($person['phone'] ?? '');
            $last   = mb_strtolower((string) ($person['last_name'] ?? ''));

            $own = $logs->first(function (BelpostItemLog $l) use ($id, $code, $phone, $last, $it, $matchedLogIds) {
                if (in_array($l->id, $matchedLogIds, true) || $l->status === BelpostItemLog::LINKED) {
                    return false;
                }
                if ($l->belpost_item_id !== null && $l->belpost_item_id === $id) {
                    return true;
                }
                if ($l->s10code !== null && $code !== '' && $l->s10code === $code) {
                    return true;
                }

                // Lost response: no id recorded — recognise by the request fingerprint
                return $l->status === BelpostItemLog::PENDING
                    && $l->belpost_item_id === null
                    && $l->phone && $l->phone === $phone
                    && $l->last_name && $l->last_name === $last
                    && ($l->weight === null || !isset($it['weight']) || (int) $it['weight'] === (int) $l->weight);
            });

            if (!$own) {
                $foreign[] = [
                    'id'        => $id,
                    's10code'   => $code,
                    'recipient' => trim(($person['last_name'] ?? '') . ' ' . ($person['first_name'] ?? '')),
                ];
                continue;
            }

            try {
                $this->deleteItems($batch, [$id]);
                $own->update(['status' => BelpostItemLog::DELETED, 'belpost_item_id' => $id, 's10code' => $code ?: $own->s10code]);
                $deleted++;
            } catch (\Throwable $e) {
                $own->update(['status' => BelpostItemLog::DELETE_FAILED, 'belpost_item_id' => $id, 'error' => mb_substr($e->getMessage(), 0, 500)]);
                Log::warning('BelpostService::reconcileBatch delete failed', ['batch_id' => $batch->id, 'item_id' => $id, 'error' => $e->getMessage()]);
            }
            $matchedLogIds[] = $own->id;
        }

        // Pending rows with nothing found in Belpost: the POST never created an item.
        BelpostItemLog::withoutGlobalScopes()
            ->where('mail_batch_id', $batch->id)
            ->where('status', BelpostItemLog::PENDING)
            ->whereNotIn('id', $matchedLogIds)
            ->where('updated_at', '<', now()->subMinute())
            ->update(['status' => BelpostItemLog::FAILED, 'error' => 'not found in Belpost on reconcile']);

        if ($deleted > 0 || $foreign) {
            Log::info('BelpostService::reconcileBatch', ['batch_id' => $batch->id, 'deleted' => $deleted, 'foreign' => count($foreign)]);
        }

        return ['deleted' => $deleted, 'foreign' => $foreign];
    }

    /**
     * Delete the Belpost item of a tracked order (user removes a blank in CRM = removes it in the Belpost cabinet).
     * Item id: order.belpost_mailing_item_id, else found in the batch by s10code == track_number.
     * Item already absent on Belpost counts as deleted.
     *
     * @throws \RuntimeException when Belpost refuses or on API error (CRM must then keep the order untouched)
     */
    public function deleteOrderItem(MailBatch $batch, Order $order): void
    {
        $itemId = $order->belpost_mailing_item_id ?: null;
        $code   = (string) $order->track_number;

        if ($itemId === null && $code !== '') {
            foreach ($this->listItems($batch) as $it) {
                if ((string) ($it['s10code'] ?? '') === $code) {
                    $itemId = (string) $it['id'];
                    break;
                }
            }
        }

        if ($itemId !== null) {
            try {
                $this->deleteItems($batch, [$itemId]);
            } catch (\RuntimeException $e) {
                // Item may be already gone on Belpost — then CRM can release the order
                $stillThere = false;
                foreach ($this->listItems($batch) as $it) {
                    if ((string) ($it['id'] ?? '') === (string) $itemId) {
                        $stillThere = true;
                        break;
                    }
                }
                if ($stillThere) {
                    throw $e;
                }
            }
        }

        BelpostItemLog::withoutGlobalScopes()
            ->where('mail_batch_id', $batch->id)
            ->where(function ($q) use ($itemId, $code, $order) {
                $q->where('order_id', $order->id);
                if ($itemId !== null) {
                    $q->orWhere('belpost_item_id', (string) $itemId);
                }
                if ($code !== '') {
                    $q->orWhere('s10code', $code);
                }
            })
            ->where('status', BelpostItemLog::LINKED)
            ->update(['status' => BelpostItemLog::DELETED, 'error' => 'removed by user']);
    }

    /**
     * Item was created on Belpost but CRM rejected it — remove it so the user does not get an invisible blank.
     * On failure the journal row stays «delete_failed» and is retried by reconcileBatch().
     */
    private function discardCreatedItem(MailBatch $batch, BelpostItemLog $log, string $reason): void
    {
        $itemId = $log->belpost_item_id;
        if ($itemId === null || $itemId === '') {
            $log->update(['status' => BelpostItemLog::FAILED, 'error' => $reason]);
            return;
        }

        try {
            $this->deleteItems($batch, [$itemId]);
            $log->update(['status' => BelpostItemLog::DELETED, 'error' => $reason]);
        } catch (\Throwable $e) {
            $log->update(['status' => BelpostItemLog::DELETE_FAILED, 'error' => mb_substr($reason . ': ' . $e->getMessage(), 0, 500)]);
            Log::warning('BelpostService::discardCreatedItem failed', ['batch_id' => $batch->id, 'item_id' => $itemId, 'error' => $e->getMessage()]);
        }
    }

    private function digits(?string $v): string
    {
        return preg_replace('/\D+/', '', (string) $v) ?? '';
    }

    // ─── Private helpers ──────────────────────────────────────────────────────

    private function headers(): array
    {
        return [
            'Cache-Control' => 'no-cache',
            'Content-Type'  => 'application/json',
            'Authorization' => $this->authToken,
        ];
    }

    /**
     * @return array{ok: bool, weight: int, cod: int, error_message: string}
     */
    private function calculateWeightAndCod(Order $order): array
    {
        $goods      = $order->goods      ?? [];
        $quantities = $order->quantities ?? [];
        $prices     = $order->prices     ?? [];

        if (count($goods) !== count($quantities) || count($goods) !== count($prices)) {
            return [
                'ok'             => false,
                'weight'         => 0,
                'cod'            => 0,
                'error_message'  => 'Проверьте количсвто значений в полях товар, штуки, цена у клиента '
                    . ($order->full_name ?? ''),
            ];
        }

        $cashOnDelivery = 0;

        $productWeights = Product::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantId)
            ->whereIn('name', $goods)
            ->pluck('weight', 'name')
            ->toArray();

        foreach ($goods as $i => $goodName) {
            $qty   = (int)($quantities[$i] ?? 1);
            $price = (float)($prices[$i] ?? 0);

            $cashOnDelivery += (int)round($qty * $price);
        }

        return [
            'ok'            => true,
            'weight'        => self::sumGoodsWeightGrams($goods, $quantities, $productWeights),
            'cod'           => $cashOnDelivery,
            'error_message' => '',
        ];
    }

    /**
     * @return array{ok: bool, message: string, lines: array<int, array{article: string, name: string, quantity: int, price: float}>}
     */
    public function buildPartialReceiptLines(Order $order): array
    {
        $goods      = $order->goods      ?? [];
        $quantities = $order->quantities ?? [];
        $prices     = $order->prices     ?? [];
        $client     = (string) ($order->full_name ?? '');

        if (count($goods) !== count($quantities) || count($goods) !== count($prices)) {
            return [
                'ok'      => false,
                'message' => 'Проверьте количсвто значений в полях товар, штуки, цена у клиента ' . $client,
                'lines'   => [],
            ];
        }

        if (count($goods) > 20) {
            return [
                'ok'      => false,
                'message' => 'Состав вложения у клиента ' . $client . ': больше 20 позиций (сейчас ' . count($goods) . ').',
                'lines'   => [],
            ];
        }

        $lines = [];
        foreach ($goods as $i => $goodName) {
            $name  = trim((string) $goodName);
            $qty   = (int) ($quantities[$i] ?? 0);
            $price = (float) ($prices[$i] ?? 0);

            if ($name === '') {
                return [
                    'ok'      => false,
                    'message' => 'Состав вложения у клиента ' . $client . ': пустое наименование товара.',
                    'lines'   => [],
                ];
            }

            if ($qty < 1 || $qty > 999) {
                return [
                    'ok'      => false,
                    'message' => 'Состав вложения у клиента ' . $client . ': количество «'
                        . ($quantities[$i] ?? '') . '», допустимо от 1 до 999.',
                    'lines'   => [],
                ];
            }

            if ($price < 0.01 || $price > 99999.99) {
                return [
                    'ok'      => false,
                    'message' => 'Состав вложения у клиента ' . $client . ': цена «'
                        . ($prices[$i] ?? '') . '», допустимо от 0,01 до 99 999,99.',
                    'lines'   => [],
                ];
            }

            $lines[] = [
                'article'  => mb_substr($name, 0, 20),
                'name'     => mb_substr($name, 0, 60),
                'quantity' => $qty,
                'price'    => $price,
            ];
        }

        if ($lines === []) {
            return [
                'ok'      => false,
                'message' => 'Состав вложения у клиента ' . $client . ': нет позиций.',
                'lines'   => [],
            ];
        }

        return ['ok' => true, 'message' => '', 'lines' => $lines];
    }

    /**
     * Cash-on-delivery total in rubles (same source as blank payload cash_on_delivery).
     */
    public function orderCashOnDeliveryRubles(Order $order): int
    {
        $totals = $this->calculateWeightAndCod($order);

        return $totals['ok'] ? $totals['cod'] : 0;
    }

    /**
     * Sum product weights in grams: products.weight × qty for matching goods names.
     *
     * @param  array<int, mixed>          $goods
     * @param  array<int, mixed>          $quantities
     * @param  array<string, float|int|null> $productWeights  name → grams
     */
    public static function sumGoodsWeightGrams(array $goods, array $quantities, array $productWeights): int
    {
        $fullWeight = 0;

        foreach ($goods as $i => $goodName) {
            $qty    = (int) ($quantities[$i] ?? 1);
            $weight = (float) ($productWeights[trim((string) $goodName)] ?? 0);
            $fullWeight += (int) round($qty * $weight);
        }

        return $fullWeight;
    }

    /**
     * Split "Фамилия Имя Отчество" into parts.
     *
     * @return array [string $lastName, string $firstName, string $secondName]
     */
    private function splitFio(string $fio): array
    {
        $parts      = explode(' ', trim($fio));
        $lastName   = $parts[0] ?? '';
        $firstName  = $parts[1] ?? '';
        $secondName = $parts[2] ?? '';

        return [$lastName, $firstName, $secondName];
    }

    private function extractErrorDetail(string $body): string
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $detail = $data['message'] ?? $data['error'] ?? $data['detail'] ?? '';
            return is_array($detail) ? json_encode($detail) : (string)$detail;
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function formatApiErrorMessage(int $status, string $detail): string
    {
        $message = "HTTP {$status}" . ($detail !== '' ? ": {$detail}" : '');

        if ($status === 401) {
            $message .= '. Проверьте токен Белпочты в Настройках';
        }

        return $message;
    }

    /**
     * @param  \Illuminate\Http\Client\Response $response
     * @throws \RuntimeException
     */
    private function throwApiError(string $method, $response): void
    {
        $detail = $this->extractErrorDetail($response->body());
        throw new \RuntimeException(
            "BelpostService::{$method} " . $this->formatApiErrorMessage($response->status(), $detail)
        );
    }
}
