<?php

namespace App\Services;

use App\Models\ISOActivityLog;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class UncertaintyBudgetWorkflow
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly UncertaintyControls $controls) {}

    /** @return array<string,mixed> */
    public static function approvedScope(UncertaintyBudget $budget): array
    {
        return $budget->approval['scope'] ?? $budget->only(UncertaintyBudget::SCOPE);
    }

    /** The identity of a released version stays unchanged while its successor is prepared. */
    public static function stamp(UncertaintyBudget $budget): string
    {
        return MethodValidationEvidence::signature([
            $budget->lab_id, $budget->id, $budget->approval_version, $budget->approved_at?->toIso8601String(),
            self::approvedScope($budget), $budget->approved_result, $budget->approval['digest'] ?? null,
        ]);
    }

    /** @param array<string,mixed> $record */
    private static function digest(UncertaintyBudget $budget, array $record): string
    {
        return MethodValidationEvidence::signature([$budget->lab_id, $budget->id, Arr::except($record, 'digest')]);
    }

    private static function signature(UncertaintyBudget $budget): string
    {
        return MethodValidationEvidence::signature([
            $budget->only(['id', 'lab_id', 'sources_version', ...UncertaintyBudget::SCOPE]),
            $budget->sources->map(fn (UncertaintySource $source): string => $source->revision())->values()->all(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    private static function sources(UncertaintyBudget $budget): array
    {
        self::loadEquipment($budget);
        $components = collect($budget->evaluate()['components'])->keyBy('id');

        return $budget->sources->map(fn (UncertaintySource $source): array => [
            ...$source->only(['title', 'source_type', 'is_active', 'evidence', 'estimation_method', 'readings_per_result', 'replicates',
                'inventory_item_id', 'method_study_id', 'control_key', ...UncertaintySource::FIGURES]),
            'equipment' => $source->inventory_item_id ? $source->inventoryItem?->name : null, 'component' => $components->get($source->id), 'method_version' => $source->method_snapshot['version'] ?? null,
        ])->all();
    }

    private static function loadEquipment(UncertaintyBudget $budget): void
    {
        $budget->sources->whereNotNull('inventory_item_id')->loadMissing([
            'inventoryItem' => fn ($items) => $items->where('lab_id', $budget->lab_id)->select('id', 'name', 'code'),
        ]);
    }

    /** @param list<int> $ancestors
     * @return array{issue:?string,method_review:bool,control_review:bool,due:?string} */
    public function release(UncertaintyBudget $budget, bool $lock = false, array $ancestors = []): array
    {
        $signed = $budget->approval;
        if ($signed && ! hash_equals(self::digest($budget, $signed), $signed['digest'] ?? '')) {
            return ['issue' => 'Os dados diferem da versão aprovada.', 'method_review' => false, 'control_review' => false, 'due' => null];
        }
        $due = $signed['due'] ?? $budget->review_due_at?->toDateString();
        $method = false;
        $control = false;
        if ($budget->approved_result && $budget->approved_at) {
            $method = in_array($budget->id, $ancestors, true)
                || (bool) MethodValidationContributions::changed($budget->approved_studies, $budget->lab_id, null, [...$ancestors, $budget->id], $lock);
            if ($signed['controls'] ?? []) {
                $scope = clone $budget;
                $scope->forceFill(self::approvedScope($budget));
                $control = (bool) $this->controls->changed($scope, $signed['controls'], $lock);
            }
        }

        $issue = match (true) {
            $budget->trashed() => 'Orçamento arquivado.',
            ! $budget->approved_at || ! $budget->approved_result => 'Aguarda aprovação do orçamento.',
            (bool) $budget->withdrawal => 'A utilização desta versão foi suspensa pelo laboratório.',
            $method => 'Uma fonte do orçamento requer revisão ou depende deste estudo.',
            $control => 'Reveja as evidências de controlo interno que sustentam esta versão.',
            $due && $due < today()->toDateString() => 'A revisão do orçamento está em atraso.',
            ! $signed && ($budget->approval_version || $budget->status !== UncertaintyBudget::APPROVED) => 'Confirme o âmbito da aprovação anterior.',
            $signed && (
                $signed['version'] !== $budget->approval_version || $signed['id'] !== $budget->approved_by_id
                || $signed['at'] !== $budget->approved_at->toIso8601String() || $signed['result'] != $budget->approved_result
                || ($signed['studies'] ?: null) != $budget->approved_studies
                || ($budget->status === UncertaintyBudget::APPROVED && (
                    $due !== $budget->review_due_at?->toDateString() || $signed['submission'] != $budget->submission
                    || ! hash_equals($signed['signature'], self::signature($budget))
                ))
            ) => 'Os dados diferem da versão aprovada.',
            default => null,
        };

        return ['issue' => $issue, 'method_review' => $method, 'control_review' => $control, 'due' => $due];
    }

    /** @return array<string,mixed> */
    public function assess(UncertaintyBudget $budget, bool $lock = false): array
    {
        $result = $budget->evaluate();
        $methods = MethodValidationContributions::snapshots($budget);
        $controls = UncertaintyControls::snapshots($budget);
        $studies = MethodValidationContributions::changed($methods, $budget->lab_id, $budget, [], $lock);
        $changed = $this->controls->changed($budget, $controls, $lock);
        $problems = [];
        if ($studies) {
            $problems[] = 'Reveja as contribuições dos estudos assinalados.';
        }
        if ($changed) {
            $problems[] = 'Substitua as fontes de controlo interno assinaladas.';
        }
        if (self::overlappingReadings($budget)) {
            $problems[] = 'As mesmas leituras de controlo contribuem mais de uma vez para a precisão ou para o viés. Desactive a fonte repetida.';
        }
        if (! count($result['components'])) {
            $problems[] = 'Acrescente pelo menos uma fonte activa.';
        } elseif (in_array('unit_changed', array_column($result['components'], 'issue'), true)) {
            $problems[] = 'A unidade do resultado mudou. Reveja as unidades e os coeficientes das fontes assinaladas.';
        } elseif ($result['missing']) {
            $problems[] = in_array('needs_level', array_column($result['components'], 'issue'), true)
                ? 'Indique um nível diferente de zero para combinar percentagens com valores absolutos.'
                : 'Quantifique as fontes activas ou desactive as que não se aplicam.';
        } elseif ($result['reported'] === null) {
            $problems[] = 'Indique o nível do cálculo ou altere a forma de expressão da incerteza.';
        } elseif ($result['reported'] <= 0) {
            $problems[] = 'A incerteza expandida deve ser positiva. Reveja os valores das fontes.';
        }
        if (blank($budget->unit) && ($result['basis'] === 'absolute' || $budget->parameter_id)) {
            $problems[] = 'Indique a unidade do resultado.';
        }
        if ($budget->level !== null && (($budget->range_min !== null && $budget->level < $budget->range_min)
            || ($budget->range_max !== null && $budget->level > $budget->range_max))) {
            $problems[] = 'O nível de cálculo fica fora do intervalo de aplicação.';
        }
        if ($budget->parameter_id && ! $budget->parameter?->active) {
            $problems[] = 'Escolha um parâmetro activo.';
        }
        $missing = [];
        self::loadEquipment($budget);
        foreach ($budget->sources->where('is_active', true) as $source) {
            if ($source->inventory_item_id && ! $source->inventoryItem) {
                $problems[] = 'O equipamento de «'.$source->title.'» não está disponível neste laboratório. Reveja a fonte.';
            }
            if ($source->lab_id !== $budget->lab_id || ($source->parameter_id && $source->parameter_id !== $budget->parameter_id)) {
                $problems[] = 'Confira o parâmetro de «'.$source->title.'».';
            }
            if ($source->distribution === 'normal' && ! $source->coverage_factor) {
                $problems[] = 'Indique o factor de expansão de «'.$source->title.'».';
            }
            if ($source->replicates && ! $source->readings_per_result) {
                $problems[] = 'Confirme o número de leituras por resultado em «'.$source->title.'».';
            }
            if (blank($source->evidence) && blank($source->estimation_method) && ! $source->replicates) {
                $missing[] = $source->title;
            }
        }
        if ($budget->status === UncertaintyBudget::SUBMITTED && (
            ! hash_equals($budget->submission['signature'] ?? '', self::signature($budget))
            || ! hash_equals($budget->submission['digest'] ?? '', self::digest($budget, $budget->submission ?? []))
        )) {
            $problems[] = 'As fontes, o âmbito ou a declaração mudaram após a submissão. Devolva para correcção.';
        }

        return [
            'method_issues' => $studies, 'control_issues' => $changed, 'problems' => array_values(array_unique($problems)),
            'undocumented' => $missing, 'result' => $result, 'studies' => $methods, 'controls' => $controls,
        ];
    }

    public static function overlappingReadings(UncertaintyBudget $budget): bool
    {
        $controls = UncertaintyControls::snapshots($budget);
        $studyIds = $budget->sources->where('is_active', true)->whereNotNull('method_study_id')->pluck('method_study_id');
        if ($studyIds->count() + count($controls) < 2) {
            return false;
        }
        $used = ['precision' => [], 'bias' => []];
        foreach ($controls as $snapshot) {
            if ($snapshot) {
                array_push($used[$snapshot['component']], ...$snapshot['results']);
            }
        }
        if ($studyIds->isNotEmpty()) {
            $studies = MethodValidationStudy::where('lab_id', $budget->lab_id)->whereKey($studyIds)
                ->where('from_controls', true)->get(['characteristic', 'control_evidence']);
            foreach ($studies as $study) {
                $component = $study->characteristic === 'trueness' ? 'bias' : 'precision';
                array_push($used[$component], ...collect($study->control_evidence)->pluck('results')->collapse()->pluck('id')->all());
            }
        }

        return count($used['precision']) !== count(array_unique($used['precision'])) || count($used['bias']) !== count(array_unique($used['bias']));
    }

    public static function canInspect(UncertaintyBudget $budget, User $reader): bool
    {
        $sources = $budget->sources->where('is_active', true);
        $sources->whereNotNull('method_study_id')->loadMissing('methodStudy:id,lab_id,material_use_id,control_evidence');
        foreach ($sources as $source) {
            if ($source->control_snapshot && ! UncertaintyControls::readable($source->control_snapshot, $reader)) {
                return false;
            }
            if ($source->method_study_id) {
                $study = $source->methodStudy;
                if (! $reader->canAny(MethodValidation::READ) || ! $study || $study->lab_id !== $budget->lab_id
                    || MethodValidationEvidence::restricted($reader, $study->material_use_id, $study->control_evidence)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function independent(UncertaintyBudget $budget, User $actor): bool
    {
        if ($budget->status !== UncertaintyBudget::SUBMITTED || ($budget->submission['id'] ?? null) !== $actor->id) {
            return false;
        }

        return $this->ownership->eligibleUsers($budget->lab_id)->whereKeyNot($actor->id)->with(['roles', 'permissions'])->get()
            ->contains(fn (User $other): bool => $other->can(UncertaintyBudget::MANAGE) && self::canInspect($budget, $other));
    }

    /** @param array<string,mixed> $values */
    public function decide(UncertaintyBudget $budget, User $actor, string $event, array $values): void
    {
        $now = now()->startOfSecond();
        $stamp = ['id' => $actor->id, 'by' => $actor->name, 'at' => $now->toIso8601String()];
        $submitted = $budget->status === UncertaintyBudget::SUBMITTED;
        if ($event === 'withdraw') {
            if (! $budget->approved_result || $budget->withdrawal) {
                throw ValidationException::withMessages(['workflow' => 'Não existe uma aprovação que possa suspender.']);
            }
            $budget->withdrawal = [...$stamp, 'reason' => $values['reason']];
            $budget->status = $submitted ? UncertaintyBudget::RETURNED : UncertaintyBudget::DRAFT;

            return;
        }
        if (($event === 'submit') === $submitted) {
            throw ValidationException::withMessages(['workflow' => $submitted ? 'Aguarde a decisão desta submissão.' : 'Submeta o orçamento para revisão antes de decidir.']);
        }
        if ($event === 'return') {
            $budget->status = UncertaintyBudget::RETURNED;
            $budget->feedback = [...$stamp, 'reason' => $values['reason']];

            return;
        }
        abort_unless(self::canInspect($budget, $actor), 403);
        $assessment = $this->assess($budget, true);
        if ($assessment['problems']) {
            throw ValidationException::withMessages(['approval' => implode(' ', $assessment['problems'])]);
        }
        $result = $assessment['result'];
        if ($event === 'submit') {
            if ($result['meets_target'] === false && blank($values['exception_reason'] ?? null)) {
                throw ValidationException::withMessages(['exception_reason' => 'Justifique o uso pretendido acima do máximo e as limitações aplicáveis.']);
            }
            if ($assessment['undocumented'] && blank($values['basis'] ?? null)) {
                throw ValidationException::withMessages(['basis' => 'Indique a origem das estimativas sem referência individual.']);
            }
            $submission = [
                ...$stamp, 'signature' => self::signature($budget), 'conclusion' => $values['conclusion'],
                'independent_sources' => true, 'basis' => $assessment['undocumented'] ? $values['basis'] : null,
                'exception_reason' => $result['meets_target'] === false ? $values['exception_reason'] : null,
            ];
            $budget->submission = [...$submission, 'digest' => self::digest($budget, $submission)];
            $budget->status = UncertaintyBudget::SUBMITTED;
            $budget->feedback = null;

            return;
        }
        if ($this->independent($budget, $actor)) {
            throw ValidationException::withMessages(['approval' => 'Outro responsável autorizado deve decidir sobre este orçamento.']);
        }
        $budget->approved_studies = $assessment['studies'] ?: null;
        $budget->approved_result = [
            ...Arr::only($result, ['absolute', 'relative', 'coverage_factor', 'degrees_of_freedom', 'combined', 'basis', 'meets_target']),
            ...$budget->only(['level', 'unit', 'expression', 'range_min', 'range_max']), 'sources' => count($result['components']),
        ];
        $budget->approval_version++;
        $approval = [
            ...$stamp, 'version' => $budget->approval_version, 'signature' => self::signature($budget), 'due' => $values['review_due_at'],
            'note' => $values['review_note'], 'submission' => $budget->submission, 'scope' => $budget->only(UncertaintyBudget::SCOPE),
            'controls' => $assessment['controls'], 'studies' => $assessment['studies'], 'result' => $budget->approved_result,
            'parameter' => $budget->parameter?->only(['name', 'code']), 'notes' => $budget->notes,
            'sources' => self::sources($budget), 'approved_by_submitter' => $actor->id === $budget->submission['id'],
        ];
        $budget->approval = [...$approval, 'digest' => self::digest($budget, $approval)];
        $budget->withdrawal = null;
        $budget->fill(['status' => UncertaintyBudget::APPROVED, 'review_due_at' => $values['review_due_at'],
            'approved_by_id' => $actor->id, 'approved_at' => $now]);
    }

    /** @return list<array<string,mixed>> */
    public function history(UncertaintyBudget $budget): array
    {
        return $budget->history()->where('event', 'approved')->get(['id', 'attribute_changes'])->map(function (ISOActivityLog $entry): ?array {
            $prior = (new UncertaintyBudget)->newFromBuilder($entry->attribute_changes['attributes'] ?? []);
            $decision = $prior->approval;
            if (! $decision || ! hash_equals(self::digest($prior, $decision), $decision['digest'] ?? '')) {
                return null;
            }

            return Arr::only($decision, ['by', 'at', 'version', 'due', 'scope', 'parameter', 'notes', 'note', 'submission', 'result', 'sources', 'approved_by_submitter']);
        })->filter()->values()->all();
    }

    /** A past edition uses the stored figures, source weights and labels, even if the draft or catalogue changed.
     * @return array<string,mixed>
     */
    public function document(UncertaintyBudget $budget, ?int $version): array
    {
        $versions = collect($this->history($budget));
        $current = $budget->approval_version;
        $edition = $version === null ? null : $versions->firstWhere('version', $version);
        abort_if($version !== null && ! $edition, 404);
        if (! $edition && $budget->status === UncertaintyBudget::APPROVED) {
            $edition = $versions->firstWhere('version', $current);
        }
        $superseded = $edition && $edition['version'] !== $current;
        $released = $this->release($budget);
        $scope = $edition['scope'] ?? $budget->only(UncertaintyBudget::SCOPE);
        $result = $edition ? [
            ...$edition['result'], 'reported' => $edition['result'][$scope['expression']], 'missing' => 0,
        ] : $budget->evaluate();
        $approved = $edition || $budget->status === UncertaintyBudget::APPROVED;
        $revision = $edition['version'] ?? ($approved ? $current : $current + 1);

        return [
            'budget' => $budget, 'scope' => $scope, 'result' => $result, 'approved' => $approved,
            'documentRevision' => $revision,
            'parameter' => $edition ? $edition['parameter'] : $budget->parameter?->only(['name', 'code']),
            'notes' => $edition ? $edition['notes'] : $budget->notes,
            'sources' => $edition['sources'] ?? self::sources($budget),
            'decision' => $edition ?? $budget->approval,
            'released' => ! $superseded && ! $released['issue'], 'superseded' => $superseded,
            'releaseIssue' => $superseded ? 'Versão substituída. Não aplicar a novos resultados.' : $released['issue'],
            'due' => $edition['due'] ?? $released['due'],
            'problems' => $edition ? [] : $this->assess($budget)['problems'],
            'versions' => $versions->where('version', '<', $edition['version'] ?? $current)->values()->all(),
        ];
    }
}
