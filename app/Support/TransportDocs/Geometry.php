<?php

namespace App\Support\TransportDocs;

/**
 * Сетка бланка (колонки/строки Excel) → миллиметры на странице A4.
 *
 * Данные листа берутся из config/transport_geometry.php (генерируется из xls).
 * Масштаб: «вписать в страницу» считается по ширине и высоте печатной области,
 * иначе используется масштаб листа. dx/dy — сдвиг печати принтера (мм).
 */
class Geometry
{
    private const PX_MM = 25.4 / 96;
    private const PT_MM = 25.4 / 72;

    public const PAGE_W = 210.0;
    public const PAGE_H = 297.0;

    /** @var array<int, float> */
    private $x = [];

    /** @var array<int, float> */
    private $y = [];

    /** @var float */
    private $scale = 1.0;

    /**
     * @param  array<string, mixed>  $sheet  запись config('transport_geometry.<doc>.<sheet>')
     * @param  float|null  $scalePct  ручной масштаб, % (null — по настройке листа)
     * @param  float  $xScalePct  дополнительное растяжение по горизонтали, % (калибровка принтера)
     * @param  float|null  $topMm  верх сетки, мм (вместо верхнего поля листа)
     * @param  float|null  $bottomMm  нижнее поле, мм (вместо поля листа)
     */
    public function __construct(array $sheet, float $dx = 0.0, float $dy = 0.0, ?float $scalePct = null, float $xScalePct = 100.0, ?float $topMm = null, ?float $bottomMm = null)
    {
        [$left, $right, $top, $bottom] = $sheet['margins_mm'];
        if ($topMm !== null) {
            $top = $topMm;
        }
        if ($bottomMm !== null) {
            $bottom = $bottomMm;
        }

        $widthMm  = array_sum($sheet['col_px']) * self::PX_MM;
        $heightMm = array_sum($sheet['row_pt']) * self::PT_MM;

        if ($scalePct !== null && $scalePct > 0) {
            $this->scale = $scalePct / 100;
        } elseif (!empty($sheet['fit_to_page'])) {
            $this->scale = min(
                1.0,
                (self::PAGE_W - $left - $right) / $widthMm,
                (self::PAGE_H - $top - $bottom) / $heightMm
            );
        } else {
            // Лист без «вписать в страницу»: масштаб листа, но не больше, чем помещается в печатную область
            // (колонки не сужаем — вписываем равномерным масштабом, чтобы последний столбец не выходил за рамку).
            $this->scale = min(
                ((float) ($sheet['scale_pct'] ?? 100)) / 100,
                (self::PAGE_W - $left - $right) / $widthMm,
                (self::PAGE_H - $top - $bottom) / $heightMm
            );
        }

        $xs = ($xScalePct > 0 ? $xScalePct : 100.0) / 100;

        $cursor = $left + $dx;
        $this->x[0] = $cursor;
        foreach ($sheet['col_px'] as $i => $px) {
            $cursor += $px * self::PX_MM * $this->scale * $xs;
            $this->x[$i + 1] = $cursor;
        }

        $cursor = $top + $dy;
        $this->y[0] = $cursor;
        foreach ($sheet['row_pt'] as $i => $pt) {
            $cursor += $pt * self::PT_MM * $this->scale;
            $this->y[$i + 1] = $cursor;
        }
    }

    /**
     * @param  string  $doc    tn|ttn
     * @param  string  $sheet  main|appendix
     * @param  array{dx?: float, dy?: float, scale?: float|null, xscale?: float, top?: float|null, bottom?: float|null}  $opt
     */
    public static function make(string $doc, string $sheet, array $opt = []): self
    {
        $all = config('transport_geometry');
        if (!isset($all[$doc][$sheet])) {
            throw new \InvalidArgumentException("Unknown form sheet {$doc}.{$sheet}");
        }

        return new self(
            $all[$doc][$sheet],
            (float) ($opt['dx'] ?? 0),
            (float) ($opt['dy'] ?? 0),
            isset($opt['scale']) ? (float) $opt['scale'] : null,
            (float) ($opt['xscale'] ?? 100),
            isset($opt['top']) ? (float) $opt['top'] : null,
            isset($opt['bottom']) ? (float) $opt['bottom'] : null
        );
    }

    /** Линия сетки x (граница колонок) / y (граница строк), мм; null — вне сетки */
    public function xLine(int $i): ?float
    {
        return $this->x[$i] ?? null;
    }

    public function yLine(int $i): ?float
    {
        return $this->y[$i] ?? null;
    }

    /** Ширина тонкой линии Excel (1 px) с учётом масштаба, мм */
    public function hairline(float $px = 1.0): float
    {
        return $px * self::PX_MM * $this->scale;
    }

    public function scale(): float
    {
        return $this->scale;
    }

    /**
     * Прямоугольник ячеек (r1,c1)–(r2,c2) включительно: [x, y, w, h] в мм.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public function rect(int $r1, int $c1, int $r2, int $c2): array
    {
        return [
            $this->x[$c1],
            $this->y[$r1],
            $this->x[$c2 + 1] - $this->x[$c1],
            $this->y[$r2 + 1] - $this->y[$r1],
        ];
    }

    /**
     * Размер шрифта с учётом масштаба листа (пт).
     */
    public function font(float $basePt): float
    {
        return round($basePt * $this->scale, 2);
    }
}
