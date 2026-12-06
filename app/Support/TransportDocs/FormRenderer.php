<?php

namespace App\Support\TransportDocs;

/**
 * Печать данных ТН-2 / ТТН-1 на типографском бланке.
 *
 * Координаты полей — это ячейки сетки xls: [строка1, колонка1, строка2, колонка2]
 * (нумерация с 0, как в config/transport_geometry.php). Берётся именно «линия» поля
 * (объединённая ячейка над подписью в скобках), а не сама подпись.
 *
 * Модель документа ($doc):
 *   order_id, date (DateTimeInterface), lines, totals, rate (?int), unit,
 *   consignee, places, car, trailer, driver, waybill
 */
class FormRenderer
{
    private const MONTHS = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля', 5 => 'мая', 6 => 'июня',
        7 => 'июля', 8 => 'августа', 9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    /** Раскладка лицевых листов и приложений. */
    private const FORM = [
        'tn' => [
            'main' => [
                'fields' => [
                    'unp_shipper'   => [4, 25, 5, 43],
                    'unp_consignee' => [4, 44, 5, 63],
                    'date_day'      => [15, 27, 15, 30],
                    'date_month'    => [15, 34, 15, 55],
                    'date_year'     => [15, 60, 15, 62],
                    'shipper'       => [17, 17, 17, 99],
                    'consignee'     => [20, 17, 20, 99],
                    'basis'         => [23, 19, 23, 99],
                    'vat_words'     => [34, 18, 34, 67],
                    'vat_digits'    => [34, 75, 34, 93],
                    'total_words'   => [37, 22, 37, 67],
                    'total_digits'  => [37, 75, 37, 93],
                    'release'       => [40, 17, 40, 99],
                    'handed'        => [43, 21, 43, 99],
                    'docs'          => [55, 30, 55, 99],
                    'accepted'      => [46, 23, 46, 99],
                ],
                'blank' => [
                    [46, 23, 46, 48], [46, 66, 46, 77], [46, 88, 46, 99], [50, 23, 50, 99],
                ],
                'rows' => [29, 30, 31],
                'cols' => [
                    'name' => [0, 21], 'unit' => [22, 31], 'qty' => [32, 40], 'price' => [41, 50],
                    'net' => [51, 61], 'rate' => [62, 70], 'vat' => [71, 79], 'gross' => [80, 90],
                    'note' => [91, 99],
                ],
                'total_row' => 32,
            ],
            'appendix' => [
                'fields' => [
                    'no'   => [0, 6, 0, 8],
                    'doc'  => [1, 6, 1, 8],
                    'date' => [2, 6, 2, 8],
                    'sheet' => [48, 8, 48, 8],
                ],
                'rows' => [6, 46],
                'cols' => [
                    'name' => [0, 0], 'unit' => [1, 1], 'qty' => [2, 2], 'price' => [3, 3],
                    'net' => [4, 4], 'rate' => [5, 5], 'vat' => [6, 6], 'gross' => [7, 7],
                    'note' => [8, 8],
                ],
                'total_row' => 47,
            ],
        ],
        'ttn' => [
            'main' => [
                'fields' => [
                    'unp_shipper'   => [3, 37, 4, 49],
                    'unp_consignee' => [3, 50, 4, 62],
                    'unp_payer'     => [3, 63, 4, 80],
                    'date_day'      => [15, 2, 15, 5],
                    'date_month'    => [15, 9, 15, 30],
                    'date_year'     => [15, 35, 15, 37],
                    'car'           => [16, 13, 16, 65],
                    'trailer'       => [16, 76, 16, 106],
                    'waybill'       => [16, 126, 16, 131],
                    'driver'        => [18, 10, 18, 131],
                    'payer'         => [21, 44, 21, 131],
                    'shipper'       => [24, 17, 24, 131],
                    'consignee'     => [26, 17, 26, 131],
                    'basis'         => [28, 16, 28, 60],
                    'load_point'    => [28, 77, 28, 98],
                    'unload_point'  => [28, 115, 28, 131],
                    'vat_words'     => [39, 18, 39, 100],
                    'vat_digits'    => [39, 107, 39, 125],
                    'total_words'   => [42, 22, 42, 100],
                    'total_digits'  => [42, 107, 42, 125],
                    'weight_words'  => [44, 14, 44, 60],
                    'places_words'  => [44, 86, 44, 131],
                    'release'       => [46, 14, 46, 59],
                ],
                'blank' => [
                    [30, 15, 30, 131], [46, 82, 46, 131], [49, 18, 49, 46], [49, 75, 49, 94],
                    [49, 106, 49, 130], [52, 84, 52, 116],
                ],
                'rows' => [36],
                'cols' => [
                    'name' => [0, 30], 'unit' => [31, 39], 'qty' => [40, 48], 'price' => [49, 61],
                    'net' => [62, 73], 'rate' => [74, 80], 'vat' => [81, 91], 'gross' => [92, 103],
                    'places' => [104, 112], 'weight' => [113, 122], 'note' => [123, 131],
                ],
                'total_row' => 37,
            ],
            'appendix' => [
                'fields' => [
                    'no'   => [0, 8, 0, 10],
                    'doc'  => [1, 8, 1, 10],
                    'date' => [2, 8, 2, 10],
                    'sheet' => [47, 10, 47, 10],
                ],
                'rows' => [6, 45],
                'cols' => [
                    'name' => [0, 0], 'unit' => [1, 1], 'qty' => [2, 2], 'price' => [3, 3],
                    'net' => [4, 4], 'rate' => [5, 5], 'vat' => [6, 6], 'gross' => [7, 7],
                    'places' => [8, 8], 'weight' => [9, 9], 'note' => [10, 10],
                ],
                'total_row' => 46,
            ],
        ],
    ];

    /** Сколько позиций помещается на лицевом листе. */
    public static function mainCapacity(string $type): int
    {
        return count(self::FORM[$type]['main']['rows']);
    }

    /** Сколько позиций помещается на одном листе «Приложение». */
    public static function appendixCapacity(string $type): int
    {
        $r = self::FORM[$type]['appendix']['rows'];

        return $r[1] - $r[0] + 1;
    }

    /** Нужно ли приложение и сколько листов. */
    public static function appendixSheetsNeeded(string $type, int $items): int
    {
        if ($items <= self::mainCapacity($type)) {
            return 0;
        }

        return (int) ceil($items / self::appendixCapacity($type));
    }

    /**
     * Один экземпляр: лицевой лист + листы приложения (если позиций больше, чем строк).
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $s    настройки печати для документа (TransportDocSettings)
     */
    public static function renderCopy(FpdfWriter $w, string $type, array $doc, array $s): void
    {
        $opt      = self::geometryOptions($s);
        $needed   = self::appendixSheetsNeeded($type, count($doc['lines']));
        $overflow = $needed > 0;

        self::renderMain($w, $type, $doc, $s, $opt, $overflow);

        for ($sheet = 1; $sheet <= $needed; $sheet++) {
            self::renderAppendix($w, $type, $doc, $s, $opt, $sheet, $needed);
        }
    }

    /**
     * @param  array<string, mixed>  $s
     * @return array{dx: float, dy: float, scale: float|null, xscale: float}
     */
    public static function geometryOptions(array $s): array
    {
        $scale = isset($s['scale']) && $s['scale'] !== '' ? (float) str_replace(',', '.', (string) $s['scale']) : null;

        return [
            'dx'    => (float) str_replace(',', '.', (string) ($s['dx'] ?? 0)),
            'dy'    => (float) str_replace(',', '.', (string) ($s['dy'] ?? 0)),
            'scale'  => $scale,
            'xscale' => isset($s['xscale']) && $s['xscale'] !== '' ? (float) str_replace(',', '.', (string) $s['xscale']) : 100.0,
        ];
    }

    /**
     * Статический слой формы из xls: границы ячеек и надписи (всё, что на бланке не напечатано заранее).
     */
    public static function renderStatic(FpdfWriter $w, string $type, string $sheet, Geometry $g, ?Geometry $gb = null, int $blockRows = 0): void
    {
        $form = config('transport_forms.' . $type . '.' . $sheet);
        if (!$form) {
            return;
        }

        $gMain = $g;
        $lw    = $g->hairline();
        foreach ($form['borders']['h'] as [$line, $c1, $c2]) {
            $g  = $gb !== null && $line <= $blockRows ? $gb : $gMain;
            $y  = $g->yLine($line);
            $xa = $g->xLine($c1);
            $xb = $g->xLine($c2);
            if ($y !== null && $xa !== null && $xb !== null) {
                $w->line($xa, $y, $xb, $y, $lw);
            }
        }
        foreach ($form['borders']['v'] as [$line, $r1, $r2]) {
            $g  = $gb !== null && $r2 <= $blockRows ? $gb : $gMain;
            $x  = $g->xLine($line);
            $ya = $g->yLine($r1);
            $yb = $g->yLine($r2);
            if ($x !== null && $ya !== null && $yb !== null) {
                $w->line($x, $ya, $x, $yb, $lw);
            }
        }

        foreach ($form['texts'] as [$r1, $c1, $r2, $c2, $text, $pt, $bold, $italic, $underline, $ha, $va, $wrap]) {
            $g  = $gb !== null && $r1 < $blockRows ? $gb : $gMain;
            $xa = $g->xLine($c1);
            $xb = $g->xLine($c2 + 1);
            $ya = $g->yLine($r1);
            $yb = $g->yLine($r2 + 1);
            if ($xa === null || $xb === null || $ya === null || $yb === null) {
                continue;
            }
            $w->label([$xa, $ya, $xb - $xa, $yb - $ya], $text, [
                'pt' => $g->font($pt), 'bold' => (bool) $bold, 'italic' => (bool) $italic, 'underline' => (bool) $underline,
                'ha' => $ha, 'va' => $va, 'wrap' => (bool) $wrap, 'pad' => max(0.1, $g->hairline(1.0)),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $opt
     */
    private static function renderMain(FpdfWriter $w, string $type, array $doc, array $s, array $opt, bool $overflow): void
    {
        $F    = self::FORM[$type]['main'];
        $geo  = $opt + ['top' => (float) config('transport_docs.form_top_mm.' . $type, 10), 'bottom' => (float) config('transport_docs.form_bottom_margin_mm', 5)];
        $g    = Geometry::make($type, 'main', $geo);
        $blk  = (array) config('transport_docs.unp_block.' . $type, []);
        $blockRows = (int) ($blk['rows'] ?? 0);
        $gb   = $blockRows > 0
            ? Geometry::make($type, 'main', array_merge($geo, ['dx' => $geo['dx'] + (float) ($blk['dx'] ?? 0), 'dy' => $geo['dy'] + (float) ($blk['dy'] ?? 0)]))
            : null;
        $size = $g->font(9);
        $rate = $doc['rate'];
        $t    = $doc['totals'];

        $w->addPage();
        self::renderStatic($w, $type, 'main', $g, $gb, $blockRows);

        $put = function (string $field, string $text, array $o = []) use ($w, $g, $gb, $blockRows, $F, $size) {
            $cells = $F['fields'][$field];
            $geom  = $gb !== null && $cells[0] < $blockRows ? $gb : $g;
            $w->text(self::rect($geom, $cells), $text, $o + ['size' => $size]);
        };

        $put('unp_shipper', (string) ($s['shipper_unp'] ?? ''), ['align' => 'C']);
        $put('unp_consignee', '', ['align' => 'C']);
        if ($type === 'ttn') {
            $put('unp_payer', (string) ($s['payer_unp'] ?? ''), ['align' => 'C']);
        }

        /** @var \DateTimeInterface $date */
        $date = $doc['date'];
        $put('date_day', $date->format('d'), ['align' => 'C']);
        $put('date_month', self::MONTHS[(int) $date->format('n')], ['align' => 'C']);
        $put('date_year', $date->format('y'), ['align' => 'C']);

        if ($type === 'tn' && in_array($doc['delivery_type'] ?? null, (array) config('transport_docs.postal_delivery_types'), true)) {
            $put('accepted', 'Почтовое отправление', ['align' => 'C']);
        }

        $put('shipper', self::shipperLine($s), ['lines' => 1]);
        $put('consignee', (string) $doc['consignee']);
        $put('basis', (string) ($s['basis'] ?? ''));

        if ($type === 'ttn') {
            $put('car', (string) $doc['car']);
            $put('trailer', (string) $doc['trailer']);
            $put('waybill', (string) $doc['waybill'], ['align' => 'C']);
            $put('driver', (string) $doc['driver']);
            $put('payer', (string) ($s['payer'] ?? ''));
            $put('load_point', (string) ($s['load_point'] ?? ''));
            $put('unload_point', (string) ($s['unload_point'] ?? ''));
        }

        // Таблица товаров
        $rows = $F['rows'];
        if ($overflow) {
            self::cell($w, $g, $F, $rows[0], 'name', 'Согласно приложению', ['size' => $size]);
        } else {
            foreach ($doc['lines'] as $i => $line) {
                self::itemRow($w, $g, $F, $rows[$i], $line, $doc, $type, $size);
            }
        }

        // ИТОГО
        $tr = $F['total_row'];
        self::cell($w, $g, $F, $tr, 'qty', (string) $t['qty'], ['size' => $size, 'align' => 'C']);
        self::cell($w, $g, $F, $tr, 'net', DocMath::money($t['net_k']), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
        self::cell($w, $g, $F, $tr, 'vat', DocMath::vatLabel($t['vat_k'], $rate), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
        self::cell($w, $g, $F, $tr, 'gross', DocMath::money($t['gross_k']), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
        if ($type === 'ttn') {
            self::cell($w, $g, $F, $tr, 'places', (string) $doc['places'], ['size' => $size, 'align' => 'C']);
            self::cell($w, $g, $F, $tr, 'weight', DocMath::kg($t['weight_g']), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
        }

        // Итоги прописью и цифрами
        $put('vat_words', $rate === null ? 'Ноль рублей 00 копеек' : DocMath::moneyWords($t['vat_k']));
        $put('vat_digits', DocMath::money($rate === null ? 0 : $t['vat_k']), ['align' => 'C']);
        $put('total_words', DocMath::moneyWords($t['gross_k']));
        $put('total_digits', DocMath::money($t['gross_k']), ['align' => 'C']);

        if ($type === 'ttn') {
            $put('weight_words', DocMath::weightWords($t['weight_g']));
            $put('places_words', DocMath::placesWords((int) $doc['places']));
        }

        $put('release', (string) ($s['release_by'] ?? ''));
        if ($type === 'tn') {
            $put('handed', (string) ($s['handed_by'] ?? ''));
            $put('docs', (string) ($s['docs_attached'] ?? ''));
        }

        if ($w->frames()) {
            foreach ($F['blank'] as $r) {
                $w->text(self::rect($g, $r), '');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $opt
     */
    private static function renderAppendix(FpdfWriter $w, string $type, array $doc, array $s, array $opt, int $sheet, int $sheets): void
    {
        $F    = self::FORM[$type]['appendix'];
        $g    = Geometry::make($type, 'appendix', $opt);
        $size = $g->font(9);
        $rate = $doc['rate'];
        $t    = $doc['totals'];
        [$firstRow, $lastRow] = $F['rows'];
        $cap  = $lastRow - $firstRow + 1;

        $w->addPage();
        self::renderStatic($w, $type, 'appendix', $g);

        /** @var \DateTimeInterface $date */
        $date = $doc['date'];
        $w->text(self::rect($g, $F['fields']['date']), $date->format('d.m.Y'), ['size' => $size]);
        $w->text(self::rect($g, $F['fields']['sheet']), (string) $sheet, ['size' => $size, 'align' => 'C']);
        if ($w->frames()) {
            $w->text(self::rect($g, $F['fields']['no']), '');
            $w->text(self::rect($g, $F['fields']['doc']), '');
        }

        $slice = array_slice($doc['lines'], ($sheet - 1) * $cap, $cap);
        foreach ($slice as $i => $line) {
            self::itemRow($w, $g, $F, $firstRow + $i, $line, $doc, $type, $size);
        }

        if ($sheet === $sheets) {
            $tr = $F['total_row'];
            self::cell($w, $g, $F, $tr, 'qty', (string) $t['qty'], ['size' => $size, 'align' => 'C']);
            self::cell($w, $g, $F, $tr, 'net', DocMath::money($t['net_k']), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
            self::cell($w, $g, $F, $tr, 'vat', DocMath::vatLabel($t['vat_k'], $rate), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
            self::cell($w, $g, $F, $tr, 'gross', DocMath::money($t['gross_k']), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
            if ($type === 'ttn') {
                self::cell($w, $g, $F, $tr, 'places', (string) $doc['places'], ['size' => $size, 'align' => 'C']);
                self::cell($w, $g, $F, $tr, 'weight', DocMath::kg($t['weight_g']), ['size' => $size, 'align' => 'R', 'pad' => 0.8]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $F
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $doc
     */
    private static function itemRow(FpdfWriter $w, Geometry $g, array $F, int $row, array $line, array $doc, string $type, float $size): void
    {
        $rate = $doc['rate'];
        $num  = ['size' => $size, 'align' => 'R', 'pad' => 0.8];

        self::cell($w, $g, $F, $row, 'name', (string) $line['name'], ['size' => $size, 'lines' => 2, 'min' => $size * 0.62]);
        self::cell($w, $g, $F, $row, 'unit', (string) $doc['unit'], ['size' => $size, 'align' => 'C']);
        self::cell($w, $g, $F, $row, 'qty', (string) $line['qty'], ['size' => $size, 'align' => 'C']);
        self::cell($w, $g, $F, $row, 'price', DocMath::money($line['unit_net_k']), $num);
        self::cell($w, $g, $F, $row, 'net', DocMath::money($line['net_k']), $num);
        self::cell($w, $g, $F, $row, 'rate', DocMath::rateLabel($rate), ['size' => $size, 'align' => 'C']);
        self::cell($w, $g, $F, $row, 'vat', DocMath::vatLabel($line['vat_k'], $rate), $num);
        self::cell($w, $g, $F, $row, 'gross', DocMath::money($line['gross_k']), $num);
        if ($type === 'ttn') {
            self::cell($w, $g, $F, $row, 'weight', DocMath::kg($line['weight_g']), $num);
        }
    }

    /**
     * @param  array<string, mixed>  $F
     * @param  array<string, mixed>  $o
     */
    private static function cell(FpdfWriter $w, Geometry $g, array $F, int $row, string $col, string $text, array $o): void
    {
        [$c1, $c2] = $F['cols'][$col];
        $w->text($g->rect($row, $c1, $row, $c2), $text, $o);
    }

    /**
     * @param  array<int, int>  $cells
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private static function rect(Geometry $g, array $cells): array
    {
        return $g->rect($cells[0], $cells[1], $cells[2], $cells[3]);
    }

    /** «ООО «Ромашка», г. Минск, ул. Мира, 1». */
    private static function shipperLine(array $s): string
    {
        return implode(', ', array_filter([
            trim((string) ($s['shipper_name'] ?? '')),
            trim((string) ($s['shipper_address'] ?? '')),
        ], function ($v) {
            return $v !== '';
        }));
    }
}
