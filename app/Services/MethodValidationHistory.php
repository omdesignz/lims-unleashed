<?php

namespace App\Services;

use App\Models\ISOActivityLog;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\ReferenceMaterialCertificate;
use App\Models\UncertaintyBudget;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class MethodValidationHistory
{
    /** Raw log entries and exports include the entire before/after record. The study page shows a filtered history. */
    public static function constrainRaw(Builder $query, string $table, User $reader): void
    {
        $restricted = [];
        if (! ReagentRegister::readable($reader)) {
            $restricted[] = 'material_use_id';
        }
        if (! MethodValidationControls::readable($reader)) {
            $restricted[] = 'control_evidence';
        }
        if (! $reader->canAny(UncertaintyBudget::READ)) {
            $restricted[] = 'budget_id';
        }
        if ($restricted) {
            $restricted[] = 'approval';
            $query->where(function (Builder $logs) use ($table, $restricted): void {
                $logs->whereNull("{$table}.log_name")->orWhereNotIn("{$table}.log_name", [MethodValidation::LOG, MethodValidationStudy::LOG])
                    ->orWhere(function (Builder $records) use ($table, $restricted): void {
                        foreach ($restricted as $key) {
                            foreach (ISOActivityLog::CHANGE_KEYS as $side) {
                                $records->whereNull("{$table}.attribute_changes->{$side}->{$key}");
                            }
                        }
                    });
            });
        }
    }

    /** @return Collection<int,array<string,mixed>> */
    public function events(MethodValidation $method): Collection
    {
        return $method->history()->with('causer:id,name')->limit(60)
            ->select(['id', 'event', 'description', 'created_at', 'causer_type', 'causer_id',
                'attribute_changes->attributes->plan_version as version',
                'attribute_changes->attributes->workflow_note as reason',
                'attribute_changes->attributes->conclusion as conclusion'])
            ->selectRaw("CASE WHEN event = 'approve' THEN (attribute_changes->'attributes'->>'approval')::jsonb->>'note' END AS decision")
            ->get()
            ->map(function (ISOActivityLog $entry): array {
                return [
                    'id' => $entry->id, 'description' => $entry->description, 'by' => $entry->causer?->name,
                    'at' => $entry->created_at?->toIso8601String(), 'version' => (int) $entry->version,
                    'note' => match ($entry->event) {
                        'replan', 'return' => $entry->reason,
                        'approve' => $entry->decision,
                        'submit', 'approved' => $entry->conclusion,
                        default => null,
                    },
                ];
            });
    }

    /**
     * @param  array<string,mixed>|null  $material
     * @param  list<array<string,mixed>>|null  $controls
     * @return list<array{label:string,url:string}>
     */
    private function links(?array $material, ?array $controls): array
    {
        $links = [];
        if ($material) {
            $certificate = $material['certificate'];
            $links[] = [
                'label' => $certificate['number'].' v'.$certificate['version'].' · Lote '.$material['lot'],
                'url' => ReferenceMaterialCertificate::versionUrl($material['batch_id'], $certificate['version']),
            ];
            $links[] = ['label' => 'Consumo #'.$material['id'], 'url' => route('vap-inventory.reagents.consumption.show', $material['id'])];
        }
        foreach ($controls ?? [] as $control) {
            $links[] = [
                'label' => 'CQ · '.($control['code'] ?: $control['name']),
                'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $control['id']]),
            ];
        }

        return $links;
    }

    /** Reopening captures the approved version, including criteria no longer in the current plan.
     * @return Collection<int,array<string,mixed>> */
    public function approvals(MethodValidation $method, User $reader): Collection
    {
        return $method->history()->where('event', 'replan')->where('attribute_changes->old->status', MethodValidation::APPROVED)
            ->get(['id', 'attribute_changes'])->map(function (ISOActivityLog $entry) use ($reader): array {
                $old = (new MethodValidation)->newFromBuilder($entry->attribute_changes['old']);
                $approval = $old->approval ?? [];
                $criteria = collect(data_get($approval, 'plan.protocol.studies', []))->keyBy('id');
                $results = collect($approval['results'] ?? [])->map(function (array $row) use ($criteria, $reader): array {
                    $restricted = MethodValidationEvidence::restricted($reader, $row['material_use_id'] ?? null, $row['control_evidence'] ?? []);

                    return [
                        ...Arr::only($criteria->get($row['id'], []), ['id', ...MethodValidationStudy::CRITERIA]),
                        'result' => Arr::only(MethodValidationEvidence::visibleResult($row['result'], $restricted), ['meets', 'value']),
                        'restricted' => $restricted,
                        'notes' => $restricted ? null : ($row['notes'] ?? null),
                        'links' => $restricted ? [] : $this->links($row['material_evidence'] ?? null, $row['control_evidence'] ?? null),
                    ];
                });

                $budget = $reader->canAny(UncertaintyBudget::READ) ? ($approval['budget'] ?? null) : null;

                return [
                    'budget' => $budget ? [
                        ...Arr::only($budget, ['reference', 'approved', 'absolute', 'relative', 'unit']),
                        'url' => UncertaintyBudget::where('lab_id', $old->lab_id)->whereKey($budget['id'])->exists()
                            ? route('uncertainty-budgets.show', $budget['id']) : null,
                    ] : null,
                    'id' => $entry->id, 'version' => $old->plan_version, 'note' => $approval['note'] ?? null,
                    'by' => $approval['by'] ?? null, 'at' => $old->approved_at?->toIso8601String(),
                    'approved_by_submitter' => $old->approvedBySubmitter(),
                    'conclusion' => $old->conclusion, 'submitted_by' => $old->submission['by'] ?? null,
                    'scope' => $old->only(['method', 'matrix', 'unit', 'range_min', 'range_max', 'requirements']),
                    'results' => $results, 'reason' => data_get($entry->attribute_changes, 'attributes.workflow_note'),
                ];
            });
    }

    /** A correction can be recorded after the limits have changed. Use the protocol in force at confirmation.
     * @return Collection<int,mixed> */
    public function previous(MethodValidation $method, User $reader): Collection
    {
        $ids = $method->studies->whereNotNull('change_reason')->modelKeys();
        if (! $ids) {
            return collect();
        }
        $plans = $method->history()->where('event', 'start')->get(['attribute_changes->attributes->plan as protocol'])
            ->mapWithKeys(function (ISOActivityLog $entry): array {
                $plan = json_decode($entry->protocol, true, flags: JSON_THROW_ON_ERROR);

                return [$plan['version'] => $plan['protocol']];
            });

        return ISOActivityLog::where('log_name', MethodValidationStudy::LOG)->where('subject_type', (new MethodValidationStudy)->getMorphClass())
            ->whereIn('subject_id', $ids)->where('event', 'record')->latest('id')->get(['id', 'attribute_changes'])
            ->map(function (ISOActivityLog $event) use ($method, $reader, $plans): ?array {
                $old = (new MethodValidationStudy)->newFromBuilder($event->attribute_changes['old'] ?? []);
                if ($old->lab_id !== $method->lab_id || $old->validation_id !== $method->id || (! $old->readings && ! $old->judged)) {
                    return null;
                }
                $protocol = $plans->get($old->confirmed_version);
                $criteria = collect($protocol['studies'] ?? [])->firstWhere('id', $old->id);
                if ($criteria) {
                    $old->fill(Arr::only($criteria, MethodValidationStudy::CRITERIA));
                }
                $restricted = MethodValidationEvidence::restricted($reader, $old->material_use_id, $old->control_evidence);

                return [
                    'id' => $event->id, 'study' => $old->id, 'version' => $old->confirmed_version, 'name' => $old->label(),
                    'unit' => $protocol['scope']['unit'] ?? null, ...$old->only(MethodValidationStudy::CRITERIA),
                    'result' => MethodValidationEvidence::visibleResult($old->result(), $restricted), 'date' => $old->performed_at?->toDateString(),
                    'reason' => data_get($event->attribute_changes, 'attributes.change_reason'),
                    'links' => $restricted ? [] : $this->links($old->material_evidence, $old->control_evidence),
                    'readings' => $restricted ? null : $old->readings, 'notes' => $restricted ? null : $old->notes, 'restricted' => $restricted,
                ];
            })->filter()->groupBy('study');
    }
}
