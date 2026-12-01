<?php

namespace App\Support\TransportDocs;

use App\Support\BelpostRublesInWords;

/**
 * Расчёт строк и итогов ТН/ТТН. Деньги — в копейках (int), чтобы не копить ошибки float.
 *
 * Цена в заказе УЖЕ включает НДС:
 *   НДС = сумма × ставка / (100 + ставка);  стоимость без НДС = сумма − НДС.
 */
class DocMath
{
    /**
     * @param  array<int, array{name: string, qty: int, price_k: int, weight_g?: float}>  $items
     * @param  int|null  $rate  ставка НДС, % (null — без НДС)
     * @return array{lines: array<int, array<string, mixed>>, totals: array<string, int|float>}
     */
    public static function compute(array $items, ?int $rate): array
    {
        $lines  = [];
        $totals = ['qty' => 0, 'net_k' => 0, 'vat_k' => 0, 'gross_k' => 0, 'weight_g' => 0.0];

        foreach ($items as $item) {
            $qty   = max(1, (int) $item['qty']);
            $gross = (int) $item['price_k'] * $qty;
            $vat   = $rate === null ? 0 : (int) round($gross * $rate / (100 + $rate));
            $net   = $gross - $vat;
            $wg    = (float) ($item['weight_g'] ?? 0) * $qty;

            $lines[] = [
                'name'         => (string) $item['name'],
                'qty'          => $qty,
                'unit_net_k'   => (int) round($net / $qty),
                'net_k'        => $net,
                'vat_k'        => $vat,
                'gross_k'      => $gross,
                'weight_g'     => $wg,
            ];

            $totals['qty']      += $qty;
            $totals['net_k']    += $net;
            $totals['vat_k']    += $vat;
            $totals['gross_k']  += $gross;
            $totals['weight_g'] += $wg;
        }

        return ['lines' => $lines, 'totals' => $totals];
    }

    /** Копейки → «53,23» (разделитель тысяч — пробел). */
    public static function money(int $kopecks): string
    {
        $sign = $kopecks < 0 ? '-' : '';
        $k    = abs($kopecks);

        return $sign . number_format(intdiv($k, 100), 0, '', ' ') . ',' . str_pad((string) ($k % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Ставка для графы: «20» или «без НДС». */
    public static function rateLabel(?int $rate): string
    {
        return $rate === null ? 'без НДС' : (string) $rate;
    }

    /** НДС для графы: «8,87» или «-». */
    public static function vatLabel(int $vatK, ?int $rate): string
    {
        return $rate === null ? '-' : self::money($vatK);
    }

    /** «Пятьдесят три белорусских рубля 23 копейки». */
    public static function moneyWords(int $kopecks): string
    {
        $k     = max(0, $kopecks);
        $words = BelpostRublesInWords::format(intdiv($k, 100), $k % 100);

        $words = preg_replace('/ рублей /u', ' белорусских рублей ', $words, 1);
        $words = preg_replace('/ рубля /u', ' белорусских рубля ', $words, 1);
        $words = preg_replace('/ рубль /u', ' белорусский рубль ', $words, 1);

        return self::ucfirst($words);
    }

    /** Масса в кг «0,500» / «12» (до 3 знаков, без хвостовых нулей). */
    public static function kg(float $grams): string
    {
        $kg = round($grams / 1000, 3);
        $s  = rtrim(rtrim(number_format($kg, 3, ',', ''), '0'), ',');

        return $s === '' ? '0' : $s;
    }

    /** «Три килограмма 500 граммов»; для 0 — «Ноль килограммов». */
    public static function weightWords(float $grams): string
    {
        $g  = (int) round($grams);
        $kg = intdiv($g, 1000);
        $gr = $g % 1000;

        $text = BelpostRublesInWords::number($kg) . ' ' . self::plural($kg, 'килограмм', 'килограмма', 'килограммов');
        if ($gr > 0) {
            $text .= ' ' . $gr . ' ' . self::plural($gr, 'грамм', 'грамма', 'граммов');
        }

        return self::ucfirst($text);
    }

    /** Число мест прописью: «Два». */
    public static function placesWords(int $n): string
    {
        return self::ucfirst(BelpostRublesInWords::number($n));
    }

    public static function plural(int $n, string $one, string $few, string $many): string
    {
        $m100 = $n % 100;
        $m10  = $n % 10;
        if ($m100 >= 11 && $m100 <= 19) {
            return $many;
        }
        if ($m10 === 1) {
            return $one;
        }

        return ($m10 >= 2 && $m10 <= 4) ? $few : $many;
    }

    public static function ucfirst(string $s): string
    {
        if ($s === '') {
            return $s;
        }

        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }
}
