<?php

namespace App\Support;

/**
 * Errors, uncertainty and conformity of a calibration, point by point (JCGM 100 "GUM",
 * EA-4/02, ILAC P14 and ILAC G8).
 *
 * Every contribution u_i is a standard uncertainty in the unit of the result. They are
 * combined in quadrature; the effective degrees of freedom (Welch-Satterthwaite) choose the
 * coverage factor for 95,45 %; the expanded uncertainty is never reported below the
 * laboratory's calibration and measurement capability (CMC).
 *
 * `resources/js/Support/calibration.mjs` makes the same calculation while the person types;
 * `tests/Frontend/calibration-cases.json` holds the cases both must solve.
 */
final class CalibrationEngine
{
    /** The standard embodies the value; the instrument is read (weights on a balance). */
    public const INDICATION = 'indication';

    /** Instrument and standard are read side by side (thermometers in a bath). */
    public const COMPARISON = 'comparison';

    /** The item embodies the value; the standard measures it (a pipette on a balance). */
    public const MEASURE = 'measure';

    /** A comparator reads the standard and the item in turn (weights, gauge blocks). */
    public const SUBSTITUTION = 'substitution';

    public const DISTRIBUTIONS = ['normal' => 2.0, 'standard' => 1.0, 'rectangular' => 1.7320508075688772, 'triangular' => 2.449489742783178, 'ushaped' => 1.4142135623730951];

    public const SOURCES = ['repeatability', 'resolution', 'standard', 'drift', 'eccentricity', 'hysteresis', 'fixed'];

    /** t for 95,45 % by degrees of freedom (GUM, table G.2). In between, the next lower is used. */
    private const COVERAGE = [
        1 => 13.97, 2 => 4.53, 3 => 3.31, 4 => 2.87, 5 => 2.65, 6 => 2.52, 7 => 2.43, 8 => 2.37, 9 => 2.32, 10 => 2.28,
        11 => 2.25, 12 => 2.23, 13 => 2.21, 14 => 2.20, 15 => 2.18, 16 => 2.17, 17 => 2.16, 18 => 2.15, 19 => 2.14, 20 => 2.13,
        25 => 2.11, 30 => 2.09, 35 => 2.07, 40 => 2.06, 45 => 2.06, 50 => 2.05, 100 => 2.025,
    ];

    /**
     * One run (as found, or as left after an adjustment).
     *
     * @param  array<string, mixed>  $procedure  model and configuration
     * @param  array<string, mixed>  $instrument  unit, resolution, range and tolerance
     * @param  array<string, mixed>  $run  points and checks
     * @param  array<int|string, array<string, mixed>>  $standards  by standard id: kind, coverage_factor and values
     * @return array{points: list<array<string, mixed>>, checks: array<string, mixed>, conformity: ?string}
     */
    public static function evaluate(array $procedure, array $instrument, array $run, array $standards): array
    {
        $configuration = $procedure['configuration'] ?? [];
        $configuration['conversion_factor'] = self::number($run['conversion_factor'] ?? null) ?? ($configuration['conversion_factor'] ?? null);
        $checks = self::checks($run['checks'] ?? []);
        $points = [];

        foreach ($run['points'] ?? [] as $index => $point) {
            $points[$index] = self::measure($procedure['model'] ?? self::INDICATION, $configuration, $point, $standards);
        }
        foreach ($points as $index => $point) {
            $points[$index] = self::judge($configuration, $instrument, $checks, $point, self::hysteresis($points, $point));
        }

        $judged = array_filter(array_column($points, 'conformity'));
        $order = ['fail', 'conditional_fail', 'conditional_pass', 'pass'];

        return [
            'points' => array_values($points),
            'checks' => $checks,
            'conformity' => $judged === [] ? null : $order[min(array_map(fn (string $value): int => array_search($value, $order, true), $judged))],
        ];
    }

    /**
     * The value a standard gives to a nominal, with what it costs in uncertainty. Pieces of a
     * set add up, and so do their uncertainties, because they come from the same laboratory.
     *
     * @param  list<array{standard_id: int|string|null, nominal: mixed, mark?: ?string}>  $references
     * @param  array<int|string, array<string, mixed>>  $standards
     * @return array{value: ?float, uncertainty: float, drift: float, issue: ?string}
     */
    public static function reference(array $references, array $standards): array
    {
        $total = ['value' => 0.0, 'uncertainty' => 0.0, 'drift' => 0.0, 'issue' => null];
        $used = 0;

        foreach ($references as $reference) {
            $standard = $standards[$reference['standard_id'] ?? ''] ?? null;
            $nominal = self::number($reference['nominal'] ?? null);
            if ($standard === null || $nominal === null) {
                continue;
            }
            $found = self::lookup($standard, $nominal, $reference['mark'] ?? null);
            if ($found === null) {
                return ['value' => null, 'uncertainty' => 0.0, 'drift' => 0.0, 'issue' => 'outside_standard'];
            }
            $used++;
            $total['value'] += $nominal + $found['correction'];
            $total['uncertainty'] += $found['uncertainty'] / max(1.0, self::number($standard['coverage_factor'] ?? null) ?? 2.0);
            $total['drift'] += $found['drift'];
        }

        return $used ? $total : ['value' => null, 'uncertainty' => 0.0, 'drift' => 0.0, 'issue' => 'no_standard'];
    }

    /**
     * A certified value of a standard; between two certified points of a scale the correction
     * is interpolated and the larger uncertainty kept. A set may hold two pieces of the same
     * nominal, told apart by their mark (2 g and 2 g*).
     *
     * @param  array<string, mixed>  $standard
     * @return array{correction: float, uncertainty: float, drift: float}|null
     */
    public static function lookup(array $standard, float $nominal, ?string $mark = null): ?array
    {
        $values = array_values(array_filter(array_map(fn (array $row): array => [
            'nominal' => self::number($row['nominal'] ?? null), 'value' => self::number($row['value'] ?? null),
            'uncertainty' => self::number($row['uncertainty'] ?? null) ?? 0.0, 'drift' => abs(self::number($row['drift'] ?? null) ?? 0.0), 'mark' => (string) ($row['mark'] ?? ''),
        ], $standard['values'] ?? []), fn (array $row): bool => $row['nominal'] !== null && $row['value'] !== null));
        usort($values, fn (array $a, array $b): int => $a['nominal'] <=> $b['nominal']);

        $exact = array_values(array_filter($values, fn (array $row): bool => abs($row['nominal'] - $nominal) <= 1e-9 * max(1.0, abs($nominal))));
        $row = array_values(array_filter($exact, fn (array $row): bool => $row['mark'] === (string) $mark))[0] ?? $exact[0] ?? null;
        if ($row !== null) {
            return ['correction' => $row['value'] - $row['nominal'], 'uncertainty' => $row['uncertainty'], 'drift' => $row['drift']];
        }
        if (($standard['kind'] ?? null) !== 'scale') {
            return null;
        }
        for ($index = 1; $index < count($values); $index++) {
            [$low, $high] = [$values[$index - 1], $values[$index]];
            if ($nominal > $low['nominal'] && $nominal < $high['nominal']) {
                $part = ($nominal - $low['nominal']) / ($high['nominal'] - $low['nominal']);
                $corrections = [$low['value'] - $low['nominal'], $high['value'] - $high['nominal']];

                return [
                    'correction' => $corrections[0] + $part * ($corrections[1] - $corrections[0]),
                    'uncertainty' => max($low['uncertainty'], $high['uncertainty']), 'drift' => max($low['drift'], $high['drift']),
                ];
            }
        }

        return null;
    }

    /** t for 95,45 %; infinite degrees of freedom give 2. */
    public static function coverageFactor(?float $degreesOfFreedom): float
    {
        if ($degreesOfFreedom === null) {
            return 2.0;
        }
        $factor = self::COVERAGE[1];
        foreach (self::COVERAGE as $degrees => $value) {
            if ($degrees <= $degreesOfFreedom + 1e-9) {
                $factor = $value;
            }
        }

        return $degreesOfFreedom > 1000 ? 2.0 : $factor;
    }

    /** Decimal places that leave an uncertainty with two significant figures. */
    public static function decimals(float $uncertainty): int
    {
        if ($uncertainty <= 0) {
            return 3;
        }
        $decimals = 1 - (int) floor(log10($uncertainty) + 1e-12);
        $rounded = round($uncertainty, $decimals);

        return 1 - (int) floor(log10($rounded) + 1e-12);
    }

    /** @param array<string, mixed>|null $tolerance */
    public static function tolerance(?array $tolerance, float $value, ?float $rangeMin, ?float $rangeMax): ?float
    {
        $absolute = self::number($tolerance['absolute'] ?? null);
        $reading = self::number($tolerance['percent_reading'] ?? null);
        $span = self::number($tolerance['percent_span'] ?? null);
        if ($absolute === null && $reading === null && $span === null) {
            return null;
        }
        $width = $rangeMax === null ? 0.0 : $rangeMax - ($rangeMin ?? 0.0);

        return ($absolute ?? 0.0) + ($reading ?? 0.0) / 100 * abs($value) + ($span ?? 0.0) / 100 * $width;
    }

    /** @return 'pass'|'conditional_pass'|'conditional_fail'|'fail'|null */
    public static function conformity(string $rule, float $error, float $uncertainty, ?float $tolerance): ?string
    {
        if ($tolerance === null || $rule === 'none') {
            return null;
        }
        $error = abs($error);
        $margin = 1e-9 * max(1.0, $tolerance);

        return match ($rule) {
            'guard' => $error + $uncertainty <= $tolerance + $margin ? 'pass' : 'fail',
            'guard_conditional' => match (true) {
                $error + $uncertainty <= $tolerance + $margin => 'pass',
                $error <= $tolerance + $margin => 'conditional_pass',
                $error - $uncertainty <= $tolerance + $margin => 'conditional_fail',
                default => 'fail',
            },
            default => $error <= $tolerance + $margin ? 'pass' : 'fail',
        };
    }

    public static function number(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = str_replace([' ', ','], ['', '.'], trim($value));
        }

        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /** @param list<float> $values */
    public static function deviation(array $values): ?float
    {
        $count = count($values);
        if ($count < 2) {
            return null;
        }
        $mean = array_sum($values) / $count;

        return sqrt(array_sum(array_map(fn (float $value): float => ($value - $mean) ** 2, $values)) / ($count - 1));
    }

    /**
     * @param  array<string, mixed>  $checks
     * @return array<string, array<string, mixed>>
     */
    private static function checks(array $checks): array
    {
        $result = [];

        $repeatability = self::numbers($checks['repeatability']['readings'] ?? []);
        if (count($repeatability) > 1) {
            $result['repeatability'] = [
                'load' => self::number($checks['repeatability']['load'] ?? null), 'count' => count($repeatability),
                'deviation' => self::deviation($repeatability), 'range' => max($repeatability) - min($repeatability),
            ];
        }

        // The first position is the centre; the others are compared with it.
        $positions = array_map(self::number(...), array_values($checks['eccentricity']['readings'] ?? []));
        $load = self::number($checks['eccentricity']['load'] ?? null);
        if (($positions[0] ?? null) !== null && $load && count(array_filter(array_slice($positions, 1), fn (?float $value): bool => $value !== null)) > 0) {
            $differences = array_map(fn (?float $value): ?float => $value === null ? null : $value - $positions[0], $positions);
            $result['eccentricity'] = [
                'load' => $load, 'differences' => $differences,
                'largest' => max(array_map(fn (?float $value): float => abs($value ?? 0.0), $differences)),
            ];
        }

        return $result;
    }

    /**
     * What the readings say before any uncertainty: reference, mean and error.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<string, mixed>  $point
     * @param  array<int|string, array<string, mixed>>  $standards
     * @return array<string, mixed>
     */
    private static function measure(string $model, array $configuration, array $point, array $standards): array
    {
        $factor = self::number($configuration['conversion_factor'] ?? null) ?: 1.0;
        $nominal = self::number($point['nominal'] ?? null);
        $references = array_values($point['references'] ?? []);
        $result = [
            'nominal' => $nominal, 'direction' => $point['direction'] ?? 'up', 'reference' => null, 'mean' => null, 'error' => null,
            'count' => 0, 'deviation' => null, 'standard_uncertainty' => 0.0, 'drift' => 0.0, 'issues' => [],
        ];

        if ($model === self::INDICATION) {
            $reference = self::reference($references, $standards);
            $readings = self::numbers($point['readings'] ?? []);
            $mean = $readings === [] ? null : array_sum($readings) / count($readings);
            $result = [
                ...$result, 'reference' => $reference['value'], 'mean' => $mean, 'count' => count($readings), 'deviation' => self::deviation($readings),
                'error' => $mean === null || $reference['value'] === null ? null : $mean - $reference['value'],
                'standard_uncertainty' => $reference['uncertainty'], 'drift' => $reference['drift'],
            ];
            $issue = $reference['issue'];
        } elseif ($model === self::SUBSTITUTION) {
            $reference = self::reference($references, $standards);
            $issue = $reference['issue'];
            $differences = [];
            foreach (array_values($point['readings'] ?? []) as $index => $reading) {
                $reading = self::number($reading);
                $onStandard = self::number(array_values($point['reference_readings'] ?? [])[$index] ?? null);
                if ($reading !== null && $onStandard !== null) {
                    $differences[] = ($reading - $onStandard) * $factor;
                }
            }
            $value = $differences === [] || $reference['value'] === null ? null : $reference['value'] + array_sum($differences) / count($differences);
            $result = [
                ...$result, 'reference' => $value, 'mean' => $nominal, 'count' => count($differences), 'deviation' => self::deviation($differences),
                'error' => $value === null || $nominal === null ? null : $value - $nominal,
                'standard_uncertainty' => $reference['uncertainty'], 'drift' => $reference['drift'],
            ];
        } else {
            $standardId = $references[0]['standard_id'] ?? null;
            $raw = $model === self::COMPARISON ? ($point['reference_readings'] ?? []) : ($point['readings'] ?? []);
            $issue = null;
            $values = $uncertainties = $drifts = $indications = [];
            foreach (array_values($raw) as $index => $reading) {
                $reading = self::number($reading);
                $indication = $model === self::COMPARISON ? self::number(array_values($point['readings'] ?? [])[$index] ?? null) : 0.0;
                if ($reading === null || $indication === null) {
                    continue;
                }
                $reference = self::reference([['standard_id' => $standardId, 'nominal' => $reading]], $standards);
                $issue ??= $reference['issue'];
                if ($reference['value'] === null) {
                    continue;
                }
                $values[] = $reference['value'] * $factor;
                $indications[] = $indication;
                $uncertainties[] = $reference['uncertainty'] * $factor;
                $drifts[] = $reference['drift'] * $factor;
            }
            if ($standardId === null || ! isset($standards[$standardId])) {
                $issue = 'no_standard';
            }
            if ($values !== []) {
                $differences = array_map(fn (float $value, float $indication): float => $indication - $value, $values, $indications);
                $reference = array_sum($values) / count($values);
                $result = [
                    ...$result, 'reference' => $reference, 'count' => count($values),
                    'mean' => $model === self::COMPARISON ? array_sum($indications) / count($indications) : $nominal,
                    'error' => $model === self::COMPARISON ? array_sum($differences) / count($differences) : ($nominal === null ? null : $reference - $nominal),
                    'deviation' => self::deviation($model === self::COMPARISON ? $differences : $values),
                    'standard_uncertainty' => max($uncertainties), 'drift' => max($drifts),
                ];
            }
        }

        if ($issue !== null) {
            $result['issues'][] = $issue;
        }
        if ($result['count'] > 0 && $result['count'] < (int) ($configuration['repetitions'] ?? 1)) {
            $result['issues'][] = 'few_readings';
        }

        return $result;
    }

    /**
     * Adds the uncertainty budget, the reported figures and the decision to a measured point.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<string, mixed>  $instrument
     * @param  array<string, array<string, mixed>>  $checks
     * @param  array<string, mixed>  $point
     * @return array<string, mixed>
     */
    private static function judge(array $configuration, array $instrument, array $checks, array $point, ?float $hysteresis): array
    {
        $point += ['components' => [], 'combined' => null, 'degrees_of_freedom' => null, 'coverage_factor' => null, 'expanded' => null, 'uncertainty' => null,
            'cmc_applied' => false, 'decimals' => null, 'tolerance' => null, 'conformity' => null];
        if ($point['error'] === null) {
            return $point;
        }

        $size = abs($point['reference'] ?? $point['nominal'] ?? 0.0);
        $components = [];
        foreach ($configuration['components'] ?? [] as $index => $component) {
            [$value, $degrees] = self::contribution($component, $point, $instrument, $checks, $hysteresis, $size);
            $components[] = [
                'key' => $component['key'] ?? $component['source'].'-'.$index, 'label' => $component['label'] ?? $component['source'],
                'source' => $component['source'], 'type' => $component['source'] === 'repeatability' ? 'A' : 'B',
                'uncertainty' => $value, 'degrees_of_freedom' => $degrees,
            ];
            if ($value === null) {
                $point['issues'][] = 'missing_'.$component['source'];
            }
        }

        $variance = array_sum(array_map(fn (array $component): float => ($component['uncertainty'] ?? 0.0) ** 2, $components));
        $combined = sqrt($variance);
        $denominator = array_sum(array_map(fn (array $component): float => $component['degrees_of_freedom'] ? ($component['uncertainty'] ?? 0.0) ** 4 / $component['degrees_of_freedom'] : 0.0, $components));
        $effective = $denominator > 0 ? $combined ** 4 / $denominator : null;
        $factor = self::coverageFactor($effective);
        $expanded = $factor * $combined;
        $capability = self::tolerance($configuration['cmc'] ?? null, $size, null, null) ?? 0.0;
        $reported = max($expanded, $capability);
        $decimals = $reported > 0 ? self::decimals($reported) : 3;
        $uncertainty = round($reported, $decimals);
        $error = round($point['error'], $decimals) + 0.0;
        $tolerance = self::tolerance(self::filled($instrument['tolerance'] ?? null) ?? ($configuration['tolerance'] ?? null), $point['nominal'] ?? $size,
            self::number($instrument['range_min'] ?? null), self::number($instrument['range_max'] ?? null));

        return [
            ...$point,
            'components' => array_map(fn (array $component): array => [...$component, 'share' => $variance > 0 ? ($component['uncertainty'] ?? 0.0) ** 2 / $variance : 0.0], $components),
            'combined' => $combined, 'degrees_of_freedom' => $effective, 'coverage_factor' => $factor, 'expanded' => $expanded,
            'cmc_applied' => $capability > $expanded, 'decimals' => $decimals, 'uncertainty' => $uncertainty, 'reported_error' => $error,
            'tolerance' => $tolerance,
            'conformity' => $reported > 0 ? self::conformity($configuration['decision_rule'] ?? 'none', $error, $uncertainty, $tolerance) : null,
            'issues' => array_values(array_unique($point['issues'])),
        ];
    }

    /**
     * One line of the budget: its standard uncertainty in the unit of the result and its
     * degrees of freedom (null when infinite). A null value means the evidence is missing.
     *
     * @return array{0: ?float, 1: ?int}
     */
    private static function contribution(array $component, array $point, array $instrument, array $checks, ?float $hysteresis, float $size): array
    {
        $sensitivity = self::number($component['sensitivity'] ?? null) ?? 1.0;
        $root = self::DISTRIBUTIONS['rectangular'];

        switch ($component['source']) {
            case 'repeatability':
                $check = $checks['repeatability'] ?? null;
                $candidates = array_values(array_filter([
                    $point['deviation'] === null ? null : [$point['deviation'], $point['count'] - 1],
                    $check === null ? null : [$check['deviation'], $check['count'] - 1],
                ]));
                if ($candidates === []) {
                    return [null, null];
                }
                usort($candidates, fn (array $a, array $b): int => $b[0] <=> $a[0]);

                return [$sensitivity * $candidates[0][0] / sqrt(max(1, $point['count'])), $candidates[0][1]];
            case 'resolution':
                $resolution = self::number($component['value'] ?? null) ?? self::number($instrument['resolution'] ?? null);

                return [$resolution === null ? null : $sensitivity * $resolution / 2 / $root, null];
            case 'standard':
                return [$sensitivity * $point['standard_uncertainty'], null];
            case 'drift':
                return [$sensitivity * $point['drift'] / $root, null];
            case 'eccentricity':
                $check = $checks['eccentricity'] ?? null;

                return [$check === null ? null : $sensitivity * $check['largest'] / (2 * abs($check['load']) * $root) * $size, null];
            case 'hysteresis':
                return [$hysteresis === null ? null : $sensitivity * $hysteresis / 2 / $root, null];
            default:
                $value = self::number($component['value'] ?? null);
                if ($value === null) {
                    return [null, null];
                }
                $divisor = self::DISTRIBUTIONS[$component['distribution'] ?? 'rectangular'] ?? $root;
                $degrees = self::number($component['degrees_of_freedom'] ?? null);

                $scale = ($component['value_unit'] ?? 'absolute') === 'percent' ? $size / 100 : 1.0;

                return [$sensitivity * $value * $scale / $divisor, $degrees ? (int) $degrees : null];
        }
    }

    /** The difference between going up and coming down at the same nominal. @param list<array<string, mixed>> $points */
    private static function hysteresis(array $points, array $point): ?float
    {
        $errors = [];
        foreach ($points as $other) {
            if ($other['nominal'] === $point['nominal'] && $other['error'] !== null) {
                $errors[$other['direction']] = $other['error'];
            }
        }

        return isset($errors['up'], $errors['down']) ? abs($errors['up'] - $errors['down']) : null;
    }

    /** @return list<float> */
    private static function numbers(mixed $values): array
    {
        return array_values(array_filter(array_map(self::number(...), array_values((array) $values)), fn (?float $value): bool => $value !== null));
    }

    /** @param array<string, mixed>|null $parts @return array<string, mixed>|null */
    private static function filled(?array $parts): ?array
    {
        return array_filter($parts ?? [], fn (mixed $value): bool => self::number($value) !== null) ?: null;
    }
}
