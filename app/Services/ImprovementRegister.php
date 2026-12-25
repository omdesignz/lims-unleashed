<?php

namespace App\Services;

use App\Models\ImprovementAction;
use App\Models\QualityImprovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ImprovementRegister
{
    public const QUEUES = ['all', 'open', 'mine', 'proposed', 'implementing', 'verifying', 'rework', 'effective', 'dismissed', 'late', 'blocked'];

    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly ImprovementSources $sources) {}

    /** @param list<int>|null $ids
     * @return Collection<int,array<string,mixed>>
     */
    public function people(int $lab, ?array $ids = null): Collection
    {
        return $this->ownership->eligibleUsers($lab)->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
            ->with(['permissions', 'roles.permissions'])->orderBy('name')->get(['id', 'name'])
            ->filter(fn (User $member): bool => $member->canAny(QualityImprovement::READ))
            ->map(fn (User $member): array => [
                'id' => $member->id, 'name' => $member->name, 'types' => array_keys(ImprovementSources::available($member)),
            ])->keyBy('id');
    }

    /** @param list<string> $types */
    public static function eligible(Collection $people, array $types): Collection
    {
        return $people->filter(fn (array $person): bool => ! array_diff($types, $person['types']));
    }

    public function query(User $reader, int $lab): Builder
    {
        return ImprovementSources::visible($reader, $lab)->with([
            'owner:id,name', 'reviewer:id,name', 'proposer:id,name',
            'actions' => fn ($actions) => $actions->where('lab_id', $lab)->with(['owner:id,name', 'completedBy:id,name']),
        ])->latest('id');
    }

    /** @param list<int>|null $ids
     * @return Collection<int,array<string,mixed>>
     */
    public function rows(User $reader, int $lab, ?array $ids = null): Collection
    {
        if (! $reader->canAny(QualityImprovement::READ) || $ids === []) {
            return collect();
        }
        $items = $this->query($reader, $lab)->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))->get();
        if ($items->isEmpty()) {
            return collect();
        }
        $contexts = $this->sources->context($reader, $lab, $items);
        $people = $this->people($lab, $items->flatMap(fn (QualityImprovement $item): array => [
            $item->owner_id, $item->reviewer_id, ...$item->actions->pluck('owner_id'),
        ])->filter()->unique()->values()->all());

        return $items->toBase()->map(fn (QualityImprovement $item): array => $this->present($reader, $item, $contexts[$item->id], $people))
            ->sortBy([['open', 'desc'], ['late', 'desc'], ['blocked', 'desc'], ['rank', 'asc'], ['deadline', 'asc'], ['id', 'desc']])->values();
    }

    /** @return array<string,mixed> */
    public function one(User $reader, QualityImprovement $item, Collection $people): array
    {
        $context = $this->sources->context($reader, $item->lab_id, collect([$item]), true)[$item->id];

        return $this->present($reader, $item, $context, $people, true);
    }

    /** @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function present(User $reader, QualityImprovement $item, array $context, Collection $people, bool $detail = false): array
    {
        $stage = $context['outdated'] ? 'recheck' : $item->status;
        $open = ! in_array($stage, ['dismissed', 'effective'], true);
        $checking = in_array($stage, ['verifying', 'recheck'], true);
        $managing = in_array($stage, ['proposed', 'rework'], true);
        $actions = $item->actions->where('cycle', $item->cycle);
        $todo = $actions->whereNull('completed_at');
        $types = array_values(array_unique(array_column($context['links'], 'type')));
        $team = self::eligible($people, $item->accessTypes($context['links']));
        $assigned = $checking ? $item->reviewer : ($managing ? $item->owner : $todo->first()?->owner);
        $unavailable = $open && (! $team->has($item->owner_id) || (! $managing && (! $team->has($item->reviewer_id)
            || $todo->contains(fn (ImprovementAction $step): bool => ! $team->has($step->owner_id)))));
        $deadline = match (true) {
            ! $open => null,
            $managing => $item->decide_by,
            $checking => $item->verify_on,
            default => $todo->first()?->due_on,
        };
        $blocked = $open && ($unavailable || (! $managing && $context['blocked']));
        $summary = [
            ...$item->only(['id', 'title', 'area', 'priority', 'cycle', 'status', 'owner_id', 'reviewer_id', 'indicator', 'unit', 'baseline', 'direction', 'target', 'result']),
            'reference' => $item->reference(), 'url' => $item->url(), 'stage' => $stage, 'label' => QualityImprovement::STAGES[$stage],
            'rank' => array_search($item->priority, array_keys(QualityImprovement::PRIORITIES), true),
            'types' => $types, 'origin' => $context['links'][0]['reference'] ?? null, 'origins' => array_column($context['links'], 'reference'),
            'open' => $open, 'blocked' => $blocked, 'unavailable' => $unavailable, 'late' => $deadline?->lt(today()) ?? false,
            'deadline' => $deadline?->toDateString(), 'mine' => $open && ($reader->id === $item->owner_id
                || ($checking && $reader->id === $item->reviewer_id) || ($stage === 'implementing' && $todo->contains('owner_id', $reader->id))),
            'assigned' => $assigned?->name, 'owner' => $item->owner?->name, 'reviewer' => $item->reviewer?->name,
            'total' => $actions->count(), 'done' => $actions->count() - $todo->count(),
            'created_at' => $item->created_at->toIso8601String(), 'verified_at' => $item->verified_at?->toIso8601String(),
            'verify_on' => $item->verify_on?->toDateString(),
            'latest_check' => collect($item->events)->where('operation', 'verify')->last()['outcome'] ?? null,
            'revision' => $item->revision(),
        ];
        if (! $detail) {
            return $summary;
        }

        return [
            ...$summary, ...Arr::except($context, ['proof', 'blocked']),
            ...$item->only(['lab_id', 'workflow_revision', 'opportunity', 'benefit', 'method', 'objective_id']),
            'coordinators' => $item->coordinators(), 'proposer' => $item->proposer?->name, 'decide_by' => $item->decide_by->toDateString(),
            'implemented_at' => $item->implemented_at?->toIso8601String(),
            'actions' => $item->actions->map(fn (ImprovementAction $step): array => [
                ...$step->only(['id', 'cycle', 'description', 'implementation', 'owner_id', 'completed_by_id']),
                'owner' => $step->owner?->name, 'completed_by' => $step->completedBy?->name, 'completed_at' => $step->completed_at?->toIso8601String(),
                'due_on' => $step->due_on->toDateString(), 'unavailable' => ! $team->has($step->owner_id),
                'late' => ! $step->completed_at && $step->due_on->lt(today()) && $step->cycle === $item->cycle && $stage === 'implementing',
            ])->values()->all(),
            'events' => collect($item->events)->reverse()->map(static function (array $event) use ($item): array {
                $event['files'] = array_map(fn (array $file): array => [
                    'name' => $file['name'], 'size' => $file['size'], 'url' => route('improvements.files', [$item, $file['id']]),
                ], $event['files'] ?? []);

                return $event;
            })->values()->all(),
        ];
    }

    /** @param array<string,string> $filters */
    public function filter(Collection $rows, array $filters): Collection
    {
        $term = Str::lower(Str::ascii(trim($filters['q'] ?? '')));
        $queue = $filters['queue'] ?? 'all';

        return $rows->filter(function (array $row) use ($term, $queue, $filters): bool {
            if ((! empty($filters['origin']) && ! in_array($filters['origin'], $row['types'], true))
                || (! empty($filters['area']) && $row['area'] !== $filters['area'])
                || (! empty($filters['priority']) && $row['priority'] !== $filters['priority'])) {
                return false;
            }
            if ($term !== '' && ! str_contains(Str::lower(Str::ascii(implode(' ', [...Arr::only($row, ['title', 'reference', 'owner', 'assigned', 'indicator']), ...$row['origins']]))), $term)) {
                return false;
            }

            return match ($queue) {
                'all' => true,
                'open', 'mine', 'late', 'blocked' => $row[$queue],
                'verifying' => in_array($row['stage'], ['verifying', 'recheck'], true),
                default => $row['stage'] === $queue,
            };
        })->values();
    }

    /** @param list<int> $keys
     * @return list<array<string,mixed>>
     */
    public function related(User $reader, int $lab, string $type, array $keys): array
    {
        if (! $keys || ! $reader->canAny(QualityImprovement::READ) || ! isset(ImprovementSources::available($reader)[$type])) {
            return [];
        }
        $links = DB::table('quality_improvement_links')->where('lab_id', $lab)->where('source_type', $type)
            ->whereIn('source_id', $keys)->latest('id')->get();
        $rows = $this->rows($reader, $lab, $links->pluck('improvement_id')->unique()->values()->all())->keyBy('id');

        return $links->filter(fn (object $link): bool => $rows->has($link->improvement_id))
            ->map(fn (object $link): array => [
                'source_id' => $link->source_id, 'period_start' => $link->period_start,
                ...Arr::only($rows[$link->improvement_id], ['id', 'reference', 'title', 'label', 'url', 'stage', 'owner', 'deadline', 'late', 'open', 'done', 'total']),
            ])->values()->all();
    }
}
