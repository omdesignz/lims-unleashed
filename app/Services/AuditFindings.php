<?php

namespace App\Services;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Support\AuditFindingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AuditFindings
{
    /** @return Builder<VAPNonConformity> */
    public function cases(int $labId, bool $detail = false): Builder
    {
        return VAPNonConformity::query()->where('lab_id', $labId)
            ->select(['id', 'lab_id', 'nc_number', 'title', 'severity', 'status', 'assigned_to', 'assigned_to_id', 'due_date',
                'workflow_revision', 'plan_started_at', 'control_chart_point_id', 'qc_sample_entry_id', 'verified_at', 'was_effective',
                'closed_at', 'deleted_at', ...($detail ? ['verification_evidence'] : [])])
            ->with(['actions' => fn ($query) => $query->where('lab_id', $labId)->orderBy('id')->with('assignedTo:id,name')
                ->when($detail, fn ($query) => $query->with('checkedBy:id,name'),
                    fn ($query) => $query->select(['id', 'nc_id', 'due_at', 'assigned_to_id', 'implemented_at', 'verification_due_on', 'was_effective', 'checked_at']))]);
    }

    /**
     * Old records only quoted the finding number. Suggest an unambiguous exact match, never a substring or a new dossier's free text.
     *
     * @param  Collection<int, AuditCheck>  $checks
     * @return array<int, VAPNonConformity>
     */
    public function linked(int $labId, Collection $checks, bool $detail = false): array
    {
        $checks = $checks->where('lab_id', $labId);
        $ids = $checks->whereNotNull('non_conformity_id')->pluck('non_conformity_id', 'id');
        $unlinked = $checks->where('verdict', 'nonconform')->whereNull('non_conformity_id')
            ->reject(fn (AuditCheck $check): bool => $check->unlinked ?? collect($check->follow_up_history)->contains('operation', 'unlink'))
            ->keyBy->reference();
        if ($unlinked->isNotEmpty()) {
            $matches = [];
            $legacy = VAPNonConformity::query()->where('lab_id', $labId)->whereNull('plan_started_at')
                ->where('description', 'like', '%AI-%')->select(['id', 'description'])->lazyById(250);
            foreach ($legacy as $record) {
                preg_match_all('/(?<![\pL\d-])AI-\d{4,}\.\d{2,}(?![\pL\d]|\.\d)/u', (string) $record->description, $tokens);
                foreach (array_unique($tokens[0]) as $reference) {
                    if ($unlinked->has($reference)) {
                        $matches[$reference][] = $record->id;
                    }
                }
            }
            foreach ($matches as $reference => $found) {
                if (count($found) === 1) {
                    $ids[$unlinked[$reference]->id] = $found[0];
                }
            }
        }
        if ($ids->isEmpty()) {
            return [];
        }

        $records = $this->cases($labId, $detail)->withTrashed()->whereKey($ids->unique()->values()->all())->get()->keyBy('id');

        return $ids->map(fn (int $id): ?VAPNonConformity => $records->get($id))->filter()->all();
    }

    /** @return Collection<int, array<string, mixed>> All years, including follow-up that outlives the audit report. */
    public function pending(int $labId, User $reader): Collection
    {
        $checks = AuditCheck::query()->where('lab_id', $labId)->whereIn('verdict', AuditCheck::FINDINGS)
            ->whereHas('audit', fn (Builder $query) => $query->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED))
            ->where(fn (Builder $query) => $query->whereNull('followed_up_at')
                ->orWhereHas('nonConformity', fn (Builder $query) => $query->withTrashed()->where('lab_id', $labId)
                    ->where(fn (Builder $query) => $query->where('status', '!=', 'closed')->orWhereColumn('workflow_revision', '!=', 'audit_checks.reviewed_revision')->orWhereNull('verified_at'))))
            ->with(['audit:id,title', 'followUpOwner:id,name'])->orderBy('id')
            ->select(['id', 'lab_id', 'audit_id', 'position', 'question', 'clause', 'verdict', 'evidence', 'non_conformity_id',
                'follow_up_owner_id', 'follow_up_due_on', 'followed_up_at', 'reviewed_revision'])
            ->selectRaw("coalesce(follow_up_history @> '[{\"operation\":\"unlink\"}]', false) as unlinked")->get();
        $linked = $this->linked($labId, $checks);

        return $checks->map(function (AuditCheck $check) use ($linked, $reader): array {
            $record = $linked[$check->id] ?? null;

            return [
                ...$check->only(['id', 'clause', 'verdict']), 'question' => Str::limit((string) $check->question, 200),
                'evidence' => Str::limit((string) $check->evidence, 260), 'reference' => $check->reference(),
                'audit' => ['id' => $check->audit_id, 'title' => $check->audit->title],
                'follow_up' => AuditFindingStatus::describe($check, $record, $reader),
                'non_conformity' => AuditFindingStatus::card($check, $record, $reader),
            ];
        })->reject(fn (array $item): bool => $item['follow_up']['done'])
            ->sortBy(fn (array $item): string => ($item['follow_up']['next_due'] ?? '9999-12-31').$item['reference'])->values();
    }

    /** @return list<array<string, mixed>> */
    public function forCase(VAPNonConformity $case, User $reader): array
    {
        if (! $reader->canAny(InternalAudit::READ)) {
            return [];
        }
        $linked = AuditCheck::query()->where('lab_id', $case->lab_id)->where('non_conformity_id', $case->id)
            ->whereHas('audit', fn (Builder $query) => $query->where('lab_id', $case->lab_id))
            ->with(['audit:id,title,status', 'followUpOwner:id,name'])->orderByDesc('id')->get();
        if ($linked->isEmpty()) {
            return [];
        }
        $current = $this->cases($case->lab_id)->withTrashed()->findOrFail($case->id);

        return $linked->map(fn (AuditCheck $check): array => [
            'reference' => $check->reference(), 'url' => $check->findingUrl(), 'audit' => $check->audit->title,
            'files' => $check->fileLinks($check->evidence_files ?? []),
            'cancelled' => $check->audit->status === InternalAudit::CANCELLED,
            ...$check->only(['verdict', 'clause', 'question', 'evidence']),
            'follow_up' => AuditFindingStatus::describe($check, $current, $reader),
        ])->all();
    }

    /** @return list<array{id: int, code: string, name: string, workflow_revision: int}> */
    public function candidates(int $labId, ?string $search): array
    {
        return VAPNonConformity::query()->where('lab_id', $labId)->open()
            ->when(filled($search), function (Builder $query) use ($search): void {
                $pattern = '%'.addcslashes(trim($search), '%_\\').'%';
                $query->where(fn (Builder $query) => $query->whereLike('nc_number', $pattern)->orWhereLike('title', $pattern));
            })->latest('id')->limit(30)->get(['id', 'nc_number', 'title', 'workflow_revision'])
            ->map(fn (VAPNonConformity $case): array => ['id' => $case->id, 'code' => $case->nc_number, 'name' => $case->title, 'workflow_revision' => $case->workflow_revision])->all();
    }
}
