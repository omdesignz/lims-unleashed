<?php

namespace App\Services;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\Parameter;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Support\MethodValidationCalculation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class MethodValidationRegister
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly MethodValidationWorkflow $workflow,
        private readonly MethodValidationEvidence $evidence,
        private readonly MethodValidationHistory $history,
    ) {}

    /** @return array<string,mixed> */
    public function shared(int $lab, User $reader): array
    {
        $manage = $reader->can(MethodValidation::MANAGE) && ! session()->has('impersonate');

        return [
            'canManage' => $manage, 'labId' => $lab, 'today' => today()->toDateString(),
            'characteristics' => MethodValidationCalculation::CHARACTERISTICS, 'kinds' => MethodValidation::KINDS,
            'starters' => MethodValidation::STARTERS, 'expressions' => UncertaintyBudget::EXPRESSIONS,
            ...($manage || $reader->can(UncertaintyBudget::MANAGE) ? [
                'parameters' => Parameter::where('active', true)->orderBy('name')->get(['id', 'name', 'code']),
            ] : []),
            ...($manage ? [
                'people' => $this->ownership->eligibleUsers($lab)->orderBy('name')->get(['id', 'name']),
                'actorId' => $reader->id,
            ] : []),
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    public function cards(int $lab, bool $archive = false): Collection
    {
        $methods = MethodValidation::where('lab_id', $lab)->when($archive, fn ($records) => $records->onlyTrashed())->with(MethodValidationWorkflow::relations($lab))->latest('id')->get();
        $owners = $methods->where('status', MethodValidation::DRAFT)->pluck('responsible_id')->filter()->unique();
        $eligible = $owners->isEmpty() ? collect() : $this->ownership->eligibleUsers($lab)->whereKey($owners->all())->pluck('users.id');

        return $methods->map(fn (MethodValidation $method): array => $this->workflow->card($method, $this->workflow->assess($method, eligibleIds: $eligible)));
    }

    /** @return array<string,mixed> */
    public function dossier(MethodValidation $method, User $reader, int $candidateId = 0): array
    {
        $state = $this->workflow->assess($method);
        $access = MethodValidationEvidence::access($reader);
        if ($method->trashed()) {
            $access['newBudget'] = false;
        }
        $independent = $reader->can(MethodValidation::MANAGE) && $this->workflow->independent($method, $reader);
        $prior = $this->history->previous($method, $reader);
        $approval = Arr::only($method->approval ?? [], ['at', 'by', 'note', 'due', 'version']);
        $budget = $access['budgets'] && $method->budget_id ? [
            ...$method->budget_snapshot, 'url' => $method->budget ? route('uncertainty-budgets.show', $method->budget_id) : null,
        ] : null;

        return [
            'validation' => [
                ...$this->workflow->card($method, $state),
                ...$method->only(['lab_id', 'parameter_id', 'requirements', 'responsible_id', 'conclusion', 'workflow_note', 'uncertainty_max', 'uncertainty_expression']),
                'revision' => $method->revision(), 'plan' => Arr::only($method->plan ?? [], ['version', 'by', 'at']) + ['by' => null, 'at' => null],
                'submission' => Arr::only($method->submission ?? [], ['by', 'at']) + ['by' => null, 'at' => null], 'approval' => $approval + ['by' => null, 'at' => null],
                'issues' => $state['issues'], 'budget_issue' => $state['budget_issue'], 'budget' => $budget,
                'candidateBudget' => ! $method->trashed() && $access['budgets'] && $reader->can(MethodValidation::MANAGE) && $method->takingResults() && $candidateId && $method->budget_id !== $candidateId
                    ? $this->evidence->candidate($method, $candidateId) : null,
                'dependentBudgets' => $access['budgets'] ? MethodValidationContributions::dependents($method) : [],
                'has_budget' => (bool) $method->budget_id, 'canInspect' => MethodValidationEvidence::canInspect($method, $reader),
                'independent' => $independent,
                'earliest_review_date' => today()->addDay()->toDateString(),
                'self_review' => ! $independent && $method->status === MethodValidation::SUBMITTED && ($method->submission['id'] ?? null) === $reader->id,
                'approved_by_submitter' => $method->approvedBySubmitter(),
            ],
            'studies' => $method->studies->map(function (MethodValidationStudy $study) use ($state, $reader, $prior): array {
                $sources = $this->evidence->links($study, $reader, $state['sources'][$study->id]);

                return [
                    ...$study->only(['id', ...MethodValidationStudy::CRITERIA, 'judged', 'performed_by_id', 'confirmed_version', 'from_controls', 'change_reason']),
                    'canAnnotate' => ! $study->notesAreEvidence() && ! $sources['restricted'],
                    'readings' => $sources['restricted'] ? null : $study->readings,
                    'notes' => $sources['restricted'] ? null : $study->notes,
                    'reference_value' => $sources['restricted'] ? null : $study->reference_value,
                    'reference_uncertainty' => $sources['restricted'] ? null : $study->reference_uncertainty,
                    'performed_at' => $study->performed_at?->toDateString(), 'performed_by' => $study->performedBy?->name,
                    'revision' => $study->revision(), ...$state['checks'][$study->id], ...$sources,
                    'result' => MethodValidationEvidence::visibleResult($state['checks'][$study->id]['result'], $sources['restricted']),
                    'previous' => $prior->get($study->id, []),
                ];
            }),
            'access' => $access,
            'suggested' => array_values(array_diff(MethodValidation::STARTERS[$method->kind], $method->studies->pluck('characteristic')->all())),
            'history' => $this->history->events($method),
            'priorApprovals' => $this->history->approvals($method, $reader),
        ];
    }
}
