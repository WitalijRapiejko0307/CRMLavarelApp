<?php

namespace App\Support\TransportDocs;

use App\Models\TenantSetting;

/**
 * Постоянные данные для ТН и ТТН (блоки настроек «ТН» и «ТТН»).
 *
 * Хранятся в tenant_settings под ключами td_<doc>_<field>. В отличие от общей формы
 * настроек, пустые значения сохраняются (поле можно очистить).
 */
class TransportDocSettings
{
    public const DOCS = ['tn', 'ttn'];

    /** Поля, общие для обоих документов. */
    private const COMMON = [
        'shipper_name', 'shipper_address', 'shipper_unp', 'basis', 'vat', 'unit',
        'release_by', 'appendix_sheets', 'dx', 'dy', 'scale', 'xscale',
    ];

    private const TN_ONLY  = ['handed_by', 'docs_attached'];

    private const TTN_ONLY = [
        'payer', 'payer_unp', 'car', 'trailer', 'driver', 'waybill', 'load_point', 'unload_point',
    ];

    private const DEFAULTS = [
        'vat'             => 'none',
        'unit'            => 'шт.',
        'appendix_sheets' => '1',
        'dx'              => '0',
        'dy'              => '0',
        'scale'           => '',
        'xscale'          => '100',
    ];

    /** @return array<int, string> */
    public static function fields(string $doc): array
    {
        return array_merge(self::COMMON, $doc === 'ttn' ? self::TTN_ONLY : self::TN_ONLY);
    }

    public static function storageKey(string $doc, string $field): string
    {
        return 'td_' . $doc . '_' . $field;
    }

    /**
     * @return array{tn: array<string, string>, ttn: array<string, string>}
     */
    public static function load(int $tenantId): array
    {
        $stored = TenantSetting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('key', 'like', 'td\\_%')
            ->pluck('value', 'key')
            ->toArray();

        $out = [];
        foreach (self::DOCS as $doc) {
            foreach (self::fields($doc) as $field) {
                $key  = self::storageKey($doc, $field);
                $out[$doc][$field] = array_key_exists($key, $stored)
                    ? (string) $stored[$key]
                    : (self::DEFAULTS[$field] ?? '');
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input  ['tn' => [...], 'ttn' => [...]] (уже провалидировано)
     */
    public static function save(int $tenantId, array $input): void
    {
        foreach (self::DOCS as $doc) {
            foreach (self::fields($doc) as $field) {
                $value = isset($input[$doc][$field]) ? trim((string) $input[$doc][$field]) : '';
                TenantSetting::put($tenantId, self::storageKey($doc, $field), $value);
            }
        }
    }

    /** Ставка НДС в % или null («Без НДС»). */
    public static function rate(string $vat): ?int
    {
        return in_array($vat, ['0', '10', '20', '25'], true) ? (int) $vat : null;
    }

    /**
     * Правила валидации для POST /settings/transport-docs.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $rules = ['tn' => ['required', 'array'], 'ttn' => ['required', 'array']];

        foreach (self::DOCS as $doc) {
            foreach (self::fields($doc) as $field) {
                $k = $doc . '.' . $field;
                if ($field === 'vat') {
                    $rules[$k] = ['required', 'in:' . implode(',', config('transport_docs.vat_rates'))];
                } elseif ($field === 'appendix_sheets') {
                    $rules[$k] = ['required', 'integer', 'min:0', 'max:20'];
                } elseif (in_array($field, ['dx', 'dy'], true)) {
                    $rules[$k] = ['required', 'numeric', 'between:-30,30'];
                } elseif ($field === 'scale') {
                    $rules[$k] = ['nullable', 'numeric', 'between:50,120'];
                } elseif ($field === 'xscale') {
                    $rules[$k] = ['required', 'numeric', 'between:80,120'];
                } elseif (in_array($field, ['shipper_unp', 'payer_unp'], true)) {
                    $rules[$k] = ['nullable', 'string', 'max:20'];
                } else {
                    $rules[$k] = ['nullable', 'string', 'max:500'];
                }
            }
        }

        return $rules;
    }

    /** Подписи полей для сообщений валидации. */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::DOCS as $doc) {
            $prefix = strtoupper($doc) . ': ';
            $names  = [
                'shipper_name' => 'наименование отправителя', 'shipper_address' => 'адрес отправителя',
                'shipper_unp' => 'УНП отправителя', 'basis' => 'основание отпуска', 'vat' => 'НДС',
                'unit' => 'единица измерения', 'release_by' => 'отпуск разрешил',
                'appendix_sheets' => 'листов приложения', 'dx' => 'сдвиг по X', 'dy' => 'сдвиг по Y',
                'scale' => 'масштаб', 'xscale' => 'растяжение по горизонтали',
                'handed_by' => 'сдал грузоотправитель', 'docs_attached' => 'переданные документы',
                'payer' => 'плательщик', 'payer_unp' => 'УНП плательщика', 'car' => 'автомобиль',
                'trailer' => 'прицеп', 'driver' => 'водитель', 'waybill' => 'путевой лист',
                'load_point' => 'пункт погрузки', 'unload_point' => 'пункт разгрузки',
            ];
            foreach (self::fields($doc) as $field) {
                $labels[$doc . '.' . $field] = $prefix . ($names[$field] ?? $field);
            }
        }

        return $labels;
    }
}
