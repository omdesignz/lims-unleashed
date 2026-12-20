<?php

namespace App\Support\Reports;

/** A chart of a report drawn for paper: columns side by side or stacked, or one line. */
final class ReportChartImage
{
    private const WIDTH = 760;

    private const HEIGHT = 250;

    private const COLOURS = ['#0653b8', '#111f3f', '#7fb0ee', '#8a5200'];

    private const TONES = ['ok' => '#1b7a46', 'bad' => '#b42332', 'neutral' => '#b8c0cc', 'warn' => '#8a5200'];

    /** @param  array{kind: string, categories: list<string>, series: list<array<string, mixed>>, format: string, stacked: bool}  $chart */
    public static function uri(array $chart): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode(self::svg($chart));
    }

    /** @param  array{kind: string, categories: list<string>, series: list<array<string, mixed>>, format: string, stacked: bool}  $chart */
    public static function svg(array $chart): string
    {
        [$left, $top, $plotWidth, $plotHeight] = [58, 30, self::WIDTH - 72, self::HEIGHT - 60];
        $steps = max(1, count($chart['categories']));
        $slot = $plotWidth / $steps;
        $heights = array_map(fn (int $step): float => $chart['stacked']
            ? array_sum(array_map(fn (array $one): float => (float) ($one['data'][$step] ?? 0), $chart['series']))
            : max(0, ...array_map(fn (array $one): float => (float) ($one['data'][$step] ?? 0), $chart['series'])), array_keys($chart['categories']));
        $tick = self::tick(max([0, ...$heights]));
        $ceiling = max($tick, ceil(max([0, ...$heights]) / $tick) * $tick);
        $y = fn (float $value): float => round($top + $plotHeight - $value / $ceiling * $plotHeight, 2);
        $colour = fn (array $one, int $index): string => self::TONES[$one['tone'] ?? ''] ?? self::COLOURS[$index % count(self::COLOURS)];

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.self::WIDTH.'" height="'.self::HEIGHT.'" viewBox="0 0 '.self::WIDTH.' '.self::HEIGHT.'" font-family="DejaVu Sans, Arial, sans-serif"><rect x="0" y="0" width="'.self::WIDTH.'" height="'.self::HEIGHT.'" fill="#ffffff"/>';
        $at = $left;
        foreach ($chart['series'] as $index => $one) {
            $svg .= '<rect x="'.$at.'" y="8" width="9" height="9" fill="'.$colour($one, $index).'"/><text x="'.($at + 14).'" y="16.5" font-size="10" fill="#374151">'.e($one['name']).'</text>';
            $at += 34 + mb_strlen($one['name']) * 6;
        }
        for ($value = 0.0; $value <= $ceiling + $tick / 2; $value += $tick) {
            $svg .= '<line x1="'.$left.'" y1="'.$y($value).'" x2="'.($left + $plotWidth).'" y2="'.$y($value).'" stroke="'.($value === 0.0 ? '#6b7280' : '#e5e7eb').'" stroke-width="0.8"/><text x="'.($left - 6).'" y="'.($y($value) + 3).'" font-size="9" text-anchor="end" fill="#4b5563">'.e(self::short($value)).'</text>';
        }
        $svg .= $chart['kind'] === 'line' ? self::line($chart, $left, $slot, $y, $colour) : self::columns($chart, $left, $slot, $y, $colour);
        $every = (int) ceil($steps / 14);
        foreach ($chart['categories'] as $step => $label) {
            if ($step % $every === 0) {
                $svg .= '<text x="'.round($left + $slot * ($step + 0.5), 2).'" y="'.($top + $plotHeight + 16).'" font-size="9" text-anchor="middle" fill="#4b5563">'.e($label).'</text>';
            }
        }

        return $svg.'</svg>';
    }

    /** @param  array<string, mixed>  $chart */
    private static function columns(array $chart, float $left, float $slot, callable $y, callable $colour): string
    {
        $svg = '';
        $side = $chart['stacked'] ? 1 : count($chart['series']);
        $width = min(26, $slot * 0.72 / $side);
        foreach (array_keys($chart['categories']) as $step) {
            $start = $left + $slot * ($step + 0.5) - $width * $side / 2;
            $base = 0.0;
            foreach ($chart['series'] as $index => $one) {
                $value = (float) ($one['data'][$step] ?? 0);
                if ($value <= 0) {
                    continue;
                }
                $from = $chart['stacked'] ? $base : 0.0;
                $x = $chart['stacked'] ? $start : $start + $index * $width;
                $svg .= '<rect x="'.round($x, 2).'" y="'.$y($from + $value).'" width="'.round($width - ($side > 1 ? 1 : 0), 2).'" height="'.round($y($from) - $y($from + $value), 2).'" fill="'.$colour($one, $index).'"/>';
                $base += $value;
            }
        }

        return $svg;
    }

    /** @param  array<string, mixed>  $chart */
    private static function line(array $chart, float $left, float $slot, callable $y, callable $colour): string
    {
        $svg = '';
        foreach ($chart['series'] as $index => $one) {
            $last = null;
            foreach (array_keys($chart['categories']) as $step) {
                $value = $one['data'][$step] ?? null;
                if ($value === null) {
                    $last = null;

                    continue;
                }
                $point = [round($left + $slot * ($step + 0.5), 2), $y((float) $value)];
                $svg .= $last === null ? '' : '<line x1="'.$last[0].'" y1="'.$last[1].'" x2="'.$point[0].'" y2="'.$point[1].'" stroke="'.$colour($one, $index).'" stroke-width="1.6"/>';
                $svg .= '<circle cx="'.$point[0].'" cy="'.$point[1].'" r="2.6" fill="'.$colour($one, $index).'"/>';
                $last = $point;
            }
        }

        return $svg;
    }

    /** A round step that cuts the scale in about four. */
    private static function tick(float $highest): float
    {
        if ($highest <= 0) {
            return 1.0;
        }
        $rough = $highest / 4;
        $power = 10 ** floor(log10($rough));
        foreach ([1, 2, 5, 10] as $factor) {
            if ($rough <= $factor * $power) {
                return max($factor * $power, $highest >= 4 ? 1.0 : 0.0);
            }
        }

        return 10 * $power;
    }

    private static function short(float $value): string
    {
        return match (true) {
            $value >= 1_000_000 => ReportValue::text($value / 1_000_000, 'decimal').' M',
            $value >= 10_000 => ReportValue::text($value / 1_000, 'decimal').' mil',
            default => ReportValue::text($value, 'decimal'),
        };
    }
}
