<?php

namespace App\Services;

use App\Models\CollectionProduct;
use App\Models\Parameter;
use App\Models\Result;
use App\Models\UncertaintyBudget;
use App\Support\CalibrationEngine;
use App\Support\ResultReading;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ResultUncertainty
{
    public function __construct(private readonly UncertaintyBudgetWorkflow $workflow) {}

    /** @return array<string,mixed>|null */
    public function option(UncertaintyBudget $budget, bool $lock = false): ?array
    {
        $scope = UncertaintyBudgetWorkflow::approvedScope($budget);
        $result = $budget->approved_result;
        if (! $result || ! $scope['parameter_id'] || blank($scope['unit'])
            || ! MethodValidationEvidence::sameUnit($scope['unit'], $result['unit'] ?? null)
            || ! in_array($result['expression'] ?? null, ['relative', 'absolute'], true)
            || ($result[$result['expression']] ?? 0) <= 0 || ($result['coverage_factor'] ?? 0) < 1
            || $this->workflow->release($budget, $lock)['issue']) {
            return null;
        }

        return [
            'id' => $budget->id, 'reference' => $budget->reference(), 'version' => $budget->approval_version,
            'revision' => UncertaintyBudgetWorkflow::stamp($budget), 'approved_at' => $budget->approved_at->toIso8601String(),
            ...Arr::only($scope, ['parameter_id', 'title', 'method', 'matrix']), 'approved_result' => $result,
            'limitation' => $budget->approval['submission']['exception_reason'] ?? null,
        ];
    }

    /** @param list<string|null> $labels */
    private static function matches(?string $scope, array $labels): bool
    {
        $normalize = static fn (?string $value): string => Str::lower(Str::squish((string) $value));

        return blank($scope) || in_array($normalize($scope), array_map($normalize, $labels), true);
    }

    /** @param list<string|null> $methods
     * @param list<string|null> $matrices */
    public static function covers(?string $method, ?string $matrix, array $methods, array $matrices): bool
    {
        $methods = array_values(array_unique(array_filter($methods, fn (?string $value): bool => filled($value))));

        return self::matches($method, [...$methods, implode(' / ', $methods)]) && self::matches($matrix, $matrices);
    }

    /**
     * Resolve the displayed choice against the issued definition, both before queuing and
     * under lock when saving. No amount, factor, unit or provenance comes from the client.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public function resolve(int $lab, Parameter $parameter, CollectionProduct $product, Result $result, array $row, string $stage, int $index, bool $lock = false, bool $replayCandidate = false): array
    {
        $prior = $result->uncertainty_snapshot;
        $id = $row['uncertainty_budget_id'] ?? null;
        $field = 'results.'.$index.'.uncertainty_value';
        $definition = $parameter->pivot;
        if ($id === null) {
            $amount = $row['uncertainty_value'] ?? null;
            if (($amount !== null && ! is_string($amount) && ! is_int($amount) && ! is_float($amount)) || ResultReading::number($amount) < 0) {
                throw ValidationException::withMessages([$field => 'A incerteza não pode ser negativa.']);
            }
            if (! $prior) {
                return [];
            }
            if (! is_string($row['uncertainty_manual_reason'] ?? null) || mb_strlen(trim($row['uncertainty_manual_reason'])) < 5
                || ResultReading::number($amount) === null) {
                throw ValidationException::withMessages([$field => 'Confirme o orçamento ou justifique a substituição por uma incerteza manual.']);
            }

            return [
                'uncertainty_budget_id' => null, 'uncertainty_snapshot' => null,
                'uncertainty_coverage_factor' => $definition->uncertainty_coverage_factor,
            ];
        }
        $prefix = match ($stage) {
            'analyze' => 'inserted', 'verify' => 'verified', 'approve' => 'approved',
        };
        $value = ResultReading::number($row[$prefix.'_value'] ?? null);
        $amount = ResultReading::number($row['uncertainty_value'] ?? null);
        $revision = $row['uncertainty_revision'] ?? '';
        if ($value === null || $parameter->result_is_qualitative || ! is_string($revision) || ! filter_var($id, FILTER_VALIDATE_INT)) {
            throw ValidationException::withMessages([$field => 'Escolha uma versão aprovada para um resultado numérico.']);
        }

        if ($replayCandidate && $prior && $result->{$prefix.'_date'} && $prior['id'] === (int) $id && hash_equals($prior['revision'], $revision)
            && $value === ResultReading::number($result->{$prefix.'_value'}) && (($row['uncertainty_value'] ?? null) === null || $amount === ResultReading::number($result->uncertainty_value))) {
            return $result->only(['uncertainty_budget_id', 'uncertainty_snapshot', 'uncertainty_value', 'uncertainty_coverage_factor']);
        }

        $budget = UncertaintyBudget::where('lab_id', $lab)->when($lock, fn ($query) => $query->lockForUpdate())
            ->with(['sources' => fn ($sources) => $sources->where('lab_id', $lab)->when($lock, fn ($query) => $query->lockForUpdate())])->find($id);
        $choice = $budget ? $this->option($budget, $lock) : null;
        if (! $choice || ! hash_equals($choice['revision'], $revision)) {
            throw ValidationException::withMessages([$field => 'A aprovação mudou ou deixou de estar disponível. Actualize a lista e confirme a incerteza.']);
        }
        $approved = $choice['approved_result'];
        $matrix = $product->product?->matrix;
        $methods = [$definition->standard_label, $definition->protocol_label, $definition->nwp_label];
        if ($choice['parameter_id'] !== $parameter->id || ! MethodValidationEvidence::sameUnit($definition->unit_label, $approved['unit'])
            || ! self::covers($choice['method'], $choice['matrix'], $methods, [$matrix?->code, $matrix?->description])
            || (isset($approved['range_min']) && $value < $approved['range_min'])
            || (isset($approved['range_max']) && $value > $approved['range_max'])) {
            throw ValidationException::withMessages([$field => 'O orçamento não cobre o parâmetro, a unidade, o método, a matriz ou o valor deste resultado.']);
        }
        $factor = $definition->uncertainty_coverage_factor ?? (string) $approved['coverage_factor'];
        $expanded = $approved['expression'] === 'relative' ? abs($value) * $approved['relative'] / 100 : $approved['absolute'];
        $scaled = $expanded / $approved['coverage_factor'] * (float) $factor;
        if (! is_finite($scaled) || (float) $factor < 1 || $scaled <= 0 || $scaled > 1e99 || $scaled < 1e-99) {
            throw ValidationException::withMessages([$field => 'Confira a escala e o factor. Um orçamento em percentagem não se aplica ao resultado zero.']);
        }
        $digits = CalibrationEngine::decimals($scaled);
        $reported = round($scaled, $digits);
        if (($amount !== null && $amount !== $reported) || ($amount === null && filled($row['uncertainty_value'] ?? null))) {
            throw ValidationException::withMessages([$field => 'O valor não corresponde à versão escolhida. Volte a aplicar o orçamento ao resultado actual.']);
        }
        $written = number_format($reported, max(0, $digits), '.', '');

        return [
            'uncertainty_budget_id' => $budget->id, 'uncertainty_value' => $written, 'uncertainty_coverage_factor' => (string) $factor,
            'uncertainty_snapshot' => [
                ...Arr::except($choice, ['approved_result']), 'unit' => $approved['unit'], 'expression' => $approved['expression'],
                'range_min' => $approved['range_min'] ?? null, 'range_max' => $approved['range_max'] ?? null,
                'budget_factor' => $approved['coverage_factor'], 'budget_value' => $approved[$approved['expression']],
                'value' => $value, 'amount' => $written, 'factor' => (float) $factor, 'from_profile' => $definition->uncertainty_coverage_factor !== null,
            ],
        ];
    }
}
