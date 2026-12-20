<?php

namespace App\Support;

use App\Models\VAPLabel;

/**
 * Where things go on a label and on the sheet that carries it, in millimetres.
 * `resources/js/Support/label-layout.mjs` makes the same decisions for the
 * screen; `tests/Frontend/label-layout.json` holds the cases both must solve.
 */
final class LabelSheet
{
    private const MARGIN = 2.0;

    private const GAP = 1.0;

    public const PAPERS = [
        'A3' => [297.0, 420.0],
        'A4' => [210.0, 297.0],
        'Letter' => [215.9, 279.4],
        'Legal' => [215.9, 355.6],
    ];

    /**
     * The codes and the logo of a label: at the place it gives them, otherwise
     * QR at the top left, logo at the top right and barcode at the bottom right.
     *
     * @return array<'qr'|'barcode'|'logo', array{left: float, top: float, width: float, height: float}>
     */
    public static function parts(VAPLabel $label): array
    {
        $width = (float) $label->width;
        $height = (float) $label->height;
        $qr = (float) ($label->qr_code_size ?: 10);
        $logo = (float) ($label->logo_size ?: 15);
        $barcode = [(float) ($label->barcode_width ?: 30), (float) ($label->barcode_height ?: 10)];
        $parts = [];

        if ($label->has_qr_code) {
            $parts['qr'] = self::part($label->qr_code_position, self::MARGIN, self::MARGIN, $qr, $qr);
        }
        if (filled($label->logo_path)) {
            $parts['logo'] = self::part($label->logo_position, $width - self::MARGIN - $logo, self::MARGIN, $logo, $logo);
        }
        if ($label->has_barcode) {
            $parts['barcode'] = self::part($label->barcode_position, $width - self::MARGIN - $barcode[0], $height - self::MARGIN - $barcode[1], ...$barcode);
        }

        return $parts;
    }

    /**
     * The largest free rectangle of a label, so its text never prints over a
     * code. A label with no room left keeps the whole surface, as before.
     *
     * @param  array<string, array{left: float, top: float, width: float, height: float}>  $parts
     * @return array{left: float, top: float, width: float, height: float}
     */
    public static function textBox(float $width, float $height, array $parts): array
    {
        $whole = ['left' => self::MARGIN, 'top' => self::MARGIN, 'width' => max(1.0, $width - self::MARGIN * 2), 'height' => max(1.0, $height - self::MARGIN * 2)];
        $lefts = [self::MARGIN];
        $tops = [self::MARGIN];
        $rights = [$width - self::MARGIN];
        $bottoms = [$height - self::MARGIN];

        foreach ($parts as $part) {
            $lefts[] = $part['left'] + $part['width'] + self::GAP;
            $rights[] = $part['left'] - self::GAP;
            $tops[] = $part['top'] + $part['height'] + self::GAP;
            $bottoms[] = $part['top'] - self::GAP;
        }

        $best = null;
        $area = 0.0;
        foreach ($lefts as $left) {
            foreach ($rights as $right) {
                foreach ($tops as $top) {
                    foreach ($bottoms as $bottom) {
                        $size = round(($right - $left) * ($bottom - $top), 2);
                        if ($left < self::MARGIN || $top < self::MARGIN || $right > $width - self::MARGIN || $bottom > $height - self::MARGIN
                            || $right - $left < 8 || $bottom - $top < 3 || $size <= $area) {
                            continue;
                        }
                        $free = collect($parts)->every(fn (array $part): bool => $part['left'] >= $right || $left >= $part['left'] + $part['width']
                            || $part['top'] >= $bottom || $top >= $part['top'] + $part['height']);
                        if ($free) {
                            $area = $size;
                            $best = ['left' => round($left, 2), 'top' => round($top, 2), 'width' => round($right - $left, 2), 'height' => round($bottom - $top, 2)];
                        }
                    }
                }
            }
        }

        return $best ?? $whole;
    }

    /**
     * The sheet in millimetres. A roll ("Label") is as large as the label itself.
     *
     * @param  list<array{0: float, 1: float}>  $sizes
     * @param  array<string, mixed>  $settings
     * @return array{width: float, height: float, margin: float, spacing: float, columns: int, rows: int, start_at: int}
     */
    public static function paper(array $sizes, array $settings): array
    {
        if (($settings['page_size'] ?? null) === 'Label') {
            return ['width' => max(array_column($sizes, 0)), 'height' => max(array_column($sizes, 1)), 'margin' => 0.0, 'spacing' => 0.0, 'columns' => 1, 'rows' => 1, 'start_at' => 1];
        }

        [$width, $height] = self::PAPERS[$settings['page_size'] ?? 'A4'] ?? self::PAPERS['A4'];
        if (($settings['orientation'] ?? 'portrait') === 'landscape') {
            [$width, $height] = [$height, $width];
        }

        return [
            'width' => $width,
            'height' => $height,
            'margin' => (float) ($settings['margin'] ?? 5),
            'spacing' => (float) ($settings['spacing'] ?? 5),
            'columns' => (int) ($settings['columns'] ?? 0),
            'rows' => (int) ($settings['rows'] ?? 0),
            'start_at' => max(1, (int) ($settings['start_at'] ?? 1)),
        ];
    }

    /**
     * Puts each label on its page, row by row, after the positions already used
     * on the first sheet. Zero columns or rows means as many as fit.
     *
     * @param  list<array{0: float, 1: float}>  $sizes
     * @param  array{width: float, height: float, margin: float, spacing: float, columns: int, rows: int, start_at: int}  $paper
     * @return list<array{page: int, left: float, top: float}>
     */
    public static function place(array $sizes, array $paper): array
    {
        if ($sizes === []) {
            return [];
        }

        $used = $paper['start_at'] - 1;
        $right = $paper['width'] - $paper['margin'] + 0.01;
        $bottom = $paper['height'] - $paper['margin'] + 0.01;
        $left = $top = $paper['margin'];
        $page = $row = $column = 0;
        $rowHeight = 0.0;
        $places = [];

        foreach ([...array_fill(0, $used, $sizes[0]), ...$sizes] as $index => [$width, $height]) {
            if ($column > 0 && (($paper['columns'] > 0 && $column >= $paper['columns']) || $left + $width > $right)) {
                $left = $paper['margin'];
                $top += $rowHeight + $paper['spacing'];
                $rowHeight = 0.0;
                $column = 0;
                $row++;
            }
            if (($row > 0 || $column > 0) && (($paper['rows'] > 0 && $row >= $paper['rows']) || $top + $height > $bottom)) {
                $left = $top = $paper['margin'];
                $rowHeight = 0.0;
                $row = $column = 0;
                $page++;
            }
            if ($index >= $used) {
                $places[] = ['page' => $page, 'left' => round($left, 2), 'top' => round($top, 2)];
            }
            $left += $width + $paper['spacing'];
            $rowHeight = max($rowHeight, $height);
            $column++;
        }

        // Used positions may fill whole sheets; those are not printed again.
        $first = $places[0]['page'];

        return array_map(fn (array $place): array => [...$place, 'page' => $place['page'] - $first], $places);
    }

    /**
     * @param  array{top?: mixed, left?: mixed}|null  $position
     * @return array{left: float, top: float, width: float, height: float}
     */
    private static function part(?array $position, float $left, float $top, float $width, float $height): array
    {
        $placed = is_numeric($position['top'] ?? null) && is_numeric($position['left'] ?? null);

        return [
            'left' => round($placed ? (float) $position['left'] : $left, 2),
            'top' => round($placed ? (float) $position['top'] : $top, 2),
            'width' => $width,
            'height' => $height,
        ];
    }
}
