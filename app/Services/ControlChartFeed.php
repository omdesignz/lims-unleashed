<?php

namespace App\Services;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\Parameter;
use App\Models\Product;
use App\Models\Result;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Brings the approved results of quality control samples onto their control
 * charts.
 *
 * The chart's laboratory, control material and parameter identify the
 * source. A conflicting unit or lot prevents a reading from being plotted.
 * A mean chart takes each eligible reading. A range chart pairs the first
 * two eligible readings of the same sample.
 *
 * Each point keeps the result it came from, so feeding is idempotent: a
 * result is plotted once, and a point excluded later is not brought back.
 */
class ControlChartFeed
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    /**
     * Feeds every active chart of a laboratory that a control material's
     * results can reach.
     *
     * @return int points created
     */
    public function feedMaterial(int $labId, int $productId): int
    {
        return ControlChart::query()
            ->where('lab_id', $labId)
            ->where('control_product_id', $productId)
            ->where('status', 'active')
            ->whereNotNull('parameter_id')
            ->orderBy('id')->get()
            ->sum(fn (ControlChart $chart): int => $this->feed($chart));
    }

    /**
     * @return int points created
     */
    public function feed(ControlChart $chart): int
    {
        if ($chart->status !== 'active' || ! $chart->parameter_id || ! $chart->control_product_id) {
            return 0;
        }

        return DB::transaction(function () use ($chart): int {
            $chart = ControlChart::query()->where('lab_id', $chart->lab_id)->where('status', 'active')
                ->where('parameter_id', $chart->parameter_id)->where('control_product_id', $chart->control_product_id)
                ->whereIn('parameter_id', Parameter::query()->select('id'))
                ->whereIn('control_product_id', Product::query()->select('id')->where('is_control_material', true))
                ->lockForUpdate()->find($chart->id);
            if (! $chart) {
                return 0;
            }
            $existing = $chart->points()->toBase()->reorder()
                ->where(fn (Builder $sources) => $sources->whereNotNull('control_chart_points.result_id')->orWhereNotNull('control_chart_points.paired_result_id'))
                ->leftJoin('results', 'results.id', '=', DB::raw('coalesce(control_chart_points.result_id, control_chart_points.paired_result_id)'))
                ->get(['control_chart_points.result_id', 'control_chart_points.paired_result_id', 'control_chart_points.sample_entry_id',
                    'results.sample_id', 'results.code_id']);
            $plotted = $existing->flatMap(fn (object $row): array => [$row->result_id, $row->paired_result_id])->filter()->flip();
            $results = $this->approvedResults($chart)->reject(fn (object $result): bool => isset($plotted[$result->id]) || $this->issue($chart, $result) !== null);

            $points = $chart->isRange() ? $this->duplicatePoints($results, $existing) : $this->singlePoints($results);

            if ($points === []) {
                return 0;
            }

            ControlChartSignals::capture($chart);
            foreach ($points as $point) {
                if (! $chart->points()->create($point)->exists) {
                    throw new \LogicException('Não foi possível registar o resultado aprovado na carta.');
                }
            }
            ControlChartSignals::capture($chart->load('points'));

            return count($points);
        }, 3);
    }

    /**
     * Approved results of the chart's parameter on samples of its control
     * material in its laboratory, oldest first.
     *
     * @return Collection<int, object>
     */
    private function approvedResults(ControlChart $chart): Collection
    {
        return $this->approvedQuery((int) $chart->lab_id)
            ->where('results.parameter_id', $chart->parameter_id)
            ->where('collection_product.product_id', $chart->control_product_id)
            ->orderBy('results.approved_date')->orderBy('results.id')->get();
    }

    private function approvedQuery(int $labId): Builder
    {
        return Result::query()
            ->toBase()
            ->join('sample_entries', 'sample_entries.collection_product_id', '=', 'results.collection_id')
            ->join('collection_product', 'collection_product.id', '=', 'results.collection_id')
            ->leftJoin('samples', 'samples.id', '=', 'results.sample_id')
            ->leftJoin('lab_codes', 'lab_codes.id', '=', DB::raw('coalesce(results.code_id, samples.cl_id)'))
            ->whereIn('results.collection_id', $this->ownership->collectionProductsForLaboratory($labId)->select('collection_product.id'))
            ->where(fn (Builder $origin) => $origin->whereNull('results.sample_id')
                ->orWhere(fn (Builder $linked) => $linked->whereNotNull('samples.id')
                    ->whereNull('samples.deleted_at')->whereColumn('samples.cl_id', 'lab_codes.id')))
            ->whereNull('lab_codes.deleted_at')
            ->where(fn (Builder $site) => $site->whereNull('collection_product.warehouse_id')
                ->orWhereColumn('collection_product.warehouse_id', 'sample_entries.warehouse_id'))
            ->where(fn (Builder $query) => $query->whereColumn('lab_codes.collection_id', 'results.collection_id')
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('results.code_id')->whereNull('results.sample_id')))
            ->where(fn (Builder $query) => $query->whereNull('results.product_id')->orWhereColumn('results.product_id', 'collection_product.product_id'))
            ->whereNotNull('results.approved_date')
            ->whereNull('results.deleted_at')
            ->whereNull('sample_entries.deleted_at')
            ->where('sample_entries.status', '!=', 'CANCELADO')
            ->where('sample_entries.lab_id', $labId)
            ->select([
                'results.parameter_id', 'results.sample_id', 'collection_product.product_id',
                'results.id', 'lab_codes.id as code_id', 'results.approved_value', 'results.approved_by_id', 'results.unit_label',
                'sample_entries.client_submitted_info->lot as entry_lot', 'collection_product.lot as material_lot',
                'results.inserted_date', 'results.approved_date', 'results.code_label',
                'sample_entries.id as sample_entry_id', 'sample_entries.code as sample_entry_code', 'lab_codes.code as lab_code',
            ]);
    }

    /** @return array{samples:array<int,list<string>>,points:array<int,string>} */
    public function discrepancies(ControlChart $chart): array
    {
        $issues = ['samples' => [], 'points' => []];
        if (! self::feedsFromResults($chart)) {
            return $issues;
        }

        $results = $this->approvedResults($chart)->keyBy('id');
        foreach ($results as $result) {
            if ($reason = $this->issue($chart, $result)) {
                $issues['samples'][$result->sample_entry_id][$reason] = $reason;
            }
        }
        foreach ($issues['samples'] as $entry => $reasons) {
            $issues['samples'][$entry] = array_values($reasons);
        }
        $issues['points'] = $this->pointIssues($chart, $results);

        return $issues;
    }

    /**
     * Check the plotted sources of a laboratory's charts together.
     *
     * @param  Collection<int,ControlChart>  $charts
     * @return array<int,array<int,string>>
     */
    public function openSourceIssues(int $labId, Collection $charts): array
    {
        $charts = $charts->filter(fn (ControlChart $chart): bool => (int) $chart->lab_id === $labId && self::feedsFromResults($chart));
        $ids = $charts->flatMap(fn (ControlChart $chart): array => $chart->points->where('excluded', false)
            ->flatMap(fn (ControlChartPoint $point): array => [$point->result_id, $point->paired_result_id])->filter()->all())
            ->unique()->values()->all();
        $results = $ids ? $this->approvedQuery($labId)->whereIntegerInRaw('results.id', $ids)->get()->keyBy('id') : collect();

        return $charts->mapWithKeys(fn (ControlChart $chart): array => [$chart->id => $this->pointIssues($chart, $results, true)])->all();
    }

    /**
     * @param  Collection<int,object>  $results
     * @return array<int,string>
     */
    private function pointIssues(ControlChart $chart, Collection $results, bool $includedOnly = false): array
    {
        $issues = [];
        foreach ($chart->points as $point) {
            if (! $point->fromResult() || ($includedOnly && $point->excluded)) {
                continue;
            }

            if ($reason = $this->replicateIssue($chart, $point, $results)) {
                $issues[$point->id] = $reason;
            }
        }

        return $issues;
    }

    /** Recheck just the sources behind the point being reviewed, including excluded points. */
    public function reviewIssue(ControlChart $chart, ControlChartPoint $point): ?string
    {
        if (! $point->fromResult() || ! self::feedsFromResults($chart)) {
            return null;
        }

        $ids = array_filter([$point->result_id, $point->paired_result_id]);
        $results = $ids ? $this->approvedQuery((int) $chart->lab_id)->whereIntegerInRaw('results.id', $ids)->get()->keyBy('id') : collect();

        return $this->replicateIssue($chart, $point, $results);
    }

    /** @param  Collection<int,object>  $results */
    private function replicateIssue(ControlChart $chart, ControlChartPoint $point, Collection $results): ?string
    {
        $sources = $chart->isRange()
            ? [[$point->result_id, $point->replicate_a], [$point->paired_result_id, $point->replicate_b]]
            : [[$point->result_id, $point->value]];
        $sample = null;
        foreach ($sources as [$id, $value]) {
            $result = $results->get($id);
            if ($reason = $this->sourceChange($chart, $point, $result, $value)) {
                return $reason;
            }
            if ($sample && $sample !== $this->sampleKey($result)) {
                return 'As réplicas não têm a mesma amostra de origem.';
            }
            $sample = $this->sampleKey($result);
        }

        return null;
    }

    private function sourceChange(ControlChart $chart, ControlChartPoint $point, ?object $result, ?float $value): ?string
    {
        if (! $result || (int) $result->sample_entry_id !== (int) $point->sample_entry_id
            || (int) $result->parameter_id !== (int) $chart->parameter_id
            || (int) $result->product_id !== (int) $chart->control_product_id) {
            return 'Não foi possível confirmar o resultado aprovado de origem.';
        }
        if ($reason = $this->issue($chart, $result)) {
            return $reason;
        }

        return round($this->number($result->approved_value), 8) === $value ? null : 'O valor aprovado mudou depois do registo.';
    }

    private function issue(ControlChart $chart, object $result): ?string
    {
        if ($this->number($result->approved_value) === null) {
            return 'Sem valor numérico utilizável.';
        }
        if (filled($result->unit_label)) {
            if (blank($chart->unit)) {
                return 'Falta definir a unidade da carta.';
            }
            $unit = static fn (string $value): string => str_replace('μ', 'µ', trim($value));
            if ($unit($result->unit_label) !== $unit($chart->unit)) {
                return 'Unidade diferente da carta.';
            }
        }

        foreach ([$result->entry_lot, $result->material_lot] as $lot) {
            if (filled($chart->material_lot) && filled($lot) && trim($chart->material_lot) !== trim($lot)) {
                return 'Lote diferente do indicado na carta.';
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, object>  $results
     * @return list<array<string, mixed>>
     */
    private function singlePoints(Collection $results): array
    {
        return $results->map(fn (object $result): array => [
            ...$this->provenance($result),
            'value' => $this->number($result->approved_value),
            'result_id' => $result->id,
        ])->values()->all();
    }

    /** Legacy results may have only the original laboratory code. */
    private function sampleKey(object $result): string
    {
        return $result->sample_entry_id.':'.($result->sample_id ? 'sample-'.$result->sample_id : 'code-'.$result->code_id);
    }

    /**
     * The first two approved results of each sample, as duplicates.
     *
     * @param  Collection<int, object>  $results
     * @param  Collection<int, object>  $existing
     * @return list<array<string, mixed>>
     */
    private function duplicatePoints(Collection $results, Collection $existing): array
    {
        $paired = $existing->map($this->sampleKey(...))->flip();

        return $results
            ->reject(fn (object $result): bool => isset($paired[$this->sampleKey($result)]))
            ->groupBy($this->sampleKey(...))
            ->filter(fn (Collection $pair): bool => $pair->count() >= 2)
            ->map(function (Collection $pair): array {
                [$first, $second] = [$pair->get(0), $pair->get(1)];
                $a = $this->number($first->approved_value);
                $b = $this->number($second->approved_value);

                return [
                    ...$this->provenance($second),
                    'value' => abs($a - $b),
                    'replicate_a' => $a,
                    'replicate_b' => $b,
                    'result_id' => $first->id,
                    'paired_result_id' => $second->id,
                ];
            })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function provenance(object $result): array
    {
        $code = $result->lab_code ?: $result->code_label ?: $result->sample_entry_code;

        return [
            'measured_at' => $result->inserted_date ?? $result->approved_date,
            'run_reference' => $code,
            'notes' => 'Resultado aprovado da amostra de controlo '.($result->sample_entry_code ?: $code).'.',
            'recorded_by_id' => $result->approved_by_id,
            'sample_entry_id' => $result->sample_entry_id,
        ];
    }

    private function number(mixed $value): ?float
    {
        $text = str_replace([' ', "\u{00A0}"], '', trim((string) $value));

        if (str_contains($text, ',') && ! str_contains($text, '.')) {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) && abs((float) $text) <= 1e9 ? (float) $text : null;
    }

    /** Whether approved results reach the chart on their own. */
    public static function feedsFromResults(ControlChart $chart): bool
    {
        return $chart->parameter_id !== null && $chart->control_product_id !== null;
    }
}
