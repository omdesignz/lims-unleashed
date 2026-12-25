<?php

namespace App\Actions;

use App\Http\Requests\MethodValidationRequest;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\User;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\MethodValidationEvidence;
use App\Services\MethodValidationWorkflow;
use App\Services\SampleLaboratoryAccess;
use App\Support\QualityRecords;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManageMethodValidation
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowMutationAccess $permissions,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
        private readonly MethodValidationWorkflow $workflow,
        private readonly MethodValidationEvidence $evidence,
    ) {}

    private function actor(MethodValidationRequest $request, int $lab): User
    {
        abort_if(session()->has('impersonate') || $lab !== (int) $request->validated('context_lab_id'), 403);

        return $this->permissions->operator($request->user()->id, $lab, MethodValidation::MANAGE);
    }

    /** @param callable(User,int):mixed $operation */
    private function transact(MethodValidationRequest $request, callable $operation): mixed
    {
        return DB::transaction(function () use ($request, $operation): mixed {
            $lab = $this->access->activeLabId();
            $actor = $this->actor($request, $lab);
            $result = $operation($actor, $lab);
            $this->actor($request, $lab);

            return $result;
        });
    }

    public function create(MethodValidationRequest $request): MethodValidation
    {
        return $this->transact($request, function (User $actor, int $lab) use ($request): MethodValidation {
            $values = $request->values();
            $description = 'Abriu o plano do método';
            if (isset($values['template_id'])) {
                $template = MethodValidation::where('lab_id', $lab)->lockForUpdate()->findOrFail($values['template_id']);
                if (! hash_equals($template->revision(), $values['template_revision'])) {
                    throw ValidationException::withMessages(['template_revision' => 'O plano de origem mudou. Volte a abri-lo antes de copiar os critérios.']);
                }
                $description .= ' a partir de '.$template->reference().match (true) {
                    $template->status === MethodValidation::DRAFT => ' (plano em preparação)',
                    $template->plan_version > 0 => ' v'.$template->plan_version,
                    default => '',
                };
            }
            $method = $this->records->create($request, MethodValidation::class, [
                ...Arr::only($values, MethodValidation::SCOPE), 'created_by_id' => $actor->id,
            ], $description);
            foreach ($values['programme'] ?? [] as $index => $criteria) {
                MethodValidationWorkflow::validateBounds($criteria, "programme.$index.");
                $this->add($method, $request, $criteria);
            }

            return $method;
        });
    }

    private function planning(MethodValidation $method): void
    {
        if ($method->status !== MethodValidation::DRAFT) {
            throw ValidationException::withMessages(['workflow' => 'O plano está fechado. Registe o motivo da revisão antes de mudar o âmbito ou os critérios.']);
        }
    }

    /** @param array<string,mixed> $values */
    private function add(MethodValidation $method, MethodValidationRequest $request, array $values): void
    {
        $this->records->create($request, MethodValidationStudy::class, [
            ...Arr::only($values, MethodValidationStudy::CRITERIA), 'validation_id' => $method->id,
        ], 'Planeou uma característica do método');
    }

    public function archive(MethodValidationRequest $request, int $id): void
    {
        $this->transact($request, function (User $actor, int $lab) use ($request, $id): void {
            $this->records->archive($request, MethodValidation::class, $id, 'Arquivou o estudo', function (MethodValidation $method): void {
                if ($method->status === MethodValidation::SUBMITTED) {
                    throw ValidationException::withMessages(['workflow' => 'Conclua a revisão antes de arquivar.']);
                }
            });
        });
    }

    public function study(MethodValidationRequest $request, int $id, ?int $studyId, string $operation): void
    {
        $this->transact($request, function (User $actor, int $lab) use ($request, $id, $studyId, $operation): void {
            $method = MethodValidation::where('lab_id', $lab)->lockForUpdate()->findOrFail($id);
            if (! hash_equals($method->revision(), $request->validated('parent_revision'))) {
                throw ValidationException::withMessages(['parent_revision' => 'O estudo mudou. Actualize a ficha para continuar.']);
            }
            $study = $studyId ? $method->studies()->where('lab_id', $lab)->lockForUpdate()->findOrFail($studyId) : null;
            if ($study && ! hash_equals($study->revision(), $request->validated('revision'))) {
                throw ValidationException::withMessages(['revision' => 'A característica mudou. Reabra a versão actual.']);
            }
            if ($study && in_array($operation, ['remove', 'note'], true)) {
                abort_if(MethodValidationEvidence::restricted($actor, $study->material_use_id, $study->control_evidence), 403);
            }
            $values = $request->values();
            if (in_array($operation, ['add', 'criteria', 'remove'], true)) {
                $this->planning($method);
                if ($operation !== 'remove') {
                    MethodValidationWorkflow::validateBounds($values);
                }
            }
            $label = $study?->label();
            if ($operation === 'add') {
                $this->add($method, $request, $values);
                $description = 'Acrescentou uma característica ao plano';
            } elseif ($operation === 'remove') {
                $this->records->archive($request, MethodValidationStudy::class, $studyId, 'Retirou a característica do plano');
                $description = 'Retirou do plano · '.$label;
            } else {
                $event = match ($operation) {
                    'criteria' => 'Revê o critério',
                    'record' => $study->confirmed_version ? 'Actualizou os resultados' : 'Registou os resultados',
                    'note' => 'Anotou a avaliação',
                };
                $description = $event.' · '.$label;
                $before = $study->revision();
                $this->records->amend($request, $study, $operation, $event, function (MethodValidationStudy $study) use ($method, $values, $actor, $operation): void {
                    if ($operation === 'record') {
                        $this->record($method, $study, $actor, $values);
                    } elseif ($operation === 'note') {
                        if ($study->notesAreEvidence() || $method->status !== MethodValidation::APPROVED) {
                            throw ValidationException::withMessages(['workflow' => 'Reabra o estudo para modificar a avaliação.']);
                        }
                        $study->notes = $values['notes'];
                    } else {
                        $study->fill(Arr::only($values, MethodValidationStudy::CRITERIA));
                        if ($study->isDirty('characteristic') && ($study->confirmed_version || $study->readings || $study->judged)) {
                            throw ValidationException::withMessages(['characteristic' => 'Mantenha a identificação dos resultados anteriores. Acrescente outra característica.']);
                        }
                    }
                });
                if ($before === $study->revision()) {
                    return;
                }
            }
            $this->records->amend($request, $method, 'study_'.$operation, $description, function (MethodValidation $parent): void {
                $parent->study_version++;
            });
        });
    }

    /** @param array<string,mixed> $values */
    private function record(MethodValidation $method, MethodValidationStudy $study, User $actor, array $values): void
    {
        if (! $method->takingResults()) {
            throw ValidationException::withMessages(['workflow' => 'Confirme o plano antes de registar resultados. Uma submissão ou aprovação fica fechada.']);
        }
        if (($study->confirmed_version || $study->readings || $study->judged) && blank($values['change_reason'] ?? null)) {
            throw ValidationException::withMessages(['change_reason' => 'Justifique a substituição ou reconfirmação dos resultados.']);
        }
        $performer = $this->ownership->eligibleUsers($method->lab_id)->lockForUpdate()->find($values['performed_by_id']);
        if (! $performer) {
            throw ValidationException::withMessages(['performed_by_id' => 'Escolha um executante activo no laboratório.']);
        }
        if ($study->qualitative() && (empty($values['judged']) || blank($values['notes'] ?? null) || ! empty($values['readings']))) {
            throw ValidationException::withMessages(['notes' => 'Registe o parecer e justifique-o com as observações efectuadas.']);
        }
        $study->fill([
            'readings' => $study->qualitative() ? null : ($values['readings'] ?? null),
            'judged' => $study->qualitative() ? $values['judged'] : null,
            'notes' => $values['notes'] ?? null, 'performed_by_id' => $performer->id, 'performed_at' => $values['performed_at'],
        ]);
        $this->evidence->record($method, $study, $actor, $performer, $values);
        if (! $study->qualitative() && ! $study->readings) {
            throw ValidationException::withMessages(['readings' => 'Registe as leituras ou importe os resultados do controlo interno.']);
        }
        if (in_array($study->result()['issue'], ['invalid_pairs', 'invalid_scale', 'no_reference'], true)) {
            throw ValidationException::withMessages(['readings' => 'Confira a escala, o valor de referência e o número de colunas.']);
        }
        if ($study->characteristic === 'trueness' && $study->reference_uncertainty === null) {
            throw ValidationException::withMessages(['reference_uncertainty' => 'Indique a incerteza-padrão da referência.']);
        }
        $study->confirmed_version = $method->plan_version;
        $study->change_reason = $values['change_reason'] ?? null;
    }

    public function change(MethodValidationRequest $request, int $id, string $event, string $description): void
    {
        $this->transact($request, function (User $actor, int $lab) use ($request, $id, $event, $description): void {
            $this->records->change($request, MethodValidation::class, $id, $event, $description, function (MethodValidation $method) use ($request, $actor, $event, $lab): void {
                $method->load(MethodValidationWorkflow::relations($lab, true));
                $data = $request->values();
                if ($event === 'updated') {
                    $this->planning($method);
                    $method->fill(Arr::only($data, MethodValidation::SCOPE));
                    if ($method->uncertainty_max === null) {
                        $method->uncertainty_expression = null;
                    } elseif (blank($method->uncertainty_expression)) {
                        throw ValidationException::withMessages(['uncertainty_expression' => 'Indique como se expressa a incerteza máxima.']);
                    }
                    if ($method->range_min !== null && $method->range_max !== null && $method->range_min > $method->range_max) {
                        throw ValidationException::withMessages(['range_max' => 'O fim do intervalo não pode ser menor do que o início.']);
                    }
                    if ($method->isDirty(['parameter_id', 'method', 'matrix', 'unit', 'range_min', 'range_max'])) {
                        $method->budget_id = null;
                        $method->budget_snapshot = null;
                    }

                    return;
                }
                $this->transition($event, $method, $actor, $data);
            });
        });
    }

    /** @param array<string,mixed> $data */
    private function transition(string $event, MethodValidation $method, User $actor, array $data): void
    {
        $allowed = match ($event) {
            'start' => $method->status === MethodValidation::DRAFT,
            'budget', 'submit' => $method->takingResults(),
            'approve', 'return' => $method->status === MethodValidation::SUBMITTED,
            'replan' => $method->takingResults() || $method->status === MethodValidation::APPROVED,
        };
        if (! $allowed) {
            throw ValidationException::withMessages(['workflow' => 'Esta decisão não está disponível na fase actual do estudo.']);
        }
        $now = now();
        $stamp = ['id' => $actor->id, 'by' => $actor->name, 'at' => $now->toIso8601String()];
        if ($event === 'budget') {
            $this->evidence->linkBudget($method, $actor, $data);

            return;
        }
        if ($event === 'start') {
            if ($errors = $this->workflow->planIssues($method)) {
                throw ValidationException::withMessages(['plan' => implode(' ', $errors)]);
            }
            foreach ($method->studies as $row) {
                MethodValidationWorkflow::validateBounds($row->only(MethodValidationStudy::CRITERIA));
            }
            $method->plan_version++;
            $method->plan = [...$stamp, 'version' => $method->plan_version, 'protocol' => MethodValidationWorkflow::protocol($method)];
            $method->status = MethodValidation::RUNNING;

            return;
        }
        if ($event === 'replan') {
            $method->status = MethodValidation::DRAFT;
            $method->workflow_note = $data['reason'];
            $method->approved_by_id = null;
            $method->approved_at = null;
            $method->review_due_at = null;
            $method->submission = null;
            $method->conclusion = null;

            return;
        }
        if ($event === 'return') {
            $method->status = MethodValidation::RETURNED;
            $method->workflow_note = $data['reason'];

            return;
        }
        abort_unless(MethodValidationEvidence::canInspect($method, $actor), 403);
        $assessment = $this->workflow->assess($method, true);
        if ($assessment['issues']) {
            throw ValidationException::withMessages(['approval' => implode(' ', $assessment['issues'])]);
        }
        if ($event === 'submit') {
            $method->submission = [...$stamp, 'signature' => $assessment['signature'], 'conclusion' => $data['conclusion']];
            $method->conclusion = $data['conclusion'];
            $method->status = MethodValidation::SUBMITTED;

            return;
        }
        if ($this->workflow->independent($method, $actor)) {
            throw ValidationException::withMessages(['approval' => 'Outro responsável autorizado deve confirmar a avaliação.']);
        }
        $method->approval = [
            ...$stamp, 'version' => $method->plan_version, 'note' => $data['review_note'], 'due' => $data['review_due_at'],
            'submission' => $method->submission, 'plan' => $method->plan, 'budget' => $method->budget_snapshot,
            'results' => $method->studies->map(fn (MethodValidationStudy $study): array => [
                ...Arr::only($study->attributesToArray(), ['id', ...MethodValidationStudy::OBSERVATIONS]),
                'result' => $study->result(),
            ])->all(),
        ];
        $method->fill(['status' => MethodValidation::APPROVED, 'review_due_at' => $data['review_due_at'],
            'approved_by_id' => $actor->id, 'approved_at' => $now]);
    }
}
