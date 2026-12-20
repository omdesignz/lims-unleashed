<?php

namespace App\Support;

use App\Models\ControlChart;

/**
 * What a control chart says about the method, beyond each point: its
 * precision, its bias against a reference value, the measurement uncertainty
 * both lead to, and whether the limits still describe the method.
 *
 * - Within-laboratory reproducibility, u(Rw): the standard deviation of the
 *   control values (mean chart).
 * - Repeatability, s_r = R̄ / 1.128 (range chart of duplicates).
 * - Uncertainty (Nordtest TR 537, one reference material): u(bias) is the
 *   root sum of squares of the bias, its standard error s/√n and the
 *   standard uncertainty of the reference value; U = 2·√(u(Rw)² + u(bias)²).
 * - Review of the limits (Nordtest TR 569): over the last 60 points, more
 *   than six or fewer than two outside the warning limits mean the spread
 *   has changed; a mean more than 0.35·s from the centre line means the
 *   level has.
 */
class ControlChartPerformance
{
    /** Duplicates: mean range as a multiple of the repeatability standard deviation. */
    public const RANGE_TO_DEVIATION = 1.128;

    /** Points in a review of the limits. */
    public const REVIEW_POINTS = 60;

    private const REVIEW_MOST_OUTSIDE = 6;

    private const REVIEW_FEWEST_OUTSIDE = 2;

    private const REVIEW_SHIFT = 0.35;

    /** Fewest points from which a precision is quoted. */
    public const MINIMUM_POINTS = ControlChartEvaluation::MINIMUM_POINTS_FOR_LIMITS;

    /**
     * @param  list<array<string, mixed>>  $points  as `ControlChartDocument::points()` gives them
     * @return array{count: int, minimum: int, precision: ?array<string, mixed>, bias: ?array<string, mixed>, uncertainty: ?array<string, mixed>, review: array<string, mixed>}
     */
    public static function of(ControlChart $chart, array $points): array
    {
        $included = array_values(array_filter($points, fn (array $point): bool => ! $point['excluded']));
        $values = array_map(fn (array $point): float => (float) $point['value'], $included);
        $enough = count($values) >= self::MINIMUM_POINTS;

        $precision = $enough ? ($chart->isRange() ? self::repeatability($included, $values) : self::reproducibility($values)) : null;
        $bias = $enough && ! $chart->isRange() ? self::bias($values, $chart->reference_value, $chart->reference_uncertainty) : null;

        return [
            'count' => count($values),
            'minimum' => self::MINIMUM_POINTS,
            'precision' => $precision,
            'bias' => $bias,
            'uncertainty' => $precision && $bias ? self::uncertainty($precision['standard_deviation'], $bias) : null,
            'review' => self::review($chart, $included, $values),
        ];
    }

    /**
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    private static function reproducibility(array $values): array
    {
        $mean = array_sum($values) / count($values);
        $deviation = self::deviation($values, $mean);

        return ['kind' => 'reproducibility', 'mean' => $mean, 'standard_deviation' => $deviation, 'relative' => self::percent($deviation, $mean), 'count' => count($values)];
    }

    /**
     * @param  list<array<string, mixed>>  $points
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    private static function repeatability(array $points, array $values): array
    {
        $deviation = array_sum($values) / count($values) / self::RANGE_TO_DEVIATION;
        $levels = array_map(fn (array $point): float => ((float) $point['replicate_a'] + (float) $point['replicate_b']) / 2, $points);

        return ['kind' => 'repeatability', 'mean' => array_sum($levels) / count($levels), 'standard_deviation' => $deviation, 'relative' => self::percent($deviation, array_sum($levels) / count($levels)), 'count' => count($values)];
    }

    /**
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private static function bias(array $values, ?float $reference, ?float $expanded): ?array
    {
        if ($reference === null) {
            return null;
        }

        $mean = array_sum($values) / count($values);
        $difference = $mean - $reference;
        $error = self::deviation($values, $mean) / sqrt(count($values));
        $standard = ($expanded ?? 0.0) / 2;

        return [
            'reference' => $reference,
            'difference' => $difference,
            'relative' => self::percent($difference, $reference, signed: true),
            'standard_error' => $error,
            'reference_standard_uncertainty' => $standard,
            'has_reference_uncertainty' => $expanded !== null,
            'standard_uncertainty' => sqrt($difference ** 2 + $error ** 2 + $standard ** 2),
            // Larger than its own uncertainty (k = 2): the method reads high or low.
            'significant' => abs($difference) > 2 * sqrt($error ** 2 + $standard ** 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $bias
     * @return array<string, mixed>
     */
    private static function uncertainty(float $deviation, array $bias): array
    {
        $combined = sqrt($deviation ** 2 + $bias['standard_uncertainty'] ** 2);

        return ['combined' => $combined, 'expanded' => 2 * $combined, 'relative' => self::percent(2 * $combined, $bias['reference'])];
    }

    /**
     * @param  list<array<string, mixed>>  $included
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    private static function review(ControlChart $chart, array $included, array $values): array
    {
        $limits = $chart->limits();
        $review = ['needed' => self::REVIEW_POINTS, 'count' => min(count($values), self::REVIEW_POINTS), 'outside' => null, 'shift' => null, 'findings' => []];

        if ($limits === null || count($values) < self::REVIEW_POINTS) {
            return $review;
        }

        $outside = count(array_filter(array_slice($included, -self::REVIEW_POINTS), fn (array $point): bool => $point['zone'] !== null));
        $review['outside'] = $outside;

        if ($outside > self::REVIEW_MOST_OUTSIDE) {
            $review['findings'][] = 'wider';
        } elseif ($outside < self::REVIEW_FEWEST_OUTSIDE) {
            $review['findings'][] = 'narrower';
        }

        if (! $chart->isRange()) {
            $recent = array_slice($values, -self::REVIEW_POINTS);
            $review['shift'] = (array_sum($recent) / count($recent) - $limits['centre']) / (float) $chart->standard_deviation;

            if (abs($review['shift']) > self::REVIEW_SHIFT) {
                $review['findings'][] = 'shifted';
            }
        }

        return $review;
    }

    /** @param  list<float>  $values */
    private static function deviation(array $values, float $mean): float
    {
        return sqrt(array_sum(array_map(fn (float $value): float => ($value - $mean) ** 2, $values)) / (count($values) - 1));
    }

    private static function percent(float $part, float $whole, bool $signed = false): ?float
    {
        if (abs($whole) < 1e-12) {
            return null;
        }

        $percent = 100 * $part / abs($whole);

        return $signed ? $percent : abs($percent);
    }
}
