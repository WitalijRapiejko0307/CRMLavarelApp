<?php

namespace App\Support\TransportDocs;

/**
 * Печать текста в прямоугольники бланка (FPDF, миллиметры, A4 книжная).
 * Шрифт DejaVu Sans Condensed в cp1251 (resources/fonts) — кириллица, №, І/ў.
 */
class FpdfWriter
{
    private const FONT = 'djc';

    /** Times-подобный шрифт для статического слоя формы (Liberation Serif — метрики Times New Roman) */
    private const SERIF = 'ts';

    /** @var \FPDF */
    private $pdf;

    /** @var bool рисовать рамки полей (проверка совмещения) */
    private $frames;

    /** @var int */
    private $pages = 0;

    public function __construct(bool $frames = false)
    {
        if (!defined('FPDF_FONTPATH')) {
            define('FPDF_FONTPATH', resource_path('fonts') . '/');
        }

        $this->frames = $frames;
        $this->pdf    = new \FPDF('P', 'mm', 'A4');
        $this->pdf->SetAutoPageBreak(false);
        $this->pdf->SetMargins(0, 0, 0);
        $this->pdf->SetTitle('ТН/ТТН', true);
        $this->pdf->AddFont(self::FONT, '', 'DejaVuSansCondensed.json');
        $this->pdf->AddFont(self::SERIF, '', 'LiberationSerif-Regular.json');
        $this->pdf->AddFont(self::SERIF, 'B', 'LiberationSerif-Bold.json');
        $this->pdf->AddFont(self::SERIF, 'I', 'LiberationSerif-Italic.json');
        $this->pdf->AddFont(self::SERIF, 'BI', 'LiberationSerif-BoldItalic.json');
        $this->pdf->SetFont(self::FONT, '', 9);
        $this->pdf->SetTextColor(0, 0, 0);
        $this->pdf->SetDrawColor(220, 0, 0);
        $this->pdf->SetLineWidth(0.1);
    }

    public function addPage(): void
    {
        $this->pdf->AddPage();
        $this->pages++;
    }

    public function frames(): bool
    {
        return $this->frames;
    }

    public function pages(): int
    {
        return $this->pages;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $rect  [x, y, w, h], мм
     * @param  array{align?: string, size?: float, min?: float, lines?: int, pad?: float}  $o
     * @return bool  false, если текст пришлось обрезать
     */
    public function text(array $rect, string $text, array $o = []): bool
    {
        [$x, $y, $w, $h] = $rect;

        if ($this->frames) {
            $this->pdf->Rect($x, $y, $w, $h);
        }

        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return true;
        }

        $align = $o['align'] ?? 'L';
        $size  = (float) ($o['size'] ?? 9);
        $min   = (float) ($o['min'] ?? max(4.5, $size * 0.6));
        $lines = max(1, (int) ($o['lines'] ?? 1));
        $pad   = (float) ($o['pad'] ?? 0.4);
        $avail = max(1.0, $w - 2 * $pad);

        $ok    = true;
        $rows  = [];
        $fsize = $size;

        // 1) уменьшаем шрифт, пока строка не влезет
        while (true) {
            $this->pdf->SetFontSize($fsize);
            $rows = $this->wrap($text, $avail, $lines);
            if ($rows !== null && $this->fitsHeight(count($rows), $fsize, $h)) {
                break;
            }
            if ($fsize <= $min) {
                break;
            }
            $fsize = max($min, $fsize - 0.25);
        }

        // 2) не влезло и при минимальном шрифте — обрезаем с многоточием
        if ($rows === null || !$this->fitsHeight(count($rows), $fsize, $h)) {
            $ok   = false;
            $rows = $this->truncate($text, $avail, $lines);
        }

        $lineH  = $this->lineHeight($fsize);
        $blockH = $lineH * count($rows);
        $top    = $y + max(0, ($h - $blockH) / 2);

        foreach ($rows as $i => $row) {
            $this->pdf->SetXY($x + $pad, $top + $i * $lineH);
            $this->pdf->Cell($avail, $lineH, $this->enc($row), 0, 0, $align);
        }

        return $ok;
    }

    /**
     * Чёрная линия формы (статический слой).
     */
    public function line(float $x1, float $y1, float $x2, float $y2, float $width): void
    {
        $this->pdf->SetDrawColor(0, 0, 0);
        $this->pdf->SetLineWidth($width);
        $this->pdf->Line($x1, $y1, $x2, $y2);
        $this->pdf->SetDrawColor(220, 0, 0);
        $this->pdf->SetLineWidth(0.1);
    }

    /**
     * Надпись формы: шрифт и размер как в xls, без сжатия; перенос по словам и после дефиса.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $rect
     * @param  array{pt: float, bold?: bool, italic?: bool, underline?: bool, ha?: int, va?: int, wrap?: bool, pad?: float}  $o
     */
    public function label(array $rect, string $text, array $o): void
    {
        [$x, $y, $w, $h] = $rect;

        $style = ($o['bold'] ?? false ? 'B' : '') . ($o['italic'] ?? false ? 'I' : '');
        $this->pdf->SetFont(self::SERIF, $style, (float) $o['pt']);

        $pad   = (float) ($o['pad'] ?? 0.3);
        $avail = max(0.5, $w - 2 * $pad);
        $ha    = (int) ($o['ha'] ?? 0);
        $va    = (int) ($o['va'] ?? 2);
        $pt    = (float) $o['pt'];
        $lineH = $pt * 0.3528 * 1.15;

        $rows = [$text];
        if (!empty($o['wrap']) && $this->width($text) > $avail) {
            $rows = $this->wrapPieces($text, $avail);
        }

        $blockH = $lineH * count($rows);
        if ($va === 0) {
            $top = $y;
        } elseif ($va === 1) {
            $top = $y + ($h - $blockH) / 2;
        } else {
            $top = $y + $h - $blockH;
        }

        $align = $ha === 3 ? 'R' : ($ha === 2 || $ha === 6 ? 'C' : 'L');
        foreach ($rows as $i => $row) {
            $this->pdf->SetXY($x + $pad, $top + $i * $lineH);
            $this->pdf->Cell($avail, $lineH, $this->enc($row), 0, 0, $align);
        }

        $this->pdf->SetFont(self::FONT, '', 9);
    }

    /**
     * Перенос по пробелам и после дефиса («Коли-чество»).
     *
     * @return array<int, string>
     */
    private function wrapPieces(string $text, float $avail): array
    {
        $rows    = [];
        $current = '';
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            $pieces = preg_split('/(?<=-)/u', $word, -1, PREG_SPLIT_NO_EMPTY);
            $glue   = $current === '' ? '' : ' ';
            foreach ($pieces as $piece) {
                $try = $current . $glue . $piece;
                if ($current === '' || $this->width($try) <= $avail) {
                    $current = $try;
                } else {
                    $rows[]  = $current;
                    $current = $piece;
                }
                $glue = '';
            }
        }
        if ($current !== '') {
            $rows[] = $current;
        }

        return $rows;
    }

    public function output(): string
    {
        return $this->pdf->Output('S');
    }

    private function lineHeight(float $pt): float
    {
        return $pt * 0.3528 * 1.1;
    }

    private function fitsHeight(int $rows, float $pt, float $h): bool
    {
        return $this->lineHeight($pt) * $rows <= $h + 0.2;
    }

    /**
     * Разбивает по словам на ≤ $maxLines строк ширины $avail; null — не помещается.
     *
     * @return array<int, string>|null
     */
    private function wrap(string $text, float $avail, int $maxLines): ?array
    {
        if ($this->width($text) <= $avail) {
            return [$text];
        }
        if ($maxLines === 1) {
            return null;
        }

        $rows    = [];
        $current = '';
        foreach (preg_split('/ /u', $text) as $word) {
            $try = $current === '' ? $word : $current . ' ' . $word;
            if ($this->width($try) <= $avail) {
                $current = $try;
                continue;
            }
            if ($current !== '') {
                $rows[] = $current;
            }
            if ($this->width($word) > $avail) {
                return null; // одно слово длиннее строки
            }
            $current = $word;
        }
        if ($current !== '') {
            $rows[] = $current;
        }

        return count($rows) <= $maxLines ? $rows : null;
    }

    /**
     * @return array<int, string>
     */
    private function truncate(string $text, float $avail, int $maxLines): array
    {
        $rows = [];
        $rest = $text;
        for ($i = 0; $i < $maxLines && $rest !== ''; $i++) {
            $line = '';
            $len  = mb_strlen($rest);
            $n    = 0;
            while ($n < $len && $this->width($line . mb_substr($rest, $n, 1) . ($i === $maxLines - 1 ? '…' : '')) <= $avail) {
                $line .= mb_substr($rest, $n, 1);
                $n++;
            }
            $rest = ltrim(mb_substr($rest, $n));
            if ($i === $maxLines - 1 && $rest !== '') {
                $line .= '…';
            }
            $rows[] = $line;
        }

        return $rows;
    }

    private function width(string $s): float
    {
        return $this->pdf->GetStringWidth($this->enc($s));
    }

    private function enc(string $s): string
    {
        $out = @iconv('UTF-8', 'CP1251//TRANSLIT//IGNORE', $s);

        return $out === false ? '' : $out;
    }
}
