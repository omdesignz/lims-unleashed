<?php

namespace App\Services;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\User;
use App\Support\MethodValidationCalculation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class MethodValidationWorkflow
{
    public function __construct(
        private readonly MethodValidationEvidence $evidence,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    /** @return array<int|string,mixed> */
    public static function relations(int $lab, bool $lock = false): array
    {
        return [
            'parameter:id,name,code,active', 'approvedBy:id,name', 'responsible:id,name',
            'budget' => fn ($q) => $q->where('lab_id', $lab)->when($lock, fn ($rows) => $rows->lockForUpdate()),
            'studies' => fn ($q) => $q->where('lab_id', $lab)->when($lock, fn ($rows) => $rows->lockForUpdate())
                ->with([
                    'performedBy:id,name',
                    'materialUse' => fn ($uses) => $uses->where('lab_id', $lab)->when($lock, fn ($rows) => $rows->lockForUpdate())
                        ->with(['reversal', 'batch', 'materialCertificate.batch']),
                ]),
        ];
    }

    /** @param array<string,mixed> $values */
    public static function validateBounds(array $values, string $prefix = ''): void
    {
        $min = $values['limit_min'] ?? null;
        $max = $values['limit_max'] ?? null;
        $name = $values['characteristic'];
        $error = match (true) {
            $min !== null && $max !== null && (float) $min > (float) $max => 'O máximo não pode ser menor do que o mínimo.',
            $name === 'linearity' && ($max !== null || ($min !== null && ($min < 0 || $min > 1))) => 'O mínimo de r² deve estar entre 0 e 1.',
            $name === 'linearity' && ($values['minimum_count'] ?? 3) < 3 => 'Indique pelo menos três pontos.',
            $name === 'linearity' && ($values['minimum_count'] ?? 3) > 200 => 'O plano admite até 200 pontos.',
            in_array($name, ['repeatability', 'intermediate_precision', 'detection_limit'], true)
                && ($min !== null || ($max !== null && $max < 0)) => 'Indique apenas um máximo não negativo.',
            in_array($name, MethodValidationCalculation::JUDGED, true)
                && ($min !== null || $max !== null || isset($values['minimum_count'])) => 'Use um critério escrito para uma avaliação qualitativa.',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages([$prefix.'criteria' => $error]);
        }
    }

    public static function criterionIssue(MethodValidationStudy $study): ?string
    {
        return match (true) {
            $study->qualitative() => blank($study->criterion) ? 'Descreva como avaliar o cumprimento.' : null,
            $study->characteristic === 'trueness' && ($study->limit_min === null || $study->limit_max === null) => 'Indique os dois limites de recuperação.',
            $study->characteristic === 'linearity' && $study->limit_min === null => 'Indique o mínimo de r².',
            $study->limit_min === null && $study->limit_max === null => 'Defina o critério de aceitação.',
            default => null,
        };
    }

    /** @return list<string> */
    public function planIssues(MethodValidation $method, ?Collection $eligibleIds = null): array
    {
        $issues = [];
        foreach (['method' => 'Identifique o método.', 'requirements' => 'Descreva o uso previsto e os requisitos.',
            'responsible_id' => 'Escolha o responsável.', 'plan_due_at' => 'Defina o prazo do estudo.'] as $field => $message) {
            if (blank($method->$field)) {
                $issues[] = $message;
            }
        }
        if ($method->plan_due_at?->lt(today())) {
            $issues[] = 'Actualize o prazo do plano.';
        }
        if ($method->responsible_id && ! ($eligibleIds?->contains($method->responsible_id)
            ?? $this->ownership->eligibleUsers($method->lab_id)->whereKey($method->responsible_id)->exists())) {
            $issues[] = 'Escolha um responsável activo neste laboratório.';
        }
        if ($method->parameter_id && ! $method->parameter?->active) {
            $issues[] = 'O parâmetro deixou de estar activo.';
        }
        if ($method->uncertainty_max !== null && ! $method->parameter_id) {
            $issues[] = 'Escolha o parâmetro para comparar a incerteza.';
        }
        if (! $method->unit && ($method->uncertainty_max !== null || $method->studies->contains(fn (MethodValidationStudy $study): bool => ! $study->qualitative()))) {
            $issues[] = 'Indique a unidade do método.';
        }
        if ($method->studies->isEmpty()) {
            $issues[] = 'Acrescente uma característica ao plano.';
        }
        foreach ($method->studies as $study) {
            if ($issue = self::criterionIssue($study)) {
                $issues[] = $study->label().' · '.$issue;
            }
        }

        return $issues;
    }

    /** @return array<string,mixed> */
    public static function protocol(MethodValidation $method): array
    {
        return [
            'scope' => Arr::only($method->attributesToArray(), MethodValidation::SCOPE),
            'studies' => $method->studies->map(fn (MethodValidationStudy $study): array => $study->only(['id', ...MethodValidationStudy::CRITERIA]))->all(),
        ];
    }

    /** The signed result includes every criterion and source. Manual reference provenance and qualitative judgments are part of the evidence. */
    public static function signature(MethodValidation $method): string
    {
        return MethodValidationEvidence::signature([
            $method->id, $method->lab_id, $method->plan_version, self::protocol($method), $method->budget_snapshot,
            $method->studies->map(function (MethodValidationStudy $study): array {
                $data = Arr::only($study->attributesToArray(), MethodValidationStudy::OBSERVATIONS);

                return [$study->id, $study->notesAreEvidence() ? $data : Arr::except($data, 'notes'), $study->result()];
            })->all(),
        ]);
    }

    /** @return list<string> */
    private function resultIssues(MethodValidationStudy $study, int $version, ?bool $meets): array
    {
        $issues = [];
        if ($study->confirmed_version !== $version || ! $study->performed_at || ! $study->performed_by_id) {
            $issues[] = $study->confirmed_version ? 'Reconfirme os resultados para esta versão.' : 'Registe os resultados e o executante.';
        } elseif ($meets === null) {
            $issues[] = 'Falta concluir a avaliação.';
        } elseif (! $meets) {
            $issues[] = 'Não cumpre o critério de aceitação.';
        }
        if ($study->confirmed_version && $study->qualitative() && blank($study->notes)) {
            $issues[] = 'Falta a fundamentação do parecer.';
        }
        if ($study->confirmed_version && $study->characteristic === 'trueness' && ! $study->material_use_id && blank($study->notes)) {
            $issues[] = 'Identifique a origem do valor de referência nas notas.';
        }

        return $issues;
    }

    /** @return array<string,mixed> */
    public function assess(MethodValidation $method, bool $lock = false, array $ancestors = [], ?Collection $eligibleIds = null): array
    {
        $legacy = $method->status === MethodValidation::APPROVED && ! $method->plan_version;
        $planning = $method->status === MethodValidation::DRAFT;
        $issues = $planning ? $this->planIssues($method, $eligibleIds) : [];
        $sources = [];
        $checks = [];
        $signature = $planning || $legacy ? null : self::signature($method);
        if (! $planning && ! $legacy) {
            if (data_get($method->plan, 'protocol') != self::protocol($method)) {
                $issues[] = 'O âmbito ou os critérios mudaram. Reveja o plano.';
            }
            if ($method->parameter_id && ! $method->parameter?->active) {
                $issues[] = 'O parâmetro deixou de estar activo.';
            }
            if ($method->studies->isEmpty()) {
                $issues[] = 'Faltam as características do estudo.';
            }
            if (in_array($method->status, [MethodValidation::SUBMITTED, MethodValidation::APPROVED], true)
                && (data_get($method->submission, 'signature') !== $signature || data_get($method->submission, 'conclusion') !== $method->conclusion)) {
                $issues[] = 'O estudo mudou depois da submissão. Volte a verificar os resultados.';
            }
            if ($method->status === MethodValidation::APPROVED && (
                ($method->approval['version'] ?? null) !== $method->plan_version
                || ($method->approval['submission'] ?? null) != $method->submission
                || ($method->approval['plan'] ?? null) != $method->plan
                || ($method->approval['id'] ?? null) !== $method->approved_by_id
                || ($method->approval['at'] ?? null) !== $method->approved_at?->toIso8601String()
                || ($method->approval['due'] ?? null) !== $method->review_due_at?->toDateString()
            )) {
                $issues[] = 'A decisão registada já não coincide com a aprovação. Reveja o estudo.';
            }
        }
        foreach ($method->studies as $study) {
            $result = $study->result();
            $links = $this->evidence->issues($method, $study, $lock);
            $problems = $planning || $legacy ? [] : $this->resultIssues($study, $method->plan_version, $result['meets']);
            if ($links['material']) {
                $problems[] = 'Reveja o consumo e o certificado do material de referência.';
            }
            if ($links['controls']) {
                $problems[] = 'A evidência do CQ interno mudou. Confirme a decisão e as leituras.';
            }
            if (! $planning) {
                foreach ($problems as $problem) {
                    $issues[] = $study->label().' · '.$problem;
                }
            }
            $sources[$study->id] = $links;
            $checks[$study->id] = [
                'result' => $result, 'problems' => $problems, 'criterion_issue' => self::criterionIssue($study),
                'confirmed' => $legacy || ($method->plan_version > 0 && $method->plan_version === $study->confirmed_version),
            ];
        }
        $budget = $this->evidence->budgetBlock($method, $lock, $ancestors);
        if (! $planning && $budget) {
            $issues[] = $budget;
        }
        $late = $method->status === MethodValidation::APPROVED
            ? (bool) $method->review_due_at?->lt(today()) : (bool) $method->plan_due_at?->lt(today());
        $stage = match (true) {
            $method->trashed() => 'archived',
            $method->status === MethodValidation::APPROVED => $issues || $late ? 'review' : 'approved',
            $planning => 'draft',
            $method->status === MethodValidation::SUBMITTED => 'submitted',
            collect($checks)->contains(fn (array $row): bool => $row['confirmed'] && $row['result']['meets'] === false) => 'failed',
            $method->status === MethodValidation::RETURNED => 'returned',
            default => 'running',
        };

        return [
            'stage' => $stage, 'late' => ! $method->trashed() && $late, 'issues' => $issues, 'signature' => $signature,
            'sources' => $sources, 'checks' => $checks, 'budget_issue' => $budget,
        ];
    }

    public function independent(MethodValidation $method, User $actor): bool
    {
        if ($method->status !== MethodValidation::SUBMITTED || data_get($method->submission, 'id') !== $actor->id) {
            return false;
        }

        return $this->ownership->eligibleUsers($method->lab_id)->whereKeyNot($actor->id)->with(['roles', 'permissions'])->get()
            ->contains(fn (User $other): bool => $other->can(MethodValidation::MANAGE) && MethodValidationEvidence::canInspect($method, $other));
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed> */
    public function card(MethodValidation $method, array $state): array
    {
        return [
            ...$method->only(['id', 'title', 'kind', 'method', 'matrix', 'unit', 'range_min', 'range_max', 'status', 'plan_version']),
            'archived_at' => $method->deleted_at?->toIso8601String(),
            'reference' => $method->reference(), 'parameter' => $method->parameter?->only(['id', 'name', 'code']),
            'responsible' => $method->responsible?->name, 'stage' => $state['stage'], 'late' => $state['late'],
            'attention' => ! empty($state['issues']), 'plan_due_at' => $method->plan_due_at?->toDateString(),
            'approved_at' => $method->approved_at?->toIso8601String(), 'approved_by' => $method->approvedBy?->name,
            'review_due_at' => $method->review_due_at?->toDateString(), 'review_late' => (bool) $method->review_due_at?->lt(today()),
            'progress' => $method->studies->map(function (MethodValidationStudy $study) use ($state, $method): array {
                $row = $state['checks'][$study->id];

                return [
                    'id' => $study->id, 'name' => $study->label(), 'planned' => ! $row['criterion_issue'],
                    'meets' => $row['confirmed'] && $method->status !== MethodValidation::DRAFT ? $row['result']['meets'] : null,
                ];
            }),
        ];
    }
}
