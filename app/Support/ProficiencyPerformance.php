<?php

namespace App\Support;

use App\Models\ProficiencyTest;
use App\Services\ProficiencyFollowUp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * This laboratory's results across rounds, parameter by parameter: what one
 * round alone does not show. A parameter is recognised by its name, because
 * each provider uses codes of its own.
 */
class ProficiencyPerformance
{
    /** Cards a lane shows; the register has the rest. */
    private const LANE_LIMIT = 8;

    /**
     * @return list<array<string, mixed>>
     */
    public function byParameter(int $labId, ?array $only = null): array
    {
        $wanted = $only === null ? null : array_map(self::nameKey(...), $only);

        return ProficiencyTest::query()->where('lab_id', $labId)
            ->orderByRaw(ProficiencyTest::DEADLINE_SQL)->orderBy('id')->get()
            ->flatMap(fn (ProficiencyTest $round): array => array_map(fn (array $cell): array => [...$cell, 'round' => $round], $round->ownResults()))
            ->filter(fn (array $cell): bool => $cell['name_key'] !== '' && ($wanted === null || in_array($cell['name_key'], $wanted, true)))
            ->groupBy('name_key')
            ->map(fn (Collection $cells): array => $this->parameter($cells))
            ->sortBy(fn (array $row): array => [$row['alert'] === null ? 1 : 0, Str::ascii($row['name'])])
            ->values()->all();
    }

    /**
     * Every judged result of this laboratory in the parameters asked for, oldest first.
     *
     * @param  list<string>  $keys
     * @return array<string, list<array{id: int, reference: ?string, date: ?string, score: ?float, outcome: string}>>
     */
    public function judged(int $labId, array $keys): array
    {
        $results = array_fill_keys($keys, []);
        foreach (ProficiencyTest::query()->where('lab_id', $labId)->orderByRaw(ProficiencyTest::DEADLINE_SQL)->orderBy('id')->get() as $round) {
            foreach ($round->ownResults() as $cell) {
                if (isset($results[$cell['name_key']]) && $cell['outcome'] !== 'pending') {
                    $results[$cell['name_key']][] = ['id' => $round->id, 'reference' => $round->round_reference, 'date' => $round->deadlineDate()?->toDateString(),
                        'score' => $cell['score'], 'outcome' => $cell['outcome']];
                }
            }
        }

        return $results;
    }

    /**
     * Every stage of the programme with its most pressing rounds.
     *
     * @param  Builder<ProficiencyTest>  $query
     * @return array<string, array{count: int, records: list<array<string, mixed>>}>
     */
    public function board(Builder $query): array
    {
        $rounds = (clone $query)->with('findings.nonConformity')->get()->groupBy('status');

        return collect(array_keys(ProficiencyTest::STAGES))->mapWithKeys(function (string $status) use ($rounds): array {
            $stage = $rounds->get($status, collect());
            $sorted = $status === 'closed'
                ? $stage->sortByDesc(fn (ProficiencyTest $round): int => ($round->closed_at ?? $round->date)?->timestamp ?? 0)
                : $stage->sortBy(fn (ProficiencyTest $round): int => $round->deadlineDate()?->timestamp ?? PHP_INT_MAX);

            return [$status => [
                'count' => $stage->count(),
                'records' => $sorted->take(self::LANE_LIMIT)->map($this->card(...))->values()->all(),
            ]];
        })->all();
    }

    /** @return array<string, mixed> */
    public function card(ProficiencyTest $round): array
    {
        $own = $round->ownResults();
        $scores = array_values(array_filter(array_column($own, 'score'), fn (?float $score): bool => $score !== null));

        return [
            ...$round->only(['id', 'name', 'provider_name', 'round_reference', 'scheme_type', 'status', 'outcome', 'scoring_method']),
            'role' => $round->role ?? 'participant',
            'deadline_date' => $round->deadlineDate()?->toDateString(),
            'deadline_state' => $round->deadlineState(),
            'days_until_deadline' => $round->deadlineDate() ? (int) today()->diffInDays($round->deadlineDate()->copy()->startOfDay(), false) : null,
            'parameter_count' => $round->parameterCount(),
            'participant_count' => $round->participantCount(),
            'result_count' => count($own),
            'worst_score' => $scores === [] ? ($round->z_score === null ? null : (float) $round->z_score) : collect($scores)->sortByDesc(fn (float $score): float => abs($score))->first(),
            'needs_action' => ProficiencyFollowUp::isPending($round),
        ];
    }

    /**
     * Root mean square of the relative bias over the rounds with an assigned
     * value: what participation says about a method's bias (Nordtest TR 537).
     *
     * @return array{rounds: int, rms: float, reference: float}|null
     */
    public function bias(int $labId, string $parameter): ?array
    {
        $row = $this->byParameter($labId, [$parameter])[0] ?? null;
        $usable = collect($row['rounds'] ?? [])->filter(fn (array $round): bool => $round['bias'] !== null);

        return $usable->isEmpty() ? null : [
            'rounds' => $usable->count(),
            'rms' => sqrt($usable->avg(fn (array $round): float => $round['bias'] ** 2)),
            'reference' => (float) $usable->avg(fn (array $round): float => $round['reference_uncertainty'] ?? 0.0),
        ];
    }

    public static function nameKey(?string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $name))));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $cells
     * @return array<string, mixed>
     */
    private function parameter(Collection $cells): array
    {
        $rounds = $cells->map(function (array $cell): array {
            $assigned = $cell['assigned_value'];

            return [
                'id' => $cell['round']->id,
                'name' => $cell['round']->name,
                'reference' => $cell['round']->round_reference,
                'date' => $cell['round']->deadlineDate()?->toDateString(),
                'score' => $cell['score'],
                'method' => $cell['round']->scoring_method ?? 'z',
                'outcome' => $cell['outcome'],
                'bias' => $cell['value'] !== null && $assigned !== null && abs($assigned) > 1e-12 ? 100 * ($cell['value'] - $assigned) / abs($assigned) : null,
                'reference_uncertainty' => $cell['assigned_uncertainty'] !== null && $assigned !== null && abs($assigned) > 1e-12 ? 100 * $cell['assigned_uncertainty'] / abs($assigned) : null,
            ];
        })->values();
        $judged = $rounds->whereIn('outcome', ['satisfactory', 'questionable', 'unsatisfactory'])->values();
        $last = $judged->last();
        $previous = $judged->get($judged->count() - 2);
        $recent = $rounds->whereNotNull('score')->where('method', '!=', 'en')->slice(-5)->pluck('score');

        return [
            'name' => $cells->last()['name'],
            'rounds' => $rounds->slice(-12)->values()->all(),
            'participations' => $rounds->count(),
            'satisfactory' => $judged->where('outcome', 'satisfactory')->count(),
            'judged' => $judged->count(),
            'last_date' => $rounds->last()['date'],
            'alert' => match (true) {
                $last === null => null,
                $last['outcome'] === 'unsatisfactory' => 'unsatisfactory',
                // Two warnings in a row count as an action signal (ISO 13528, 9.4.2).
                $last['outcome'] === 'questionable' && $previous && $judged->count() > 1 && $previous['outcome'] !== 'satisfactory' => 'repeated',
                // Every recent score on the same side: no round fails, and the method still reads high or low.
                $recent->count() === 5 && ($recent->every(fn (float $score): bool => $score > 0.5) || $recent->every(fn (float $score): bool => $score < -0.5)) => 'one_sided',
                $last['outcome'] === 'questionable' => 'questionable',
                default => null,
            },
        ];
    }
}
