<?php

namespace App\Support;

use App\Models\QualityCertificate;
use App\Models\Result;
use Illuminate\Support\Collection;

/**
 * What the same customer's same product gave before, parameter by parameter, so that the person
 * who signs notices a decimal point out of place. It points at a value; it never judges it.
 */
final class ResultHistory
{
    /** With fewer values than this there is no telling what is usual. */
    private const ENOUGH = 5;

    private const CERTIFICATES = 24;

    private const SHOWN = 12;

    /**
     * @param  Collection<int, Result>  $results
     * @return array<int, array{previous: list<array{value: string, number: ?float, at: ?string, code: string}>, usual: ?array{low: float, high: float}, unusual: bool}>
     */
    public function of(QualityCertificate $certificate, Collection $results): array
    {
        $product = $certificate->product_id ?: $certificate->collection?->product_id;
        if (! $certificate->customer_id || ! $product || $results->isEmpty()) {
            return [];
        }
        $earlier = QualityCertificate::query()->released()->whereKeyNot($certificate->getKey())
            ->where('customer_id', $certificate->customer_id)->where('product_id', $product)
            ->where('validated_at', '<', $certificate->validated_at ?? now())
            ->latest('validated_at')->limit(self::CERTIFICATES)->get(['id', 'code', 'cl_id', 'validated_at'])->keyBy('cl_id');
        if ($earlier->isEmpty()) {
            return [];
        }
        $before = Result::query()->whereIn('code_id', $earlier->keys())->whereIn('parameter_id', $results->pluck('parameter_id')->filter()->unique())
            ->whereNotNull('approved_value')->get(['id', 'code_id', 'parameter_id', 'approved_value', 'unit_label'])
            ->sortBy(fn (Result $result): string => $earlier[$result->code_id]->validated_at->toIso8601String())
            ->groupBy('parameter_id');

        return $results->mapWithKeys(function (Result $result) use ($before, $earlier): array {
            $same = ($before[$result->parameter_id] ?? collect())->where('unit_label', $result->unit_label)->take(-self::SHOWN)->values();
            $previous = $same->map(fn (Result $one): array => [
                'value' => (string) $one->approved_value, 'number' => $this->number($one->approved_value),
                'at' => $earlier[$one->code_id]->validated_at->toDateString(), 'code' => (string) $earlier[$one->code_id]->code,
            ])->all();
            $usual = $this->usual(array_values(array_filter(array_column($previous, 'number'), fn (?float $number): bool => $number !== null)));
            $value = $this->number($result->approved_value ?? $result->verified_value ?? $result->inserted_value);

            return [$result->id => [
                'previous' => $previous, 'usual' => $usual,
                'unusual' => $usual !== null && $value !== null && ($value < $usual['low'] || $value > $usual['high']),
            ]];
        })->all();
    }

    /**
     * Three robust standard deviations around the median: one odd value among the earlier ones
     * does not stretch the range it is compared with.
     *
     * @param  list<float>  $values
     * @return array{low: float, high: float}|null
     */
    private function usual(array $values): ?array
    {
        if (count($values) < self::ENOUGH) {
            return null;
        }
        $middle = $this->median($values);
        $spread = 3 * 1.4826 * $this->median(array_map(fn (float $value): float => abs($value - $middle), $values));
        [$low, $high] = $spread > 0 ? [$middle - $spread, $middle + $spread] : [min($values), max($values)];

        return ['low' => min($values) >= 0 ? max(0.0, $low) : $low, 'high' => $high];
    }

    /** @param  list<float>  $values */
    private function median(array $values): float
    {
        sort($values);
        $half = intdiv(count($values), 2);

        return count($values) % 2 ? $values[$half] : ($values[$half - 1] + $values[$half]) / 2;
    }

    /** "<1" says where the method stops, not how much there was: it is shown and not compared. */
    private function number(mixed $value): ?float
    {
        $text = str_replace([' ', "\u{00A0}"], '', trim((string) $value));
        $text = str_contains($text, ',') && ! str_contains($text, '.') ? str_replace(',', '.', $text) : $text;

        return is_numeric($text) && is_finite((float) $text) ? (float) $text : null;
    }
}
