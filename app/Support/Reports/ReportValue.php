<?php

namespace App\Support\Reports;

use Carbon\CarbonImmutable;

/** How a value is written in a document, the same way the screen writes it. */
final class ReportValue
{
    public static function text(mixed $value, string $format = 'text'): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }

        return match ($format) {
            'count' => self::number($value, 0),
            'decimal' => self::number($value, 2),
            'percent' => self::number($value, 1).' %',
            'days' => self::number($value, 1).' d',
            'currency' => number_format((float) $value, 2, ',', ' ').' AOA',
            'date' => CarbonImmutable::parse($value)->format('d/m/Y'),
            'trend' => implode('; ', array_map(fn (mixed $one): string => self::number($one, 3), array_slice($value, -6))),
            default => (string) $value,
        };
    }

    public static function change(array $figure): string
    {
        if ($figure['before'] === null || $figure['value'] === null) {
            return '';
        }
        if ((float) $figure['change'] === 0.0) {
            return 'Igual ao período anterior';
        }
        if ((float) $figure['before'] === 0.0) {
            return self::text($figure['before'], $figure['format']).' no período anterior';
        }

        return ($figure['change'] > 0 ? '+' : '−').self::text(abs($figure['change']), $figure['format'] === 'percent' ? 'decimal' : $figure['format']).($figure['format'] === 'percent' ? ' p.p.' : '').' face a '.self::text($figure['before'], $figure['format']);
    }

    private static function number(mixed $value, int $decimals): string
    {
        $text = number_format((float) $value, $decimals, ',', ' ');

        return $decimals > 0 ? rtrim(rtrim($text, '0'), ',') : $text;
    }
}
