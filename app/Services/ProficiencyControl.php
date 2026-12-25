<?php

namespace App\Services;

use App\Models\ControlChart;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Support\ProficiencyPerformance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What the laboratory's own control says about a parameter: the charts around
 * the round and after a correction, and the results issued in between.
 */
final class ProficiencyControl
{
    /** Points in control after the correction that count as evidence. */
    public const MINIMUM_POINTS = 3;

    /** Days either side of the round's deadline that belong to its measurement. */
    private const WINDOW_DAYS = 30;

    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access, private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** The person behind a change to the plan, a round or its follow-up, as they are allowed now. */
    public function operator(int $user, int $lab): User
    {
        abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
        $actor = $this->access->operator($user, $lab, 'edit_proficiency_tests');
        abort_unless($actor->can('view_proficiency_tests'), 403);

        return $actor;
    }

    /** @return Collection<int, ControlChart> */
    private function charts(int $lab): Collection
    {
        return ControlChart::where('lab_id', $lab)->where('status', 'active')->whereNotNull('parameter_id')->with(['parameter:id,name', 'points'])->orderBy('name')->get();
    }

    private static function matches(ControlChart $chart, string $key): bool
    {
        return ProficiencyPerformance::nameKey($chart->parameter?->name) === $key;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, list<array<string, mixed>>> The active charts of each parameter, read around the round.
     */
    public function around(User $viewer, ProficiencyTest $round, array $keys): array
    {
        if ($keys === [] || ! $viewer->can('view_control_charts')) {
            return [];
        }
        $charts = $this->charts($round->lab_id);
        $middle = $round->deadlineDate();

        return collect($keys)->mapWithKeys(fn (string $key): array => [$key => $charts->filter(fn (ControlChart $chart): bool => self::matches($chart, $key))
            ->map(function (ControlChart $chart) use ($round, $middle, $key): array {
                $signals = collect(ControlChartSignals::evaluate($chart))->where('excluded', false);
                $corrected = $round->findings->firstWhere('name_key', $key)?->corrected_on;

                return [
                    'id' => $chart->id, 'name' => $chart->name, 'matrix' => $chart->matrix, 'url' => route('control-charts.show', $chart),
                    'during' => self::tally($middle ? $signals->whereBetween('measured_at_iso', [
                        $middle->copy()->subDays(self::WINDOW_DAYS)->toDateString(), $middle->copy()->addDays(self::WINDOW_DAYS)->toDateString(),
                    ]) : collect()),
                    'since' => $corrected ? self::tally($signals->where('measured_at_iso', '>=', $corrected->toDateString())) : null,
                ];
            })->values()->all()])->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $signals
     * @return array{count: int, signals: int, clear: bool}
     */
    private static function tally(Collection $signals): array
    {
        $bad = $signals->filter(fn (array $signal): bool => $signal['needs_action'] || $signal['state'] === 'out_of_control')->count();

        return ['count' => $signals->count(), 'signals' => $bad, 'clear' => $bad === 0 && $signals->count() >= self::MINIMUM_POINTS];
    }

    /** @return array{chart_id: int, label: string, points: int} */
    public function confirmed(User $actor, ProficiencyFinding $finding, int $id): array
    {
        abort_unless($actor->can('view_control_charts'), 403);
        $chart = ControlChart::where('lab_id', $finding->lab_id)->where('status', 'active')->with(['parameter:id,name', 'points'])->lockForUpdate()->find($id);
        if (! $chart || ! self::matches($chart, $finding->name_key)) {
            throw ValidationException::withMessages(['evidence_id' => 'Escolha uma carta activa deste parâmetro.']);
        }
        $since = self::tally(collect(ControlChartSignals::evaluate($chart))->where('excluded', false)->where('measured_at_iso', '>=', $finding->corrected_on->toDateString()));
        if (! $since['clear']) {
            throw ValidationException::withMessages(['evidence_id' => 'A carta precisa de '.self::MINIMUM_POINTS.' pontos depois da correcção, todos sob controlo.']);
        }

        return ['chart_id' => $chart->id, 'label' => $chart->name, 'points' => $since['count']];
    }

    /**
     * Since when the method has not been shown to read well, and how many results
     * the laboratory approved meanwhile.
     *
     * @param  list<array<string, mixed>>  $judged
     * @return array{since: ?string, reference: ?string, results: ?int}
     */
    public function exposure(User $viewer, ProficiencyTest $round, string $name, array $judged, ?Carbon $until): array
    {
        $position = array_search($round->id, array_column($judged, 'id'), true);
        $clear = collect($position === false ? $judged : array_slice($judged, 0, $position))->where('outcome', 'satisfactory')->last();
        $since = $clear['date'] ?? null;

        return [
            'since' => $since, 'reference' => $clear['reference'] ?? null,
            'results' => $viewer->can('view_results') ? $this->ownership->resultsForLaboratory($round->lab_id)->whereNotNull('approved_date')
                ->when($since, fn (Builder $query) => $query->where('approved_date', '>', $since.' 23:59:59'))
                ->when($until, fn (Builder $query) => $query->where('approved_date', '<=', $until->toDateString().' 23:59:59'))
                ->where(fn (Builder $query) => $query->whereLike('parameter_label', addcslashes($name, '\\%_'))
                    ->orWhereHas('parameter', fn (Builder $parameter) => $parameter->whereLike('name', addcslashes($name, '\\%_'))))
                ->count() : null,
        ];
    }

    /** @return list<array{name: string, unit: ?string}> Parameters under internal control, for the plan to consider. */
    public function parameters(int $lab): array
    {
        return ControlChart::where('lab_id', $lab)->where('status', 'active')->whereNotNull('parameter_id')->with('parameter:id,name')->get(['id', 'parameter_id', 'unit'])
            ->filter(fn (ControlChart $chart): bool => filled($chart->parameter?->name))->unique(fn (ControlChart $chart): string => ProficiencyPerformance::nameKey($chart->parameter->name))
            ->map(fn (ControlChart $chart): array => ['name' => $chart->parameter->name, 'unit' => $chart->unit])->values()->all();
    }
}
