<?php

namespace App\Services;

use App\Models\ControlChart;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Support\ControlChartPerformance;
use App\Support\UncertaintyBudgetCalculation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class UncertaintyControls
{
    private const DERIVED = ['input_unit', 'source_type', 'parameter_id', 'inventory_item_id', 'replicates', 'readings_per_result', 'distribution', 'coverage_factor', 'value', 'is_relative', 'degrees_of_freedom', 'evidence'];

    public function __construct(private readonly MethodValidationControls $controls, private readonly ControlChartFeed $feed) {}

    public static function chartsReadable(User $actor): bool
    {
        return $actor->hasRole('admin') || $actor->can('view_control_charts');
    }

    /** @param array<string,mixed> $record */
    private static function eligible(array $record): bool
    {
        return $record['importable'] && count($record['results']) === 1 && $record['results'][0]['matches'] && abs($record['results'][0]['number']) <= 1e9;
    }

    /** @return Collection<int,array<string,mixed>> */
    public function choices(UncertaintyBudget $budget, User $actor, string $search, ?int $entry): Collection
    {
        $choices = $this->controls->choices($budget, $actor, $search, $entry);
        if (! $entry) {
            return $choices;
        }

        return $choices->map(fn (array $record): array => [
            ...Arr::only($record, ['id', 'code', 'name', 'date', 'revision', 'decision']),
            'eligible' => self::eligible($record),
            'number' => self::eligible($record) ? $record['results'][0]['number'] : null,
            'group' => $record['results'][0]['group'] ?? null,
        ]);
    }

    /**
     * Resolve a selected series from released records. Keep only the identities and versions
     * in the budget. The original measurements remain in the restricted control dossiers.
     *
     * @param  list<array{id:int,revision:string}>  $links
     * @return array<string,mixed>|null
     */
    private function series(UncertaintyBudget $budget, array $links, bool $lock): ?array
    {
        $readings = [];
        $entries = [];
        $group = null;
        $results = [];
        $dates = [];
        foreach (collect($links)->sortBy('id') as $link) {
            $record = $this->controls->snapshot($budget, (int) $link['id'], $lock);
            if (! $record || ! self::eligible($record) || ! hash_equals($record['revision'], $link['revision'])) {
                return null;
            }
            $row = $record['results'][0];
            $group ??= $row['group'];
            if ($row['group'] !== $group || in_array($row['id'], $results, true)) {
                return null;
            }
            $readings[] = $row['number'];
            $dates[] = $record['date'];
            $entries[] = Arr::only($record, ['id', 'revision']);
            $results[] = $row['id'];
        }
        if (count($readings) < 2) {
            return null;
        }
        $estimate = UncertaintyBudgetCalculation::replicates($readings);

        return [
            'kind' => 'series', 'component' => 'precision', 'entries' => $entries, 'results' => $results, 'count' => count($entries),
            'first' => min($dates), 'last' => max($dates), 'parameter_id' => $budget->parameter_id, 'unit' => $budget->unit,
            'signature' => MethodValidationEvidence::signature([$entries, $results, $readings, $group]),
            'value' => $estimate['standard'], 'degrees' => $estimate['degrees'], 'evidence' => count($entries).' fichas de controlo interno',
        ];
    }

    /** @return Builder<ControlChart> */
    private function charts(UncertaintyBudget $budget, bool $lock): Builder
    {
        return ControlChart::where('lab_id', $budget->lab_id)->where('parameter_id', $budget->parameter_id)
            ->where('status', 'active')->with(['points' => fn ($points) => $points->when($lock, fn ($q) => $q->lockForUpdate())])
            ->orderBy('id')->when($lock, fn (Builder $q) => $q->lockForUpdate());
    }

    /** @return Collection<int,array<string,mixed>> */
    public function suggestions(UncertaintyBudget $budget, User $reader): Collection
    {
        $charts = $this->charts($budget, false)->get();
        $issues = $this->feed->openSourceIssues($budget->lab_id, $charts);

        return $charts->map(function (ControlChart $chart) use ($budget, $issues, $reader): array {
            $row = $this->assessChart($chart, $budget, $issues[$chart->id] ?? [], null, false);

            return [...$row, 'chart' => $chart, 'readable' => self::chartsReadable($reader)];
        })->filter(fn (array $row): bool => $row['performance']['precision'] !== null);
    }

    /**
     * Freeze the set of points using the last point id, including late entries dated earlier.
     * Later valid readings do not rewrite that set. An open signal still requires review.
     *
     * @param  array<int,string>  $issues
     * @return array<string,mixed>
     */
    private function assessChart(ControlChart $chart, UncertaintyBudget $budget, array $issues, ?int $through, bool $lock): array
    {
        $signals = collect(ControlChartSignals::evaluate($chart));
        $points = $chart->points->keyBy('id');
        $through ??= (int) $points->keys()->max();
        $included = $signals->where('excluded', false)->where('id', '<=', $through)
            ->map(fn (array $signal): array => [...$signal, ...$points[$signal['id']]->only(['replicate_a', 'replicate_b'])])->values();
        $performance = ControlChartPerformance::of($chart, $included->all());
        $problem = match (true) {
            ! MethodValidationEvidence::sameUnit($budget->unit, $chart->unit) => 'A unidade da carta difere da unidade do orçamento.',
            ! self::compatible($budget->method, $chart->method), ! self::compatible($budget->matrix, $chart->matrix) => 'Confira o método e a matriz da carta.',
            $signals->contains('needs_action', true), (bool) $issues => 'A carta tem um desvio ou uma origem por rever.',
            ! $performance['precision'] => 'A carta já não tem pontos suficientes.',
            default => null,
        };
        $entries = [];
        $results = [];
        $values = [];
        foreach ($included as $signal) {
            $point = $points[$signal['id']];
            $values[] = $point->only(['id', 'value', 'replicate_a', 'replicate_b', 'result_id', 'paired_result_id', 'sample_entry_id', 'measured_at', 'run_reference']);
            if ($point->fromResult()) {
                $results = [...$results, ...array_filter([$point->result_id, $point->paired_result_id])];
                if (! $problem && ! isset($entries[$point->sample_entry_id])) {
                    $record = $this->controls->snapshot($budget, (int) $point->sample_entry_id, $lock);
                    if (! $record || ! $record['importable']) {
                        $problem = 'A carta inclui um controlo sem decisão válida.';
                    } else {
                        $entries[$point->sample_entry_id] = Arr::only($record, ['id', 'revision']);
                    }
                }
            }
        }
        $signature = MethodValidationEvidence::signature([
            $chart->only(['id', 'parameter_id', 'control_product_id', 'unit', 'method', 'matrix', 'chart_type', 'material_lot', 'control_material',
                'centre_line', 'standard_deviation', 'reference_value', 'reference_uncertainty']),
            $values, $entries,
        ]);

        return [
            'performance' => $performance, 'problem' => $problem, 'signature' => $signature,
            'snapshot' => [
                'kind' => 'chart', 'chart' => $chart->id, 'through' => $through, 'entries' => array_values($entries),
                'results' => $results, 'signature' => $signature, 'count' => $included->count(),
                'first' => $included->first()['measured_at_iso'] ?? null, 'last' => $included->last()['measured_at_iso'] ?? null,
                'parameter_id' => $budget->parameter_id, 'unit' => $budget->unit,
            ],
        ];
    }

    private static function compatible(?string $scope, ?string $evidence): bool
    {
        return blank($scope) || blank($evidence) || Str::lower(Str::squish($scope)) === Str::lower(Str::squish($evidence));
    }

    /** @param array<string,mixed> $record
     * @return array<string,mixed>|null */
    private function resolve(UncertaintyBudget $budget, array $record, bool $lock): ?array
    {
        if (! $budget->parameter_id || blank($budget->unit)) {
            return null;
        }
        if ($record['kind'] === 'series') {
            return $this->series($budget, $record['entries'], $lock);
        }
        $chart = $this->charts($budget, $lock)->find($record['chart']);
        if (! $chart) {
            return null;
        }
        $issues = $this->feed->openSourceIssues($budget->lab_id, collect([$chart]));
        $row = $this->assessChart($chart, $budget, $issues[$chart->id] ?? [], $record['through'] ?? null, $lock);
        if ($row['problem'] || ! hash_equals($row['signature'], $record['signature'])) {
            return null;
        }
        $bias = $record['component'] === 'bias';
        $statistic = $row['performance'][$record['component']];
        if (! $statistic) {
            return null;
        }

        return [
            ...$row['snapshot'], 'component' => $record['component'],
            'value' => $bias ? $statistic['standard_uncertainty'] : $statistic['standard_deviation'],
            'degrees' => $bias ? null : $statistic['count'] - 1,
            'evidence' => 'Carta #'.$chart->id.' · '.($bias ? 'viés' : 'precisão').' · '.$row['snapshot']['count'].' pontos',
        ];
    }

    /** @param array<string,mixed> $values */
    public function sync(UncertaintySource $source, User $actor, array $values, ?UncertaintyBudget $budget): void
    {
        $series = $values['controls'] ?? null;
        $chart = $values['chart_id'] ?? null;
        if (! $series && ! $chart && ! $source->control_key) {
            return;
        }
        if ($source->exists && $source->isDirty(self::DERIVED)) {
            throw ValidationException::withMessages(['control' => 'O valor provém do controlo interno. Desactive a fonte para a substituir.']);
        }
        if ($source->exists && (! $source->is_active || ! $source->isDirty(['budget_id', 'is_active']))) {
            return;
        }
        $record = $source->control_snapshot ?? ($chart ? [
            'kind' => 'chart', 'chart' => (int) $chart, 'component' => $values['chart_component'], 'signature' => $values['chart_revision'],
        ] : ['kind' => 'series', 'entries' => $series]);
        abort_unless(self::readable($record, $actor), 403);
        if (! $budget || ! ($current = $this->resolve($budget, $record, true))
            || ($source->exists && $current != $record)) {
            throw ValidationException::withMessages(['control' => 'O controlo mudou ou é incompatível. Confira a decisão, o produto, o lote, o método, a matriz, o parâmetro e a unidade.']);
        }
        $key = $current['kind'] === 'chart'
            ? ($current['component'] === 'bias' ? 'chart-bias-' : 'chart-').$current['chart']
            : 'series-'.hash('sha256', implode(',', $current['results']));
        $siblings = $budget->sources()->where('is_active', true)->whereNotNull('control_key')->where('id', '!=', $source->id ?? 0)->get();
        foreach ($siblings as $other) {
            if ($other->control_key === $key || ($other->control_snapshot['component'] === $current['component']
                && array_intersect($other->control_snapshot['results'], $current['results']))) {
                throw ValidationException::withMessages(['control' => 'Este orçamento já usa a mesma contribuição de controlo interno.']);
            }
        }
        $value = round($current['value'], 12);
        if ($value > 1e9 || ($value == 0 && $current['value'] > 0) || $current['degrees'] > 1000000) {
            throw ValidationException::withMessages(['control' => 'A contribuição não cabe na precisão do orçamento. Confira a escala.']);
        }

        $source->forceFill([
            'control_key' => $key, 'control_snapshot' => $current,
            'input_unit' => $current['unit'], 'output_unit' => $budget->unit,
            'parameter_id' => $budget->parameter_id, 'source_type' => $current['component'] === 'bias' ? 'reference_material' : 'method',
            'inventory_item_id' => null, 'value' => $value, 'is_relative' => false, 'distribution' => 'standard',
            'coverage_factor' => null, 'degrees_of_freedom' => $current['degrees'], 'replicates' => null,
            'readings_per_result' => null, 'evidence' => $current['evidence'],
        ]);
    }

    /** @param array<string,mixed> $record */
    public static function readable(array $record, User $actor): bool
    {
        return $record['kind'] === 'chart' ? self::chartsReadable($actor) : MethodValidationControls::readable($actor);
    }

    /** @return array<int,array<string,mixed>> */
    public static function snapshots(UncertaintyBudget $budget): array
    {
        return $budget->sources->where('is_active', true)->whereNotNull('control_key')->pluck('control_snapshot', 'id')->all();
    }

    /** @param array<int,array<string,mixed>> $snapshots
     * @return list<int> */
    public function changed(UncertaintyBudget $budget, array $snapshots, bool $lock = false): array
    {
        $issues = [];
        foreach ($snapshots as $source => $snapshot) {
            if (! $snapshot || $this->resolve($budget, $snapshot, $lock) != $snapshot) {
                $issues[] = (int) $source;
            }
        }

        return $issues;
    }

    /** @return array<string,mixed>|null */
    public static function card(UncertaintySource $source, User $reader): ?array
    {
        $record = $source->control_snapshot;
        if (! $record || ! self::readable($record, $reader)) {
            return null;
        }

        return [
            ...Arr::only($record, ['kind', 'first', 'last', 'count']),
            'chart_url' => isset($record['chart']) ? route('control-charts.show', $record['chart']) : null,
            'entries' => MethodValidationControls::readable($reader) ? array_map(fn (array $entry): array => [
                'id' => $entry['id'], 'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry['id']]),
            ], $record['entries']) : [],
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function related(User $reader, int $lab, int $id, bool $chart = false): array
    {
        if (! $reader->canAny(UncertaintyBudget::READ) || (! $chart && ! MethodValidationControls::readable($reader))) {
            return [];
        }
        $needle = $chart ? ['chart' => $id] : ['entries' => [['id' => $id]]];
        $links = UncertaintySource::where('lab_id', $lab)->where('is_active', true)->whereNotNull('control_snapshot')
            ->whereJsonContains('control_snapshot', $needle)->select('budget_id');

        return UncertaintyBudget::where('lab_id', $lab)
            ->where(fn (Builder $query) => $query->whereIn('id', $links)
                ->orWhere(fn (Builder $released) => $released->whereNull('withdrawal')
                    ->whereRaw("EXISTS (SELECT 1 FROM jsonb_path_query(approval, '$.controls.*') AS item WHERE item @> ?::jsonb)",
                        [json_encode($needle, JSON_THROW_ON_ERROR)])))
            ->orderBy('title')->get(['id', 'title'])
            ->map(fn (UncertaintyBudget $budget): array => [
                'reference' => $budget->reference(), 'title' => $budget->title, 'url' => route('uncertainty-budgets.show', $budget),
            ])->all();
    }
}
