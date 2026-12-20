<?php

namespace App\Support;

/**
 * Performance scores of a proficiency test (ISO 13528:2022), from a result x
 * with expanded uncertainty U(x), an assigned value X with standard
 * uncertainty u(X), and the standard deviation for proficiency σpt:
 *
 * - z    = (x − X) / σpt
 * - z'   = (x − X) / √(σpt² + u(X)²)
 * - zeta = (x − X) / √(u(x)² + u(X)²), with u(x) = U(x) / 2
 * - En   = (x − X) / √(U(x)² + U(X)²), with U(X) = 2·u(X)
 *
 * |score| ≤ 2 is satisfactory, between 2 and 3 questionable, 3 or more
 * unsatisfactory. En has one limit: above 1 is unsatisfactory.
 */
class ProficiencyScore
{
    public const METHODS = ['z', 'z_prime', 'zeta', 'en'];

    /**
     * The score a result has, or null while something it needs is missing.
     *
     * @param  array<string, mixed>  $cell
     * @param  array<string, mixed>  $parameter
     */
    public static function of(array $cell, array $parameter, string $method = 'z'): ?float
    {
        $value = self::number($cell['value'] ?? null);
        $assigned = self::number($cell['assigned_value'] ?? null) ?? self::number($parameter['assigned_value'] ?? null);

        if ($value === null || $assigned === null) {
            return null;
        }

        $deviation = self::number($parameter['standard_deviation'] ?? null);
        $reference = self::number($parameter['assigned_uncertainty'] ?? null);
        $expanded = self::number($cell['uncertainty'] ?? null);

        $scale = match ($method) {
            'z_prime' => $deviation > 0 && $reference !== null ? hypot($deviation, $reference) : null,
            'zeta' => $expanded > 0 ? hypot($expanded / 2, $reference ?? 0.0) : null,
            'en' => $expanded > 0 ? hypot($expanded, 2 * ($reference ?? 0.0)) : null,
            default => $deviation > 0 ? $deviation : null,
        };

        return $scale === null ? null : round(($value - $assigned) / $scale, 2);
    }

    public static function outcome(float $score, string $method = 'z'): string
    {
        $size = abs($score);

        return match (true) {
            $method === 'en' => $size > 1 ? 'unsatisfactory' : 'satisfactory',
            $size >= 3 => 'unsatisfactory',
            $size >= 2 => 'questionable',
            default => 'satisfactory',
        };
    }

    /**
     * Fills the scores that can be worked out and were not given. A score
     * written by a person, or by the provider's report, is kept.
     *
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, array<string, mixed>>  $parameters  by row key
     * @param  callable(?string, ?string): string  $key
     * @return list<array<string, mixed>>
     */
    public static function fill(array $groups, array $parameters, string $method, callable $key): array
    {
        foreach ($groups as &$group) {
            foreach ($group['results'] ?? [] as $index => $cell) {
                if (self::number($cell['z_score'] ?? null) !== null) {
                    continue;
                }

                $score = self::of($cell, $parameters[$key($cell['parameter_code'] ?? null, $cell['parameter'] ?? null)] ?? [], $method);
                if ($score !== null) {
                    $group['results'][$index]['z_score'] = $score;
                    if (in_array($cell['outcome'] ?? 'pending', ['pending', null], true)) {
                        $group['results'][$index]['outcome'] = self::outcome($score, $method);
                    }
                }
            }
        }

        return $groups;
    }

    public static function number(mixed $value): ?float
    {
        $text = is_string($value) ? str_replace(',', '.', trim($value)) : $value;

        return is_numeric($text) ? (float) $text : null;
    }
}
