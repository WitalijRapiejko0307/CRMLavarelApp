<?php

namespace Tests\Unit;

use App\Support\TransportDocs\DocMath;
use App\Support\TransportDocs\FormRenderer;
use App\Support\TransportDocs\FpdfWriter;
use App\Support\TransportDocs\Geometry;
use App\Support\TransportDocs\TransportDocSettings;

class TransportDocFormTest extends UnitTestCase
{
    public function test_tn_main_sheet_matches_xls_geometry(): void
    {
        $g = Geometry::make('tn', 'main');

        // ширина 186,7 мм при 185 мм печатной области: вписываем масштабом, колонки не сужаем
        $this->assertEqualsWithDelta(185.0 / 186.67, $g->scale(), 0.001);

        // «Грузоотправитель»: строка 17, колонки 17–99; левое поле 15 мм, верхнее 10 мм
        [$x, $y, $w, $h] = $g->rect(17, 17, 17, 99);
        $this->assertGreaterThan(15.0, $x);
        $this->assertGreaterThan(10.0, $y);
        $this->assertGreaterThan(100.0, $w);
        $this->assertEqualsWithDelta(12.0 * 25.4 / 72 * $g->scale(), $h, 0.01);

        // вся сетка бланка помещается в печатную область A4
        [$fx, , $fw] = $g->rect(0, 0, 0, 99);
        $this->assertLessThanOrEqual(Geometry::PAGE_W - 10.0 + 0.5, $fx + $fw);
    }

    public function test_ttn_is_fitted_to_page_width(): void
    {
        $g = Geometry::make('ttn', 'main');

        $this->assertLessThan(1.0, $g->scale());
        $this->assertGreaterThan(0.6, $g->scale());

        [$x, , $w] = $g->rect(0, 0, 0, 131);
        $this->assertGreaterThanOrEqual(25.0, $x);
        $this->assertLessThanOrEqual(Geometry::PAGE_W - 10.0 + 0.5, $x + $w);
    }

    public function test_manual_offsets_move_the_form(): void
    {
        $base = Geometry::make('tn', 'main')->rect(17, 17, 17, 99);
        $moved = Geometry::make('tn', 'main', ['dx' => 2, 'dy' => -1])->rect(17, 17, 17, 99);

        $this->assertEqualsWithDelta($base[0] + 2, $moved[0], 0.001);
        $this->assertEqualsWithDelta($base[1] - 1, $moved[1], 0.001);
        $this->assertEqualsWithDelta($base[2], $moved[2], 0.001);
    }

    public function test_horizontal_stretch_changes_width_only(): void
    {
        $base = Geometry::make('tn', 'main')->rect(17, 17, 17, 99);
        $wide = Geometry::make('tn', 'main', ['xscale' => 110])->rect(17, 17, 17, 99);

        $this->assertGreaterThan($base[2], $wide[2]);
        $this->assertEqualsWithDelta($base[3], $wide[3], 0.001);
    }

    public function test_table_capacity_and_appendix_sheets(): void
    {
        $this->assertSame(3, FormRenderer::mainCapacity('tn'));
        $this->assertSame(1, FormRenderer::mainCapacity('ttn'));

        $this->assertSame(0, FormRenderer::appendixSheetsNeeded('tn', 3));
        $this->assertSame(1, FormRenderer::appendixSheetsNeeded('tn', 4));
        $this->assertSame(1, FormRenderer::appendixSheetsNeeded('tn', FormRenderer::appendixCapacity('tn')));
        $this->assertSame(2, FormRenderer::appendixSheetsNeeded('tn', FormRenderer::appendixCapacity('tn') + 1));

        $this->assertSame(0, FormRenderer::appendixSheetsNeeded('ttn', 1));
        $this->assertSame(1, FormRenderer::appendixSheetsNeeded('ttn', 2));
    }

    public function test_copy_renders_main_sheet_and_appendix_when_items_overflow(): void
    {
        $this->assertSame(1, $this->pagesFor('tn', 3));
        $this->assertSame(2, $this->pagesFor('tn', 4));
        $this->assertSame(1, $this->pagesFor('ttn', 1));
        $this->assertSame(2, $this->pagesFor('ttn', 2));
    }

    public function test_pdf_binary_is_valid(): void
    {
        $writer = new FpdfWriter();
        FormRenderer::renderCopy($writer, 'tn', $this->doc(2), $this->settings());

        $pdf = $writer->output();
        $this->assertSame('%PDF-', substr($pdf, 0, 5));
        $this->assertSame(1, $writer->pages());
    }

    public function test_settings_rate_and_validation_rules(): void
    {
        $this->assertNull(TransportDocSettings::rate('none'));
        $this->assertSame(0, TransportDocSettings::rate('0'));
        $this->assertSame(20, TransportDocSettings::rate('20'));
        $this->assertNull(TransportDocSettings::rate('15'));

        $rules = TransportDocSettings::rules();
        $this->assertArrayHasKey('tn.vat', $rules);
        $this->assertArrayHasKey('ttn.car', $rules);
        $this->assertArrayNotHasKey('tn.car', $rules);
        $this->assertArrayNotHasKey('ttn.handed_by', $rules);
    }

    /** @return int число страниц одного экземпляра */
    private function pagesFor(string $type, int $items): int
    {
        $writer = new FpdfWriter();
        FormRenderer::renderCopy($writer, $type, $this->doc($items), $this->settings());

        return $writer->pages();
    }

    /** @return array<string, mixed> */
    private function doc(int $items): array
    {
        $list = [];
        for ($i = 1; $i <= $items; $i++) {
            $list[] = ['name' => 'Товар ' . $i, 'qty' => 1, 'price_k' => 1000, 'weight_g' => 100];
        }

        return DocMath::compute($list, 20) + [
            'order_id'  => 1,
            'date'      => new \DateTime('2026-11-28'),
            'rate'      => 20,
            'unit'      => 'шт.',
            'consignee' => 'Иванов Иван, г. Минск, ул. Мира, 1',
            'places'    => 1,
            'car'       => '', 'trailer' => '', 'driver' => '', 'waybill' => '',
        ];
    }

    /** @return array<string, string> */
    private function settings(): array
    {
        return ['shipper_name' => 'ООО «Тест»', 'shipper_address' => 'г. Минск', 'shipper_unp' => '123456789'];
    }
}
