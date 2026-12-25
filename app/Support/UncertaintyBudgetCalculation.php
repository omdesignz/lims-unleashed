<?php

namespace App\Support;

/**
 * The combined and expanded uncertainty of a budget (JCGM 100 "GUM", 4 to 6).
 *
 * Each source gives a standard uncertainty: its value divided by what its distribution asks
 * for. The contribution |c|·u is in the unit of the result when the budget has a level, or
 * when every source is absolute; with no level and every source relative, the whole budget is
 * worked out in percent. Contributions add in quadrature, the effective degrees of freedom
 * (Welch-Satterthwaite) choose k for 95,45 %, and U = k·u.
 *
 * `resources/js/Support/uncertainty.mjs` makes the same calculation while the person types;
 * `tests/Frontend/uncertainty-budget-cases.json` holds the cases both must solve.
 */
final class UncertaintyBudgetCalculation
{
    public const DISTRIBUTIONS = [
        'standard' => 'Desvio-padrão (k = 1)',
        'normal' => 'Normal, incerteza expandida',
        'rectangular' => 'Rectangular (÷ √3)',
        'triangular' => 'Triangular (÷ √6)',
        'ushaped' => 'Em U (÷ √2)',
    ];

    /**
     * @param  array{unit?: ?string, level?: mixed, expression?: ?string, target_uncertainty?: mixed, fixed_factor?: mixed}  $budget
     * @param  list<array<string, mixed>>  $sources
     * @return array{basis: string, components: list<array{id: mixed, standard: ?float, input_standard: ?float, divisor: float, coefficient: float, contribution: ?float, share: ?float, issue: ?string}>, combined: ?float, degrees_of_freedom: ?float, coverage_factor: ?float, automatic_factor: ?float, absolute: ?float, relative: ?float, reported: ?float, meets_target: ?bool, missing: int}
     */
    public static function evaluate(array $budget, array $sources): array
    {
        $level = abs(self::number($budget['level'] ?? null) ?? 0.0);
        $figures = array_map(fn (array $source): array => self::standard($source, $budget['unit'] ?? null), $sources);
        $valued = array_filter($figures, fn (array $figure): bool => $figure['standard'] !== null);
        $percent = $level === 0.0 && $valued !== [] && array_filter($valued, fn (array $figure): bool => ! $figure['relative']) === [];

        $square = 0.0;
        $spread = 0.0;
        foreach ($figures as $index => $figure) {
            $contribution = $figure['standard'];
            if ($contribution !== null && $figure['relative'] && ! $percent) {
                $contribution = $level === 0.0 ? null : $contribution / 100 * $level;
            }
            $figures[$index]['contribution'] = $contribution;
            $figures[$index]['issue'] = $figure['unit_changed'] ? 'unit_changed'
                : ($figure['standard'] === null ? 'no_value' : ($contribution === null ? 'needs_level' : null));
            $square += ($contribution ?? 0.0) ** 2;
            if ($contribution !== null && $figure['degrees'] !== null) {
                $spread += $contribution ** 4 / $figure['degrees'];
            }
        }

        $known = array_filter($figures, fn (array $figure): bool => $figure['contribution'] !== null) !== [];
        $combined = $known ? sqrt($square) : null;
        $degrees = $known && $spread > 0 ? $square ** 2 / $spread : null;
        $automatic = $known ? CalibrationEngine::coverageFactor($degrees) : null;
        $factor = $known ? (self::number($budget['fixed_factor'] ?? null) ?? $automatic) : null;
        $expanded = $known ? $factor * $combined : null;
        $absolute = $percent ? null : $expanded;
        $relative = $percent ? $expanded : ($expanded !== null && $level > 0 ? $expanded / $level * 100 : null);
        $reported = ($budget['expression'] ?? 'absolute') === 'relative' ? $relative : $absolute;
        $target = self::number($budget['target_uncertainty'] ?? null);

        return [
            'basis' => $percent ? 'relative' : 'absolute',
            'components' => array_map(fn (array $figure): array => [
                'id' => $figure['id'], 'standard' => $figure['standard'], 'input_standard' => $figure['input_standard'],
                'divisor' => $figure['divisor'], 'coefficient' => $figure['coefficient'], 'contribution' => $figure['contribution'],
                'share' => $figure['contribution'] === null || $square <= 0.0 ? null : $figure['contribution'] ** 2 / $square,
                'issue' => $figure['issue'],
            ], $figures),
            'combined' => $combined,
            'degrees_of_freedom' => $degrees,
            'coverage_factor' => $factor,
            'automatic_factor' => $automatic,
            'absolute' => $absolute,
            'relative' => $relative,
            'reported' => $reported,
            // Judged on the figure the laboratory writes down, not on digits nobody sees.
            'meets_target' => $reported === null || $target === null ? null : round($reported, CalibrationEngine::decimals($reported)) <= $target * (1 + 1e-9),
            'missing' => count(array_filter($figures, fn (array $figure): bool => $figure['issue'] !== null)),
        ];
    }

    /**
     * The standard uncertainty of a source, its sensitivity included, in its own unit or in percent.
     *
     * @param  array<string, mixed>  $source
     * @return array{id: mixed, standard: ?float, input_standard: ?float, divisor: float, coefficient: float, relative: bool, degrees: ?float, unit_changed:bool}
     */
    private static function standard(array $source, ?string $unit): array
    {
        $value = self::number($source['value'] ?? null);
        $distribution = $source['distribution'] ?? 'standard';
        $factor = self::number($source['coverage_factor'] ?? null);
        $divisor = $distribution === 'normal' && $factor !== null && $factor > 0 ? $factor : (CalibrationEngine::DISTRIBUTIONS[$distribution] ?? 1.0);
        $degrees = self::number($source['degrees_of_freedom'] ?? null);
        $input = $value === null ? null : abs($value) / $divisor;
        $unitChanged = ! ($source['is_relative'] ?? false)
            && ((isset($source['output_unit']) && ! self::sameUnit($source['output_unit'], $unit))
                || (isset($source['input_unit']) && ! self::sameUnit($source['input_unit'], $unit) && ! isset($source['sensitivity'])));
        $coefficient = self::number($source['sensitivity'] ?? null) ?? 1.0;

        return [
            'id' => $source['id'] ?? null,
            'divisor' => $divisor, 'coefficient' => $coefficient, 'input_standard' => $input,
            'unit_changed' => $unitChanged,
            'standard' => $unitChanged || $input === null ? null : $input * abs($coefficient),
            'relative' => (bool) ($source['is_relative'] ?? false),
            'degrees' => $degrees !== null && $degrees > 0 ? $degrees : null,
        ];
    }

    /** Unit symbols are case-sensitive. Only the two Unicode forms of micro are interchangeable. */
    public static function sameUnit(?string $first, ?string $second): bool
    {
        $unit = fn (?string $value): string => str_replace('μ', 'µ', trim((string) $value));

        return filled($first) && $unit($first) === $unit($second);
    }

    /** Type A estimate for a result that averages a specified number of readings.
     * @param  list<int|float|string>  $readings
     * @return array{count:int,mean:float,deviation:float,standard:float,degrees:int}
     */
    public static function replicates(array $readings, int $averaged = 1): array
    {
        $count = count($readings);
        if ($count < 2 || $count > 200 || $averaged < 1 || $averaged > 200) {
            throw new \InvalidArgumentException('Invalid observation or averaging count.');
        }
        $origin = (float) $readings[0];
        $offsets = array_map(fn (int|float|string $value): float => (float) $value - $origin, $readings);
        $mean = array_sum($offsets) / $count;
        $deviation = sqrt(array_sum(array_map(fn (float $offset): float => ($offset - $mean) ** 2, $offsets)) / ($count - 1));

        return [
            'count' => $count, 'mean' => $origin + $mean, 'deviation' => $deviation,
            'standard' => $deviation / sqrt($averaged), 'degrees' => $count - 1,
        ];
    }

    /** A figure the way the laboratory writes it: two significant digits for an uncertainty. */
    public static function figure(?float $value): string
    {
        if ($value === null) {
            return ControlledDocument::NOT_RECORDED;
        }

        return number_format(round($value, CalibrationEngine::decimals($value)), max(0, CalibrationEngine::decimals($value)), ',', ' ');
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
