<?php

namespace App\Actions;

use App\Models\ISOActivityLog;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\MethodValidationContributions;
use App\Services\UncertaintyBudgetWorkflow;
use App\Services\UncertaintyControls;
use App\Support\UncertaintyBudgetCalculation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManageUncertaintySource
{
    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access, private readonly UncertaintyControls $controls) {}

    /** @param array<string,mixed> $values */
    public function execute(int $lab, int $user, ?int $id, array $values, bool $archive): void
    {
        DB::transaction(function () use ($lab, $user, $id, $values, $archive): void {
            $actor = $this->access->operator($user, $lab, UncertaintySource::MANAGE);
            $source = $id ? UncertaintySource::where('lab_id', $lab)->lockForUpdate()->findOrFail($id)
                : new UncertaintySource(['lab_id' => $lab, 'is_active' => true]);
            $before = $source->getRawOriginal();
            $previous = $source->budget_id;
            $destination = array_key_exists('budget_id', $values) ? $values['budget_id'] : $previous;
            $keys = array_unique(array_filter([$previous, $destination]));
            if (($keys || $source->method_study_id || $source->control_key) && ! isset($values['context_lab_id'])) {
                throw ValidationException::withMessages(['context_lab_id' => 'Reabra a fonte no laboratório actual.']);
            }
            if ($id && ($keys || $source->method_study_id || $source->control_key || isset($values['revision']))
                && ! hash_equals($source->revision(), $values['revision'] ?? '')) {
                throw ValidationException::withMessages(['revision' => 'A fonte mudou. Reabra a versão actual.']);
            }
            $budgets = UncertaintyBudget::where('lab_id', $lab)->whereKey($keys)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($budgets->count() !== count($keys)) {
                throw ValidationException::withMessages(['budget_id' => 'O orçamento já não está disponível.']);
            }
            foreach ($budgets as $budget) {
                if ($budget->status === UncertaintyBudget::SUBMITTED) {
                    throw ValidationException::withMessages(['workflow' => 'As fontes não podem ser alteradas durante a revisão. Devolva primeiro o orçamento.']);
                }
                $field = $destination && $budget->id !== (int) $destination ? 'previous_budget_revision' : 'budget_revision';
                if (! hash_equals($budget->revision(), $values[$field] ?? '')) {
                    throw ValidationException::withMessages([isset($values['method_study_id']) ? 'study' : $field => 'O orçamento mudou. Confira a versão actual.']);
                }
            }

            if ($archive) {
                abort_unless($source->delete(), 409);
            } else {
                $source->fill(Arr::only($values, $source->getFillable()));
                $budget = $budgets->get($destination);
                MethodValidationContributions::sync($source, $actor, $values);
                $this->controls->sync($source, $actor, $values, $budget);
                if (! $source->method_study_id && ! $source->control_key && ($source->is_active || ! $source->exists
                    || $source->isDirty([...UncertaintySource::FIGURES, 'replicates', 'readings_per_result']))) {
                    $this->manual($source);
                    $this->units($source, $budget, $values);
                }
                if ($source->is_active && $source->sensitivity !== null && $source->sensitivity == 0.0) {
                    throw ValidationException::withMessages(['sensitivity' => 'Com sensibilidade zero, a fonte não conta. Desactive-a.']);
                }
                if ($source->is_active && $budget && $source->parameter_id && (int) $source->parameter_id !== $budget->parameter_id) {
                    throw ValidationException::withMessages(['budget_id' => 'O parâmetro da fonte não coincide com o do orçamento.']);
                }
                if ($id && ! $source->isDirty()) {
                    return;
                }
                abort_unless($source->save(), 409);
                $source->refresh();
                if ($source->is_active && $budget && ($source->method_study_id || $source->control_key)
                    && UncertaintyBudgetWorkflow::overlappingReadings($budget)) {
                    throw ValidationException::withMessages([
                        $source->method_study_id ? 'study' : 'control' => 'Estas leituras de controlo já contribuem para a mesma estimativa. Desactive a fonte anterior antes de a substituir.',
                    ]);
                }
            }
            [$event, $verb] = match (true) {
                $archive => ['archived', 'Arquivou'],
                $id !== null => ['updated', 'Actualizou'],
                default => ['created', 'Registou'],
            };
            ISOActivityLog::recordQualityChange($source, $actor, $event, $verb.' uma fonte de incerteza', $before);
            foreach ($budgets as $budget) {
                $budget->sourcesChanged($actor);
            }
            $this->access->operator($user, $lab, UncertaintySource::MANAGE);
        });
    }

    /** @param array<string,mixed> $values */
    private function units(UncertaintySource $source, ?UncertaintyBudget $budget, array $values): void
    {
        if ($source->is_relative) {
            $source->input_unit = null;
            $source->output_unit = null;

            return;
        }
        if (! $budget?->unit || ! $source->is_active) {
            return;
        }
        $source->input_unit ??= $source->getRawOriginal('input_unit') ?: $budget->unit;
        $different = ! UncertaintyBudgetCalculation::sameUnit($source->input_unit, $budget->unit);
        $revised = $source->output_unit && ! UncertaintyBudgetCalculation::sameUnit($source->output_unit, $budget->unit);
        if ($different && $source->value !== null) {
            if ($source->sensitivity === null || ($revised && ! isset($values['sensitivity']))) {
                throw ValidationException::withMessages(['sensitivity' => 'Indique o coeficiente que transforma a contribuição em '.$budget->unit.'.']);
            }
            if (mb_strlen(trim((string) $source->estimation_method)) < 5) {
                throw ValidationException::withMessages(['estimation_method' => 'Explique como obteve o coeficiente de sensibilidade.']);
            }
        }
        $source->output_unit = $budget->unit;
    }

    private function manual(UncertaintySource $source): void
    {
        if ($source->replicates) {
            if (! $source->readings_per_result) {
                throw ValidationException::withMessages(['readings_per_result' => 'Confirme quantas leituras compõem cada resultado.']);
            }
            $estimate = UncertaintyBudgetCalculation::replicates($source->replicates, $source->readings_per_result);
            $value = round($estimate['standard'], 12);
            if ($value > 1e9 || ($estimate['standard'] > 0 && $value == 0)) {
                throw ValidationException::withMessages(['replicates' => 'Confira a escala das leituras.']);
            }
            $source->fill(['value' => $value, 'distribution' => 'standard', 'coverage_factor' => null, 'is_relative' => false,
                'degrees_of_freedom' => $estimate['degrees']]);
        } else {
            $source->readings_per_result = null;
            if ($source->distribution === 'normal' && $source->value !== null && ! $source->coverage_factor) {
                throw ValidationException::withMessages(['coverage_factor' => 'Transcreva o factor de expansão indicado no certificado.']);
            }
            if ($source->distribution !== 'normal') {
                $source->coverage_factor = null;
            }
        }
    }
}
