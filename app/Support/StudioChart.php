<?php

namespace App\Support;

use Closure;

final class StudioChart
{
    private const PALETTE = ['#143d37', '#d9b05f', '#0f766e', '#475569', '#7c2d12', '#3f6f58'];

    /** @return list<string> */
    public static function split(string $value): array
    {
        $items = preg_split('/[\r\n;]+|(?<!\d),|,(?!\d)/', $value) ?: [];

        return array_values(array_filter(array_map('trim', $items), fn (string $item): bool => $item !== ''));
    }

    public static function format(float $value): string
    {
        return $value == 0 ? '0' : (string) (float) sprintf('%.12g', $value);
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Closure(string): string  $interpolate
     */
    public static function render(array $block, Closure $interpolate): string
    {
        $list = function (mixed $source) use ($interpolate): array {
            $items = [];
            foreach ((array) $source as $value) {
                $parts = self::split($interpolate((string) $value));
                array_push($items, ...($parts ?: ['']));
            }

            return $items;
        };
        $values = [];
        foreach (array_slice($list($block['chart_values'] ?? $block['chart_series'] ?? []), 0, 12) as $item) {
            $number = str_replace(',', '.', $item);
            if (! is_numeric($number) || ! is_finite((float) $number)) {
                return '';
            }
            $values[] = (float) $number;
        }
        if ($values === []) {
            return '';
        }

        $labels = $list($block['chart_labels'] ?? []);
        $colors = array_values(array_filter($list($block['chart_colors'] ?? []), fn (string $color): bool => preg_match('/^#[0-9a-f]{6}$/i', $color) === 1)) ?: self::PALETTE;
        $title = e($interpolate((string) (($block['chart_title'] ?? '') ?: ($block['title'] ?? 'Gráfico'))));
        $background = trim($interpolate((string) ($block['chart_background_color'] ?? '')));
        $background = preg_match('/^#[0-9a-f]{6}$/i', $background) ? $background : '#f8f4ea';
        $primary = trim($interpolate((string) ($block['chart_primary_color'] ?? '')));
        $primary = preg_match('/^#[0-9a-f]{6}$/i', $primary) ? $primary : $colors[0];
        $show = (bool) ($block['chart_show_values'] ?? true);
        $channels = array_map(function (string $pair): float {
            $channel = hexdec($pair) / 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($background, 1), 2));
        [$ink, $muted, $grid, $edge] = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2] < 0.42
            ? ['#fffdf7', '#d7e3dc', '#48615a', '#07110f']
            : ['#0f172a', '#64748b', '#cbd5e1', '#fffaf0'];

        $type = $block['chart_type'] ?? 'bar';
        $invalidRing = $type === 'doughnut' && (min($values) < 0 || ! is_finite(array_sum($values)));
        if ($invalidRing || ! in_array($type, ['bar', 'line', 'doughnut'], true)) {
            $type = 'bar';
        }
        $height = 260;
        $body = '';
        $count = count($values);
        $names = [];
        foreach ($values as $i => $value) {
            $names[] = ($labels[$i] ?? '') !== '' ? $labels[$i] : 'S'.($i + 1);
        }
        if ($type === 'doughnut') {
            $total = array_sum($values);
            $height = max($height, 78 + $count * 26);
            $offset = 0;
            $body = '<circle cx="130" cy="128" r="40" fill="none" stroke="'.$grid.'" stroke-width="18"/>';
            foreach ($values as $i => $value) {
                $color = $colors[$i % count($colors)];
                if ($value > 0) {
                    $length = ($value / $total) * 251.2;
                    $body .= sprintf('<circle cx="130" cy="128" r="40" fill="none" stroke="%s" stroke-width="18" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 130 128)"/>',
                        $color, $length, 251.2 - $length, -$offset);
                    $offset += $length;
                }
                $y = 70 + $i * 26;
                $body .= sprintf('<rect x="220" y="%d" width="12" height="12" rx="3" fill="%s"/><text x="240" y="%d" font-size="12" fill="%s"%s>%s</text>',
                    $y - 10, $color, $y, $muted, mb_strlen($names[$i]) > 30 ? ' textLength="204" lengthAdjust="spacingAndGlyphs"' : '', e($names[$i]));
                if ($show) {
                    $body .= '<text x="532" y="'.$y.'" font-size="12" font-weight="700" fill="'.$ink.'" text-anchor="end">'.self::format($value).'</text>';
                }
            }
            $body .= '<text x="130" y="126" text-anchor="middle" font-size="18" font-weight="800" fill="'.$ink.'">'.self::format($total).'</text>';
            $body .= '<text x="130" y="144" text-anchor="middle" font-size="10" fill="'.$muted.'">total</text>';
        } else {
            // Scale before subtracting so opposite, large readings still have a finite range.
            $scale = max(abs(min($values)), abs(max($values))) ?: 1;
            $low = min(min($values), 0) / $scale;
            $span = (max(max($values), 0) / $scale - $low) ?: 1;
            $baseline = 202 + $low / $span * 132;
            $slot = 470 / $count;
            $line = $type === 'line';
            $indexed = max(array_map('mb_strlen', $names)) * 6 > $slot - 4;
            $points = [];
            $marks = '';
            $body = sprintf('<line x1="52" y1="%.1f" x2="532" y2="%.1f" stroke="%s"/><line x1="52" y1="70" x2="52" y2="202" stroke="%s"/>', $baseline, $baseline, $grid, $grid);
            foreach ($values as $i => $value) {
                $x = $line ? 58 + $i * 470 / max(1, $count - 1) : 58 + ($i + 0.5) * $slot;
                $y = 202 - ($value / $scale - $low) / $span * 132;
                $color = $colors[$i % count($colors)];
                if ($line) {
                    $points[] = sprintf('%.1f,%.1f', $x, $y);
                    $marks .= sprintf('<circle cx="%.1f" cy="%.1f" r="5" fill="%s" stroke="%s" stroke-width="2"/>', $x, $y, $color, $edge);
                } else {
                    $marks .= sprintf('<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="4" fill="%s"/>',
                        $x - $slot * 0.35, min($baseline, $y), $slot * 0.7, abs($y - $baseline), $color);
                }
                if ($show) {
                    $marks .= sprintf('<text x="%.1f" y="%.1f" text-anchor="middle" font-size="11" font-weight="700" fill="%s">%s</text>',
                        $x, $y + ($value < 0 ? 16 : -10), $ink, self::format($value));
                }
                $label = e($names[$i]);
                $marks .= sprintf('<text x="%.1f" y="238" text-anchor="middle" font-size="10" fill="%s">%s</text>', $x, $muted, $indexed ? $i + 1 : $label);
                if ($indexed) {
                    $height = 264 + (int) ceil($count / 2) * 20;
                    $marks .= sprintf('<text x="%d" y="%d" font-size="11" fill="%s"%s>%d · %s</text>', 28 + ($i % 2) * 260, 264 + intdiv($i, 2) * 20,
                        $muted, mb_strlen($names[$i]) > 34 ? ' textLength="240" lengthAdjust="spacingAndGlyphs"' : '', $i + 1, $label);
                }
            }
            if ($line) {
                $body .= '<polyline points="'.implode(' ', $points).'" fill="none" stroke="'.$primary.'" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>';
            }
            $body .= $marks;
            if ($invalidRing) {
                $body .= '<text x="28" y="'.($height + 4).'" font-size="11" fill="'.$muted.'">Escala em barras para valores sem proporção circular.</text>';
                $height += 24;
            }
        }

        return <<<SVG
<svg class="report-chart-svg" data-chart-type="{$type}" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 560 {$height}" role="img" aria-label="{$title}" style="font-family:inherit;"><rect width="560" height="{$height}" rx="24" fill="{$background}"/><text x="28" y="38" font-size="16" font-weight="700" fill="{$ink}">{$title}</text>{$body}</svg>
SVG;
    }
}
