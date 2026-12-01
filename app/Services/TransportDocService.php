<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PrintedDocument;
use App\Models\Product;
use App\Support\TransportDocs\DocMath;
use App\Support\TransportDocs\FormRenderer;
use App\Support\TransportDocs\FpdfWriter;
use App\Support\TransportDocs\TransportDocSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Подготовка данных и печать ТН-2 / ТТН-1.
 *
 * prepare() проверяет заказы и собирает модели документов; render() рисует PDF;
 * log() пишет журнал печати.
 */
class TransportDocService
{
    /** Поля настроек, обязательные для печати. */
    private const REQUIRED = [
        'shipper_name'    => 'наименование грузоотправителя',
        'shipper_address' => 'адрес грузоотправителя',
        'shipper_unp'     => 'УНП грузоотправителя',
    ];

    /** @return array<int, string> */
    public static function types(): array
    {
        return [PrintedDocument::TYPE_TN, PrintedDocument::TYPE_TTN];
    }

    public static function copies(string $type): int
    {
        return (int) config('transport_docs.copies.' . $type, 1);
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $settings  TransportDocSettings::load()[$type]
     * @param  array<string, mixed>  $overrides  car, trailer, driver, waybill, places, weight_kg
     * @return array{
     *     docs: array<int, array<string, mixed>>,
     *     problems: array<int, array{id: int, label: string, reasons: array<int, string>}>,
     *     warnings: array<int, array{id: int|null, text: string}>,
     *     errors: array<int, string>
     * }
     */
    public function prepare(string $type, array $ids, array $settings, array $overrides = []): array
    {
        $result = ['docs' => [], 'problems' => [], 'warnings' => [], 'errors' => []];

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            $result['errors'][] = 'Не выбрано ни одного заказа.';

            return $result;
        }
        if (count($ids) > (int) config('transport_docs.max_orders', 100)) {
            $result['errors'][] = 'Слишком много заказов за одну печать (максимум ' . config('transport_docs.max_orders', 100) . ').';

            return $result;
        }

        foreach (self::REQUIRED as $field => $label) {
            if (trim((string) ($settings[$field] ?? '')) === '') {
                $result['errors'][] = 'В настройках не заполнено: ' . $label . '.';
            }
        }
        if ($result['errors'] !== []) {
            return $result;
        }

        /** @var \Illuminate\Support\Collection<int, Order> $orders */
        $orders = Order::query()->whereIn('id', $ids)->get()->keyBy('id');
        $weights = $this->productWeights($orders);

        $rate     = TransportDocSettings::rate((string) ($settings['vat'] ?? 'none'));
        $capacity = (int) ($settings['appendix_sheets'] ?? 0);

        foreach ($ids as $id) {
            /** @var Order|null $order */
            $order = $orders->get($id);
            if ($order === null) {
                $result['problems'][] = ['id' => $id, 'label' => '#' . $id, 'reasons' => ['Заказ не найден.']];
                continue;
            }

            $label   = '#' . $order->id . ' ' . $order->full_name;
            $reasons = $this->eligibility($order);

            $items = [];
            if ($reasons === []) {
                [$items, $itemReasons] = $this->items($order, $weights);
                $reasons = $itemReasons;
            }

            if ($reasons === []) {
                $needed = FormRenderer::appendixSheetsNeeded($type, count($items));
                if ($needed > $capacity) {
                    $reasons[] = 'Позиций: ' . count($items) . ', нужно листов приложения: ' . $needed
                        . ', а в настройках задано: ' . $capacity . '.';
                }
            }

            if ($reasons !== []) {
                $result['problems'][] = ['id' => (int) $order->id, 'label' => $label, 'reasons' => $reasons];
                continue;
            }

            $calc = DocMath::compute($items, $rate);

            if ($type === PrintedDocument::TYPE_TTN && $calc['totals']['weight_g'] <= 0) {
                $manual = $this->manualWeightGrams($overrides);
                if ($manual > 0) {
                    $calc['totals']['weight_g'] = $manual;
                    $calc['lines'][0]['weight_g'] = $manual;
                } else {
                    $result['warnings'][] = [
                        'id'   => (int) $order->id,
                        'text' => $label . ': у товаров не указан вес — масса груза будет 0.',
                    ];
                }
            }

            $result['docs'][] = $calc + [
                'order_id'  => (int) $order->id,
                'label'     => $label,
                'date'      => Carbon::now('Europe/Minsk'),
                'rate'      => $rate,
                'unit'      => trim((string) ($settings['unit'] ?? '')) ?: 'шт.',
                'consignee' => $this->consignee($order),
                'places'    => max(1, (int) ($overrides['places'] ?? 1)),
                'car'       => $this->pick($overrides, $settings, 'car'),
                'trailer'   => $this->pick($overrides, $settings, 'trailer'),
                'driver'    => $this->pick($overrides, $settings, 'driver'),
                'waybill'   => $this->pick($overrides, $settings, 'waybill'),
            ];
        }

        if ($result['docs'] !== []) {
            $result['warnings'][] = [
                'id'   => null,
                'text' => 'УНП грузополучателя не указан (физическое лицо) — поле на бланке останется пустым.',
            ];
        }

        return $result;
    }

    /**
     * PDF: для каждого заказа — экземпляры подряд (экз. 1…N, у каждого свои листы приложения).
     *
     * @param  array<int, array<string, mixed>>  $docs
     * @param  array<string, mixed>  $settings
     */
    public function render(string $type, array $docs, array $settings, bool $frames = false): string
    {
        $writer = new FpdfWriter($frames);

        foreach ($docs as $doc) {
            for ($copy = 1; $copy <= self::copies($type); $copy++) {
                FormRenderer::renderCopy($writer, $type, $doc, $settings);
            }
        }

        return $writer->output();
    }

    /**
     * Запись в журнал печати (одна запись на заказ).
     *
     * @param  array<int, array<string, mixed>>  $docs
     * @param  array<string, mixed>  $settings
     */
    public function log(string $type, array $docs, array $settings, int $tenantId, ?int $userId): string
    {
        $batch = (string) Str::uuid();
        $now   = Carbon::now();

        foreach ($docs as $doc) {
            PrintedDocument::create([
                'tenant_id'       => $tenantId,
                'order_id'        => $doc['order_id'],
                'user_id'         => $userId,
                'doc_type'        => $type,
                'copies'          => self::copies($type),
                'appendix_sheets' => FormRenderer::appendixSheetsNeeded($type, count($doc['lines'])),
                'batch_id'        => $batch,
                'printed_at'      => $now,
                'snapshot'        => [
                    'vat'       => $settings['vat'] ?? 'none',
                    'shipper'   => $settings['shipper_name'] ?? '',
                    'gross_k'   => $doc['totals']['gross_k'],
                    'vat_k'     => $doc['totals']['vat_k'],
                    'weight_g'  => $doc['totals']['weight_g'],
                    'places'    => $doc['places'],
                    'car'       => $doc['car'],
                    'trailer'   => $doc['trailer'],
                    'driver'    => $doc['driver'],
                    'waybill'   => $doc['waybill'],
                ],
            ]);
        }

        return $batch;
    }

    /**
     * Последние печати по заказам: [order_id => ['tn' => [at, by], 'ttn' => [...]]].
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array<string, array{at: string, by: string|null}>>
     */
    public function lastPrinted(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = PrintedDocument::query()
            ->with('user:id,name')
            ->whereIn('order_id', $orderIds)
            ->orderBy('printed_at')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->order_id][$row->doc_type] = [
                'at' => $row->printed_at ? $row->printed_at->timezone('Europe/Minsk')->format('d.m.Y H:i') : '',
                'by' => $row->user ? $row->user->name : null,
            ];
        }

        return $out;
    }

    /**
     * Пример данных для калибровочной печати (без заказа).
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function sampleDoc(string $type, array $settings): array
    {
        $rate  = TransportDocSettings::rate((string) ($settings['vat'] ?? 'none'));
        $items = [];
        for ($i = 1; $i <= 3; $i++) {
            $items[] = ['name' => 'Тестовый товар ' . $i, 'qty' => $i, 'price_k' => 12345 * $i, 'weight_g' => 750];
        }

        return DocMath::compute($items, $rate) + [
            'order_id'  => 0,
            'label'     => 'Образец',
            'date'      => Carbon::now('Europe/Minsk'),
            'rate'      => $rate,
            'unit'      => trim((string) ($settings['unit'] ?? '')) ?: 'шт.',
            'consignee' => 'Иванов Иван Иванович, г. Минск, ул. Образцовая, д. 1, кв. 1',
            'places'    => 1,
            'car'       => (string) ($settings['car'] ?? ''),
            'trailer'   => (string) ($settings['trailer'] ?? ''),
            'driver'    => (string) ($settings['driver'] ?? ''),
            'waybill'   => (string) ($settings['waybill'] ?? ''),
        ];
    }

    // ─── internals ───────────────────────────────────────────────────────────

    /**
     * @return array<int, string>
     */
    private function eligibility(Order $order): array
    {
        $reasons = [];

        if (!in_array($order->status, (array) config('transport_docs.statuses'), true)) {
            $reasons[] = 'Статус «' . $order->status . '» — печать доступна только для «'
                . implode('», «', (array) config('transport_docs.statuses')) . '».';
        }

        if (!in_array($order->delivery_type, (array) config('transport_docs.delivery_types'), true)) {
            $label = Order::DELIVERY_TYPES[$order->delivery_type] ?? 'не указана';
            $reasons[] = 'Служба доставки «' . $label . '» не поддерживается для печати ТН/ТТН.';
        }

        return $reasons;
    }

    /**
     * @param  array<string, float>  $weights  имя товара → вес единицы, г
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
     */
    private function items(Order $order, array $weights): array
    {
        $goods      = is_array($order->goods) ? array_values($order->goods) : [];
        $quantities = is_array($order->quantities) ? array_values($order->quantities) : [];
        $prices     = is_array($order->prices) ? array_values($order->prices) : [];

        if (count($goods) === 0) {
            return [[], ['В заказе нет товаров.']];
        }
        if (count($goods) !== count($quantities) || count($goods) !== count($prices)) {
            return [[], ['Не совпадает число значений в полях «товар», «штуки», «цена».']];
        }

        $items = [];
        foreach ($goods as $i => $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }

            $qty = (int) $quantities[$i];
            if ($qty < 1) {
                return [[], ['Некорректное количество у товара «' . $name . '».']];
            }

            $price = str_replace(',', '.', (string) $prices[$i]);
            if (!is_numeric($price) || (float) $price < 0) {
                return [[], ['Некорректная цена у товара «' . $name . '».']];
            }

            $items[] = [
                'name'      => trim($order->goodLabel((int) $i)) ?: $name,
                'qty'       => $qty,
                'price_k'   => (int) round(((float) $price) * 100),
                'weight_g'  => (float) ($weights[$name] ?? 0),
            ];
        }

        return $items === [] ? [[], ['В заказе нет товаров.']] : [$items, []];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Order>  $orders
     * @return array<string, float>
     */
    private function productWeights($orders): array
    {
        $names = [];
        foreach ($orders as $order) {
            foreach ((array) ($order->goods ?? []) as $name) {
                $name = trim((string) $name);
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        if ($names === []) {
            return [];
        }

        return Product::query()
            ->whereIn('name', array_keys($names))
            ->pluck('weight', 'name')
            ->map(function ($w) {
                return (float) $w;
            })
            ->all();
    }

    private function consignee(Order $order): string
    {
        $parts = [trim((string) $order->full_name)];
        $addr  = trim((string) $order->full_address);
        if ($addr !== '') {
            $parts[] = $addr;
        }

        return implode(', ', array_filter($parts));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $settings
     */
    private function pick(array $overrides, array $settings, string $key): string
    {
        if (array_key_exists($key, $overrides) && $overrides[$key] !== null) {
            return trim((string) $overrides[$key]);
        }

        return trim((string) ($settings[$key] ?? ''));
    }

    /** @param array<string, mixed> $overrides */
    private function manualWeightGrams(array $overrides): float
    {
        $kg = str_replace(',', '.', (string) ($overrides['weight_kg'] ?? ''));

        return is_numeric($kg) && (float) $kg > 0 ? (float) $kg * 1000 : 0.0;
    }
}
