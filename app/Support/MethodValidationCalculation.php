<?php

namespace App\Support;

/**
 * What the readings of a validation study show. `resources/js/Support/methodValidation.mjs`
 * makes the same calculation while the person types; `tests/Frontend/method-validation-cases.json`
 * holds the cases both must solve.
 */
final class MethodValidationCalculation
{
    /** characteristic => [label, what is judged] */
    public const CHARACTERISTICS = [
        'repeatability' => 'Repetibilidade',
        'intermediate_precision' => 'Precisão intermédia',
        'trueness' => 'Veracidade',
        'linearity' => 'Linearidade',
        'detection_limit' => 'Limites de detecção e quantificação',
        'selectivity' => 'Selectividade',
        'robustness' => 'Robustez',
        'other' => 'Outra característica',
    ];

    /** Characteristics the person judges, because there is no single figure for them. */
    public const JUDGED = ['selectivity', 'robustness', 'other'];

    /**
     * @param  array{characteristic: string, readings: ?list<list<float|int>>, reference_value: ?float, reference_uncertainty: ?float, limit_min: ?float, limit_max: ?float, judged: ?string}  $study
     * @return array{figures: array<string, float|int|null>, value: ?float, meets: ?bool, issue: ?string}
     */
    public static function evaluate(array $study): array
    {
        if (in_array($study['characteristic'], self::JUDGED, true)) {
            return ['figures' => [], 'value' => null, 'meets' => $study['judged'] === null ? null : $study['judged'] === 'pass', 'issue' => $study['judged'] === null ? 'no_judgement' : null];
        }
        $rows = array_values(array_filter(array_map(fn (array $row): array => array_map(floatval(...), array_values($row)), $study['readings'] ?? []), fn (array $row): bool => $row !== []));
        [$figures, $value, $issue] = match ($study['characteristic']) {
            'repeatability' => self::repeatability(array_merge(...$rows ?: [[]])),
            'intermediate_precision' => self::intermediate($rows),
            'trueness' => self::trueness(array_merge(...$rows ?: [[]]), $study['reference_value'], $study['reference_uncertainty']),
            'linearity' => self::linearity($rows),
            'detection_limit' => self::detection(array_merge(...$rows ?: [[]])),
        };
        $limited = $study['limit_min'] !== null || $study['limit_max'] !== null;

        return [
            'figures' => $figures, 'value' => $value, 'issue' => $issue ?? ($limited ? null : 'no_limit'),
            'meets' => $value === null || ! $limited ? null
                : ($study['limit_min'] === null || $value >= $study['limit_min']) && ($study['limit_max'] === null || $value <= $study['limit_max']),
        ];
    }

    /**
     * @param  list<float>  $values
     * @return array{array<string, float|int|null>, ?float, ?string}
     */
    private static function repeatability(array $values): array
    {
        if (count($values) < 2) {
            return [['count' => count($values)], null, 'few_readings'];
        }
        $mean = self::mean($values);
        $deviation = self::deviation($values);
        $relative = $mean == 0.0 ? null : $deviation / abs($mean) * 100;

        return [['count' => count($values), 'mean' => $mean, 'deviation' => $deviation, 'limit' => 2.8 * $deviation, 'degrees' => count($values) - 1], $relative, $relative === null ? 'zero_mean' : null];
    }

    /**
     * One-way analysis of variance: each row is one day, one operator or one batch.
     *
     * @param  list<list<float>>  $groups
     * @return array{array<string, float|int|null>, ?float, ?string}
     */
    private static function intermediate(array $groups): array
    {
        $values = array_merge(...$groups ?: [[]]);
        $total = count($values);
        $number = count($groups);
        if ($number < 2 || $total <= $number) {
            return [['count' => $total, 'groups' => $number], null, 'few_groups'];
        }
        $mean = self::mean($values);
        $within = $between = $squares = 0.0;
        foreach ($groups as $group) {
            $own = self::mean($group);
            $within += array_sum(array_map(fn (float $value): float => ($value - $own) ** 2, $group));
            $between += count($group) * ($own - $mean) ** 2;
            $squares += count($group) ** 2;
        }
        $repeatability = $within / ($total - $number);
        $size = ($total - $squares / $total) / ($number - 1);
        $spread = max(0.0, ($between / ($number - 1) - $repeatability) / $size);
        $deviation = sqrt($repeatability + $spread);
        $relative = $mean == 0.0 ? null : $deviation / abs($mean) * 100;

        return [[
            'count' => $total, 'groups' => $number, 'mean' => $mean, 'repeatability' => sqrt($repeatability), 'between' => sqrt($spread), 'deviation' => $deviation, 'degrees' => $total - 1,
        ], $relative, $relative === null ? 'zero_mean' : null];
    }

    /**
     * @param  list<float>  $values
     * @return array{array<string, float|int|null>, ?float, ?string}
     */
    private static function trueness(array $values, ?float $reference, ?float $uncertainty): array
    {
        if ($reference === null || $reference == 0.0) {
            return [['count' => count($values)], null, 'no_reference'];
        }
        if (count($values) < 2) {
            return [['count' => count($values)], null, 'few_readings'];
        }
        $mean = self::mean($values);
        $bias = $mean - $reference;
        $own = sqrt(self::deviation($values) ** 2 / count($values) + ($uncertainty ?? 0.0) ** 2);

        return [[
            'count' => count($values), 'mean' => $mean, 'bias' => $bias, 'relative_bias' => $bias / abs($reference) * 100,
            // Whether the bias is more than what chance and the reference explain.
            'uncertainty' => $own, 'significant' => abs($bias) > 2 * $own ? 1 : 0,
        ], $mean / $reference * 100, null];
    }

    /**
     * @param  list<list<float>>  $pairs
     * @return array{array<string, float|int|null>, ?float, ?string}
     */
    private static function linearity(array $pairs): array
    {
        $pairs = array_values(array_filter($pairs, fn (array $pair): bool => count($pair) >= 2));
        $x = array_column($pairs, 0);
        if (count($pairs) < 3 || count(array_unique($x)) < 3) {
            return [['count' => count($pairs)], null, 'few_levels'];
        }
        $y = array_column($pairs, 1);
        [$centre, $height] = [self::mean($x), self::mean($y)];
        $sxx = $sxy = $syy = 0.0;
        foreach ($pairs as [$across, $up]) {
            $sxx += ($across - $centre) ** 2;
            $sxy += ($across - $centre) * ($up - $height);
            $syy += ($up - $height) ** 2;
        }
        if ($syy == 0.0) {
            return [['count' => count($pairs)], null, 'few_levels'];
        }
        $slope = $sxy / $sxx;
        $intercept = $height - $slope * $centre;
        $left = 0.0;
        $worst = null;
        foreach ($pairs as [$across, $up]) {
            $expected = $intercept + $slope * $across;
            $left += ($up - $expected) ** 2;
            // At the blank the expected value is close to zero, and a share of it means nothing.
            if ($across != 0.0 && $expected != 0.0) {
                $worst = max($worst ?? 0.0, abs(($up - $expected) / $expected) * 100);
            }
        }

        return [[
            'count' => count($pairs), 'levels' => count(array_unique($x)), 'slope' => $slope, 'intercept' => $intercept,
            'residual' => sqrt($left / (count($pairs) - 2)), 'worst' => $worst,
        ], 1 - $left / $syy, null];
    }

    /**
     * From blanks or samples close to the limit: three and ten standard deviations.
     *
     * @param  list<float>  $values
     * @return array{array<string, float|int|null>, ?float, ?string}
     */
    private static function detection(array $values): array
    {
        if (count($values) < 2) {
            return [['count' => count($values)], null, 'few_readings'];
        }
        $deviation = self::deviation($values);

        return [['count' => count($values), 'mean' => self::mean($values), 'deviation' => $deviation, 'detection' => 3 * $deviation], 10 * $deviation, null];
    }

    /** @param list<float> $values */
    private static function mean(array $values): float
    {
        return array_sum($values) / count($values);
    }

    /** @param list<float> $values */
    private static function deviation(array $values): float
    {
        $mean = self::mean($values);

        return sqrt(array_sum(array_map(fn (float $value): float => ($value - $mean) ** 2, $values)) / (count($values) - 1));
    }
}
