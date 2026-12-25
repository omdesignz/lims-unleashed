<?php

namespace App\Services;

use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Rows;

final class ManagementReviewDecisions
{
    public function __construct(
        private readonly ReviewDecisionSources $sources,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    /** @return Builder<ManagementReviewDecision> */
    private function query(int $labId): Builder
    {
        return ManagementReviewDecision::query()->where('lab_id', $labId)
            ->whereHas('review', fn (Builder $query) => $query->where('lab_id', $labId))
            ->with(['review:id,reference,scope,review_date', 'owner:id,name']);
    }

    /** @param array{CarbonImmutable,CarbonImmutable} $period
     * @param  list<int>  $invalidated
     */
    public function verifiedDuring(ManagementReview $review, array $period, array $invalidated): int
    {
        return $this->query($review->lab_id)->where('review_id', '!=', $review->id)
            ->where('status', 'verified')->whereBetween('verified_at', $period)
            ->whereIntegerNotInRaw('id', $invalidated)->count();
    }

    /** @return Rows<int,array<string,mixed>> */
    public function pending(User $reader, int $labId): Rows
    {
        $items = $this->query($labId)->whereNotNull('activated_at')
            ->select(['id', 'review_id', 'owner_id', 'status', 'decision', 'category', 'input_key', 'source_type', 'source_id',
                'await_resolution', 'checked_source', 'due_on', 'verify_on'])
            ->where(fn (Builder $query) => $query->whereIn('status', ['open', 'implemented', 'rework'])
                ->orWhere(fn (Builder $query) => $query->where('status', 'verified')->where('await_resolution', true)))
            ->orderBy('id')->get();

        return $this->present($reader, $labId, $items)->where('pending', true)->sortBy('deadline')->values();
    }

    /** @return list<array<string,mixed>> */
    public function review(User $reader, ManagementReview $review): array
    {
        $items = $this->query($review->lab_id)->where('review_id', $review->id)->orderBy('id')->get();

        return $this->present($reader, $review->lab_id, $items, true)->values()->all();
    }

    /** @return list<array<string,mixed>> */
    public function forSource(User $reader, int $labId, string $type, array $keys, array $actionIds = [], bool $includeProposals = false): array
    {
        if (! $reader->can('view_occurrences') || ! $keys) {
            return [];
        }

        $items = $this->query($labId)
            ->where(fn (Builder $query) => $query->whereNotNull('activated_at')
                ->when($includeProposals, fn (Builder $query) => $query->orWhere('status', 'proposed')))
            ->where(function (Builder $query) use ($type, $keys, $actionIds): void {
                $query->where(fn (Builder $query) => $query->where('source_type', $type)->whereIn('source_id', $keys));
                if ($actionIds) {
                    $query->orWhere(fn (Builder $query) => $query->where('source_type', 'corrective_action')->whereIn('source_id', $actionIds));
                }
            })->latest('activated_at')->latest('id')->get();

        return $this->present($reader, $labId, $items)->map(fn (array $row): array => [
            ...array_intersect_key($row, array_flip(['id', 'reference', 'url', 'decision', 'owner', 'deadline', 'label', 'late', 'pending', 'source_id', 'source_type', 'blocked', 'outdated'])),
            'review' => $row['review']['reference'],
        ])->values()->all();
    }

    /** @return list<array<string,mixed>> */
    public function linkedProposals(int $labId, string $type, int $id): array
    {
        return $this->query($labId)->where('source_type', $type)->where('source_id', $id)
            ->where('status', 'proposed')->latest('id')->get()->map(fn (ManagementReviewDecision $item): array => [
                'id' => $item->id, 'reference' => $item->reference(), 'url' => $item->url(),
                'label' => ManagementReviewDecision::STAGES['proposed'], 'review' => $item->review->reference, 'decision' => $item->decision,
            ])->all();
    }

    /** @param array<string,mixed>|null $source */
    public static function stage(ManagementReviewDecision $decision, ?array $source): string
    {
        if ($decision->status === 'verified' && $decision->await_resolution
            && (! ($source['ready'] ?? false) || $decision->checked_source !== $source['revision'])) {
            return 'implemented';
        }

        return $decision->status;
    }

    /** @return Rows<int,array<string,mixed>> */
    private function present(User $reader, int $labId, Collection $items, bool $detail = false): Rows
    {
        $ids = $items->whereNotNull('source_type')->groupBy('source_type')
            ->map(fn (Collection $rows): array => $rows->pluck('source_id')->unique()->values()->all())->all();
        $sources = $this->sources->load($reader, $labId, $ids);
        $ownerIds = $items->pluck('owner_id')->filter()->unique()->values();
        $available = $ownerIds->isEmpty() ? collect() : $this->ownership->eligibleUsers($labId)
            ->whereKey($ownerIds->all())->with(['permissions', 'roles.permissions'])->get(['users.id'])
            ->filter(fn (User $person): bool => $person->can('view_occurrences'))->keyBy('id');

        return $items->toBase()->map(function (ManagementReviewDecision $decision) use ($reader, $detail, $sources, $available): array {
            $source = $sources[$decision->source_type.':'.$decision->source_id] ?? null;
            $restricted = $decision->input_key && ! ReviewDecisionSources::allowed($reader, $decision->input_key);
            $stage = self::stage($decision, $source);
            $pending = in_array($stage, ['open', 'implemented', 'rework'], true);
            $date = $pending ? ($stage === 'implemented' ? $decision->verify_on : $decision->due_on) : null;

            return [
                'id' => $decision->id, 'reference' => $decision->reference(), 'url' => $decision->url(),
                'review' => $decision->review->only(['id', 'reference', 'scope']),
                ...$decision->only(['category', 'decision', 'owner_id', 'await_resolution']),
                'input_key' => $restricted ? null : $decision->input_key,
                'restricted' => $restricted, 'missing_source' => ! $restricted && $decision->source_type && ! $source,
                'source_type' => $restricted ? null : $decision->source_type, 'source_id' => $restricted ? null : $decision->source_id, 'source' => $source,
                'state' => $stage, 'label' => ManagementReviewDecision::STAGES[$stage],
                'deadline' => $date?->toDateString(), 'late' => $date && $date->lt(today()), 'pending' => $pending,
                'needs_owner' => ($pending || $stage === 'proposed') && ! $available->has($decision->owner_id),
                'owner' => $decision->owner?->name, 'mine' => $reader->id === $decision->owner_id,
                'outdated' => $stage !== $decision->status,
                'blocked' => $decision->await_resolution && ! ($source['ready'] ?? false),
                ...($detail ? [
                    'revision' => $decision->revision(), 'criterion' => $decision->criterion,
                    'due_on' => $decision->due_on->toDateString(), 'verify_on' => $decision->verify_on->toDateString(),
                    'implemented_at' => $decision->implemented_at?->toIso8601String(),
                    'verified_at' => $stage === 'verified' ? $decision->verified_at?->toIso8601String() : null,
                    'events' => collect($decision->events)->reverse()->map(fn (array $event): array => [
                        ...$event, 'files' => collect($event['files'] ?? [])->map(fn (array $file): array => [
                            'name' => $file['name'], 'size' => $file['size'],
                            'url' => route('management-reviews.decisions.files', [$decision->review_id, $decision->id, $file['id']]),
                        ])->all(),
                    ])->values()->all(),
                ] : []),
            ];
        });
    }
}
