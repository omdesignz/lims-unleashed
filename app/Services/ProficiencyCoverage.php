<?php

namespace App\Services;

use App\Models\ProficiencyPlan;
use App\Models\ProficiencyTest;
use App\Support\ProficiencyPerformance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Whether the participation plan is being met. A round covers a line of the plan
 * when it names it or, without that, when only one active line has its parameter.
 */
final class ProficiencyCoverage
{
    public const LEAD_DAYS = 90;

    public const STATES = [
        'missing' => 'Sem participação', 'overdue' => 'Em atraso', 'due_soon' => 'A programar', 'scheduled' => 'Programado',
        'covered' => 'Em dia', 'alternative' => 'Coberto por alternativa', 'paused' => 'Suspenso',
    ];

    public const GAPS = ['missing', 'overdue', 'due_soon'];

    /** @var array<int, Collection<int, array<string, mixed>>> */
    private array $entries = [];

    /** @return Collection<int, array<string, mixed>> */
    public function entries(int $lab): Collection
    {
        return $this->entries[$lab] ??= $this->build($lab)['entries'];
    }

    /** @return Collection<int, array<string, mixed>> Lines of the plan that still need a round. */
    public function gaps(int $lab): Collection
    {
        return $this->entries($lab)->whereIn('state', self::GAPS)->values();
    }

    /** @return array{entries: list<array<string, mixed>>, suggestions: list<array{name: string, unit: ?string, rounds: int}>} */
    public function board(int $lab): array
    {
        ['entries' => $entries, 'suggestions' => $suggestions] = $this->build($lab);

        return ['entries' => $entries->all(), 'suggestions' => $suggestions];
    }

    /** @return array{entries: Collection<int, array<string, mixed>>, suggestions: list<array{name: string, unit: ?string, rounds: int}>} */
    private function build(int $lab): array
    {
        $plans = ProficiencyPlan::where('lab_id', $lab)->with('owner:id,name')->get();
        $byName = $plans->where('active', true)->groupBy(fn (ProficiencyPlan $plan): string => ProficiencyPerformance::nameKey($plan->parameter));
        $matched = $outside = [];

        foreach (ProficiencyTest::where('lab_id', $lab)->orderByRaw(ProficiencyTest::DEADLINE_SQL)->orderBy('id')->get() as $round) {
            $own = collect($round->ownResults())->keyBy('name_key');
            foreach ($round->parameters ?? [] as $row) {
                $name = (string) (($row['name'] ?? null) ?: ($row['code'] ?? ''));
                $key = ProficiencyPerformance::nameKey($name);
                $same = $byName->get($key);
                $plan = $plans->firstWhere('id', $row['plan_id'] ?? null) ?? ($same?->count() === 1 ? $same->first() : null);
                $cell = $own->get($key);
                $visit = [
                    'id' => $round->id, 'reference' => $round->round_reference, 'date' => $round->deadlineDate()?->toDateString(),
                    'open' => in_array($round->status, ['planned', 'in_progress'], true), 'outcome' => $cell['outcome'] ?? null, 'score' => $cell['score'] ?? null,
                    'taken' => $cell !== null ? $cell['reported'] !== null || $cell['score'] !== null : $round->ownParticipant() === null && ! $round->isOrganizer(),
                    'url' => route('proficiency_tests.show', $round),
                ];
                if ($plan) {
                    $matched[$plan->id][] = $visit;
                } elseif ($key !== '' && ! $same) {
                    $outside[$key] = ['name' => $name, 'unit' => ($row['unit'] ?? null) ?: null, 'rounds' => ($outside[$key]['rounds'] ?? 0) + 1];
                }
            }
        }

        return [
            'entries' => $plans->map(fn (ProficiencyPlan $plan): array => $this->entry($plan, collect($matched[$plan->id] ?? [])))
                ->sortBy(fn (array $entry): array => [array_search($entry['state'], array_keys(self::STATES), true), $entry['due_on'] ?? '', Str::ascii($entry['parameter'])])->values(),
            'suggestions' => collect($outside)->sortBy(fn (array $row): string => Str::ascii($row['name']))->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $visits
     * @return array<string, mixed>
     */
    private function entry(ProficiencyPlan $plan, Collection $visits): array
    {
        $last = $visits->where('open', false)->where('taken', true)->last();
        $next = $visits->where('open', true)->first();
        $due = isset($last['date']) ? Carbon::parse($last['date'])->addMonthsNoOverflow($plan->interval_months) : null;
        $late = $next && $due && $next['date'] && $next['date'] > $due->toDateString();

        return [
            ...$plan->only(['id', 'parameter', 'matrix', 'method', 'unit', 'interval_months', 'rationale', 'alternative', 'owner_id', 'active']),
            'label' => $plan->label(), 'owner' => $plan->owner?->name, 'revision' => $plan->revision(),
            'state' => $state = match (true) {
                ! $plan->active => 'paused',
                $next !== null => 'scheduled',
                $due !== null && $due->gt(today()->addDays(self::LEAD_DAYS)) => 'covered',
                filled($plan->alternative) => 'alternative',
                $due === null => 'missing',
                $due->lt(today()) => 'overdue',
                default => 'due_soon',
            },
            'state_label' => self::STATES[$state], 'late' => (bool) $late, 'due_on' => $due?->toDateString(),
            'last' => $last, 'next' => $next, 'participations' => $visits->where('open', false)->where('taken', true)->count(),
        ];
    }
}
