<?php

namespace Tests\Unit;

use App\Support\TransportDocs\DocMath;
use PHPUnit\Framework\TestCase;

class TransportDocMathTest extends TestCase
{
    public function test_vat_is_extracted_from_price_that_includes_it(): void
    {
        // 26,59 × 2 = 53,18 с НДС 20%: НДС = 53,18 × 20 / 120 = 8,86; без НДС = 44,32
        $r = DocMath::compute([['name' => 'Товар', 'qty' => 2, 'price_k' => 2659]], 20);

        $line = $r['lines'][0];
        $this->assertSame(5318, $line['gross_k']);
        $this->assertSame(886, $line['vat_k']);
        $this->assertSame(4432, $line['net_k']);
        $this->assertSame(2216, $line['unit_net_k']);
        $this->assertSame(5318, $r['totals']['gross_k']);
        $this->assertSame(2, $r['totals']['qty']);
    }

    public function test_totals_are_sums_of_rounded_lines(): void
    {
        $r = DocMath::compute([
            ['name' => 'A', 'qty' => 1, 'price_k' => 333],
            ['name' => 'B', 'qty' => 1, 'price_k' => 333],
            ['name' => 'C', 'qty' => 1, 'price_k' => 333],
        ], 20);

        $this->assertSame(array_sum(array_column($r['lines'], 'vat_k')), $r['totals']['vat_k']);
        $this->assertSame(999, $r['totals']['gross_k']);
        $this->assertSame($r['totals']['gross_k'], $r['totals']['net_k'] + $r['totals']['vat_k']);
    }

    public function test_no_vat_keeps_gross_equal_to_net(): void
    {
        $r = DocMath::compute([['name' => 'Товар', 'qty' => 3, 'price_k' => 1000]], null);

        $this->assertSame(0, $r['totals']['vat_k']);
        $this->assertSame(3000, $r['totals']['net_k']);
        $this->assertSame('-', DocMath::vatLabel(0, null));
        $this->assertSame('без НДС', DocMath::rateLabel(null));
        $this->assertSame('20', DocMath::rateLabel(20));
    }

    public function test_zero_rate_is_not_the_same_as_no_vat(): void
    {
        $r = DocMath::compute([['name' => 'Товар', 'qty' => 1, 'price_k' => 1000]], 0);

        $this->assertSame(0, $r['totals']['vat_k']);
        $this->assertSame('0', DocMath::rateLabel(0));
        $this->assertSame('0,00', DocMath::vatLabel(0, 0));
    }

    public function test_weight_is_summed_in_grams(): void
    {
        $r = DocMath::compute([
            ['name' => 'A', 'qty' => 2, 'price_k' => 100, 'weight_g' => 500],
            ['name' => 'B', 'qty' => 1, 'price_k' => 100, 'weight_g' => 250],
        ], null);

        $this->assertEqualsWithDelta(1250.0, $r['totals']['weight_g'], 0.001);
        $this->assertSame('1,25', DocMath::kg(1250));
        $this->assertSame('3', DocMath::kg(3000));
        $this->assertSame('0,5', DocMath::kg(500));
    }

    public function test_money_formatting(): void
    {
        $this->assertSame('53,18', DocMath::money(5318));
        $this->assertSame('0,05', DocMath::money(5));
        $this->assertSame('1 234,50', DocMath::money(123450));
    }

    public function test_money_in_words_uses_belarusian_rubles(): void
    {
        $this->assertSame('Пятьдесят три белорусских рубля 18 копеек', DocMath::moneyWords(5318));
        $this->assertSame('Восемь белорусских рублей 87 копеек', DocMath::moneyWords(887));
        $this->assertSame('Один белорусский рубль 00 копеек', DocMath::moneyWords(100));
        $this->assertSame('Двадцать один белорусский рубль 01 копейка', DocMath::moneyWords(2101));
        $this->assertSame('Ноль белорусских рублей 00 копеек', DocMath::moneyWords(0));
    }

    public function test_weight_and_places_in_words(): void
    {
        $this->assertSame('Пятнадцать килограммов', DocMath::weightWords(15000));
        $this->assertSame('Три килограмма 500 граммов', DocMath::weightWords(3500));
        $this->assertSame('Два', DocMath::placesWords(2));
    }
}
