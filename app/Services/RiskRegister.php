<?php

namespace App\Services;

use App\Models\ManagementReviewDecision;
use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class RiskRegister
{
    public const QUEUES = ['all', 'mine', 'assess', 'late', 'verify', 'rework', 'high', 'unassigned', 'blocked'];

    public function __construct(private readonly RiskConnections $connections, private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** @return Collection<int,array{id:int,name:string,reviewer:bool}> */
    public function people(int $lab, ?array $ids = null): Collection
    {
        return $this->ownership->eligibleUsers($lab)->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
            ->with(['permissions', 'roles.permissions'])->orderBy('name')->get(['id', 'name'])
            ->filter(fn (User $member): bool => $member->canAny(QualityRisk::READ))
            ->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name, 'reviewer' => $member->can(QualityRisk::MANAGE)])
            ->keyBy('id');
    }

    /** @return Builder<QualityRisk> */
    public function query(int $lab, bool $detail = false): Builder
    {
        return QualityRisk::query()->where('lab_id', $lab)
            ->with(['owner:id,name', 'reviewer:id,name', 'measures.owner:id,name',
                ...($detail ? ['ratings.ratedBy:id,name', 'measures.completedBy:id,name'] : [
                    'ratings' => fn ($ratings) => $ratings->reorder('rated_at', 'desc')->orderByDesc('id')
                        ->limit(2)->select(['id', 'risk_id', 'likelihood', 'impact', 'rated_at']),
                ]),
            ])->orderByRaw('likelihood * impact desc nulls last')->orderBy('id');
    }

    /** @return Collection<int,array<string,mixed>> */
    public function rows(User $reader, int $lab, ?array $ids = null): Collection
    {
        if (! $reader->canAny(QualityRisk::READ) || $ids === []) {
            return collect();
        }
        $items = $this->query($lab)->when($ids !== null, fn (Builder $query) => $query->whereIntegerInRaw('id', $ids))->get();

        return $this->present($reader, $lab, $items);
    }

    /**
     * @param  Collection<int,QualityRisk>  $items
     * @return Collection<int,array<string,mixed>>
     */
    public function present(User $reader, int $lab, Collection $items, bool $detail = false): Collection
    {
        $links = $this->connections->links($reader, $lab, $items);
        $ids = $items->flatMap(fn (QualityRisk $risk): array => [$risk->owner_id, $risk->reviewer_id, ...$risk->measures->pluck('owner_id')])
            ->filter()->unique()->values()->all();
        $team = $ids ? $this->people($lab, $ids) : collect();

        return $items->toBase()->map(function (QualityRisk $risk) use ($reader, $links, $team, $detail): array {
            $sources = $links[$risk->id] ?? [];
            $check = RiskConnections::check($risk, $sources);
            $stage = $check['outdated'] ? 'recheck' : $risk->stage();
            $open = $stage !== 'closed';
            $monitor = $stage === 'monitor';
            $review = in_array($stage, ['verify', 'recheck', 'disposition'], true);
            $today = today()->toDateString();
            $pending = $risk->measures->whereNull('completed_at');
            $before = $risk->ratings->sortByDesc('id')->values()->get(1);
            $ownerMissing = ! $team->has($risk->owner_id);
            $reviewerMissing = $risk->reviewer_id && ! ($team->get($risk->reviewer_id)['reviewer'] ?? false);
            $missing = $pending->contains(fn (QualityRiskMeasure $measure): bool => ! $team->has($measure->owner_id));
            $issues = $risk->issues();
            $due = collect();
            if ($open) {
                if ($ownerMissing && ! in_array('no_owner', $issues, true)) {
                    $issues[] = 'no_owner';
                }
                if ($reviewerMissing) {
                    $issues[] = 'no_reviewer';
                }
                if ($missing) {
                    $issues[] = 'measure_owner';
                }
                if (! $monitor && ! $risk->disposition()) {
                    if ($review) {
                        $due->put('verify', $risk->verify_on?->toDateString());
                    } elseif (! $risk->plan_done_at) {
                        $due->put('implement', $risk->due_at?->toDateString());
                    }
                    $due->put('measure', $pending->first()?->due_on->toDateString());
                }
                $due->put('review', $risk->next_review_at?->toDateString());
                if ($check['outdated']) {
                    $issues[] = 'outdated';
                }
                if ($due->get('verify') && $due->get('verify') < $today) {
                    $issues[] = 'verify_late';
                }
                if ($due->get('measure') && $due->get('measure') < $today) {
                    $issues[] = 'measure_late';
                }
                if ($stage === 'rework') {
                    $issues[] = 'ineffective';
                }
            }
            $due = $due->filter()->sort();
            $canManage = $reader->can(QualityRisk::MANAGE);
            $mine = $risk->owner_id === $reader->id || $pending->contains('owner_id', $reader->id)
                || ($review && $reader->id === $risk->reviewer_id);
            $label = match (true) {
                $monitor => QualityRisk::OUTCOMES[$risk->outcome],
                $stage === 'recheck' && $risk->disposition() => 'Rever decisão',
                default => QualityRisk::STAGES[$stage],
            };
            $row = [
                ...$risk->only(['id', 'kind', 'area', 'title', 'likelihood', 'impact', 'target_likelihood', 'target_impact', 'treatment', 'owner_id', 'reviewer_id']),
                'reference' => $risk->reference(), 'url' => route('risks.show', $risk), 'revision' => $risk->revision(),
                'score' => $risk->likelihood ? $risk->likelihood * $risk->impact : null, 'level' => QualityRisk::level($risk->likelihood, $risk->impact),
                'target' => $risk->target_likelihood ? $risk->target_likelihood * $risk->target_impact : null,
                'before' => $before ? $before->likelihood * $before->impact : null,
                'owner' => $risk->owner?->name, 'reviewer' => $risk->reviewer?->name,
                'confirmation' => collect($risk->events)->whereIn('operation', ['verify', 'decide'])->last()['revision'] ?? null,
                'status' => $open ? 'open' : 'closed', 'closed_at' => $risk->closed_at?->toIso8601String(), 'stage' => $stage, 'label' => $label,
                'outcome' => $check['outdated'] ? null : $risk->outcome,
                'verified_at' => $check['outdated'] ? null : $risk->verified_at?->toIso8601String(),
                'has_plan' => filled($risk->plan), 'due_at' => $risk->due_at?->toDateString(),
                'verify_on' => $risk->verify_on?->toDateString(), 'next_review_at' => $risk->next_review_at?->toDateString(),
                'plan_done_at' => $risk->plan_done_at?->toIso8601String(), 'deadline' => $due->first(), 'task' => $due->keys()->first(),
                'late' => $due->isNotEmpty() && $due->first() < $today, 'issues' => $issues,
                'has_vacancy' => $ownerMissing || $reviewerMissing || $missing, 'mine' => $mine,
                'measure_owner' => $pending->first()?->owner?->name, 'measure_count' => $risk->measures->count(), 'pending_count' => $pending->count(),
                'source_refs' => collect($sources)->pluck('reference')->filter()->values()->all(),
                ...$check,
            ];
            if (! $detail) {
                return $row;
            }

            $available = $this->connections->available($reader);

            return [
                ...$row, ...$risk->only(['lab_id', 'workflow_revision', 'cause', 'effect', 'controls', 'plan', 'criterion', 'review_interval_months']),
                'missing' => $risk->missingPlan(),
                'connections' => $sources, 'can_verify' => $canManage && (! $risk->reviewer_id || $risk->reviewer_id === $reader->id),
                'can_implement' => $canManage || $reader->id === $risk->owner_id,
                'measures' => $risk->measures->map(fn (QualityRiskMeasure $measure): array => [
                    ...$measure->only(['id', 'description', 'owner_id']), 'owner' => $measure->owner?->name,
                    'due_on' => $measure->due_on->toDateString(), 'completed_at' => $measure->completed_at?->toIso8601String(),
                    'completed_by' => $measure->completedBy?->name, 'late' => ! $measure->completed_at && $measure->due_on->lt(today()),
                    'needs_owner' => ! $team->has($measure->owner_id), 'can_complete' => $canManage || $reader->id === $measure->owner_id,
                ])->all(),
                'events' => collect($risk->events)->reverse()->map(fn (array $event): array => [
                    ...Arr::except($event, ['files', 'user_id', 'source_id', 'source_type', 'source_reference', 'assignee_id']),
                    'source' => isset($available[$event['source_type'] ?? ''])
                        ? $available[$event['source_type']].(isset($event['source_reference']) ? ' · '.$event['source_reference'] : '') : null,
                    'files' => collect($event['files'] ?? [])->map(fn (array $file): array => [
                        'name' => $file['name'], 'size' => $file['size'], 'url' => route('risks.files', [$risk->id, $file['id']]),
                    ])->all(),
                ])->values()->all(),
            ];
        })->values();
    }

    /** @return list<array<string,mixed>> */
    public function related(User $reader, int $lab, string $type, array $keys, ?string $second = null, array $other = []): array
    {
        if (! $reader->canAny(QualityRisk::READ)) {
            return [];
        }
        $links = $this->connections->reverse($lab, $type, $keys, $second, $other);
        $risks = $this->rows($reader, $lab, array_values(array_unique(array_column($links, 'risk_id'))))->keyBy('id');

        return collect($links)->filter(fn (array $link): bool => $risks->has($link['risk_id']))
            ->map(fn (array $link): array => [
                ...Arr::only($link, ['source_type', 'source_id']),
                ...Arr::only($risks[$link['risk_id']], ['id', 'reference', 'title', 'url', 'kind', 'score', 'label', 'owner', 'deadline', 'late']),
            ])->values()->all();
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $rows
     * @return Collection<int,array<string,mixed>>
     */
    public function filter(Collection $rows, string $queue, ?string $query = null): Collection
    {
        $term = Str::lower(Str::ascii(trim((string) $query)));

        return $rows->filter(function (array $row) use ($term, $queue): bool {
            if ($term !== '' && ! str_contains(Str::lower(Str::ascii(implode(' ', [
                $row['title'], $row['reference'], $row['owner'], $row['reviewer'], ...$row['source_refs'],
            ]))), $term)) {
                return false;
            }

            return $queue === 'all' || ($row['status'] === 'open' && match ($queue) {
                'high' => $row['kind'] === 'risk' && $row['score'] >= 10,
                'assess' => $row['stage'] === 'assess',
                'verify' => in_array($row['stage'], ['verify', 'recheck', 'disposition'], true),
                'rework' => $row['stage'] === 'rework',
                'unassigned' => $row['has_vacancy'],
                default => $row[$queue],
            });
        })->values();
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public static function asSource(array $row): array
    {
        return [
            ...Arr::only($row, ['id', 'reference', 'owner', 'deadline', 'late', 'url']),
            'input_key' => 'risks', 'type' => 'risk', 'title' => $row['title'],
            'state' => $row['label'].($row['score'] !== null ? ' · '.$row['score'].'/25' : ''),
            'ready' => ! $row['blocked'] && in_array($row['outcome'], ['effective', 'accepted', 'declined'], true),
            'revision' => (string) ($row['confirmation'] ?? 0), 'record_revision' => $row['revision'],
        ];
    }

    public static function pointsToDecision(QualityRisk $risk): bool
    {
        return ManagementReviewDecision::query()->where('lab_id', $risk->lab_id)->where('source_type', 'risk')->where('source_id', $risk->id)->exists();
    }
}
