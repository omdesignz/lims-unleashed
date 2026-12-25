<?php

namespace App\Services;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Support\MethodValidationCalculation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MethodValidationContributions
{
    private const DERIVED = ['input_unit', 'parameter_id', 'source_type', 'inventory_item_id', 'value', 'is_relative', 'distribution', 'coverage_factor', 'degrees_of_freedom', 'replicates', 'readings_per_result', 'evidence'];

    private const QUANTITIES = ['repeatability', 'intermediate_precision', 'trueness'];

    private static function matches(MethodValidation $method, UncertaintyBudget $budget): bool
    {
        if ($method->lab_id !== $budget->lab_id || ! $method->parameter_id || $method->parameter_id !== $budget->parameter_id
            || $method->budget_id === $budget->id || ! MethodValidationEvidence::sameUnit($method->unit, $budget->unit)) {
            return false;
        }
        foreach (['method', 'matrix'] as $field) {
            if (filled($budget->$field) && filled($method->$field) && Str::lower(Str::squish($budget->$field)) !== Str::lower(Str::squish($method->$field))) {
                return false;
            }
        }
        foreach ([$budget->level, $budget->range_min, $budget->range_max] as $point) {
            if ($point !== null && (($method->range_min !== null && $point < $method->range_min)
                || ($method->range_max !== null && $point > $method->range_max))) {
                return false;
            }
        }

        return true;
    }

    /** @return Builder<MethodValidation> */
    private static function methods(int $lab, bool $lock): Builder
    {
        return MethodValidation::where('lab_id', $lab)->where('status', MethodValidation::APPROVED)
            ->with(MethodValidationWorkflow::relations($lab, $lock))->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate());
    }

    /** @return list<array<string,mixed>> */
    public static function offers(UncertaintyBudget $budget, User $reader): array
    {
        $workflow = app(MethodValidationWorkflow::class);
        $offers = [];
        $methods = self::methods($budget->lab_id, false)->where('parameter_id', $budget->parameter_id)->get();
        foreach ($methods as $method) {
            if (! self::matches($method, $budget) || $workflow->assess($method, ancestors: [$budget->id])['stage'] !== 'approved') {
                continue;
            }
            foreach ($method->studies as $study) {
                if (MethodValidationEvidence::restricted($reader, $study->material_use_id, $study->control_evidence)) {
                    continue;
                }
                if ($offer = self::offer($method, $study)) {
                    $offers[] = $offer;
                }
            }
        }

        return $offers;
    }

    /** @return array<string,mixed>|null */
    private static function offer(MethodValidation $method, MethodValidationStudy $study): ?array
    {
        if (! in_array($study->characteristic, self::QUANTITIES, true)) {
            return null;
        }
        ['figures' => $figures, 'value' => $value] = $study->result();
        if ($value === null) {
            return null;
        }
        $bias = $study->characteristic === 'trueness';
        $uncertainty = $bias ? sqrt($figures['bias'] ** 2 + $figures['uncertainty'] ** 2) : $figures['deviation'];
        $title = MethodValidationCalculation::CHARACTERISTICS[$study->characteristic];
        $version = $method->plan_version ? ' v'.$method->plan_version : '';

        return [
            'key' => 'study-'.$study->id, 'kind' => 'method_validation', 'reference' => $method->reference(), 'url' => route('method-validations.show', $method),
            'method_study_id' => $study->id, 'study_revision' => self::stamp($method, $study)['signature'],
            'title' => $bias ? 'Viés do método' : $title, 'source_type' => $bias ? 'reference_material' : 'method',
            'value' => $uncertainty, 'unit' => $method->unit, 'relative' => $bias ? $uncertainty / abs($study->reference_value) * 100 : $value,
            'distribution' => 'standard', 'degrees_of_freedom' => $bias ? null : $figures['degrees'],
            'evidence' => 'Estudo '.$method->reference().$version.' · #'.$study->id.' · '.mb_substr(mb_strtolower($study->label()), 0, 155).' · '.$figures['count'].' leituras',
        ];
    }

    /** @return array{method:int,study:int,version:int,signature:string} */
    private static function stamp(MethodValidation $method, MethodValidationStudy $study): array
    {
        return [
            'method' => $method->id, 'study' => $study->id, 'version' => $method->plan_version,
            'signature' => MethodValidationEvidence::signature([
                $method->id, $method->plan_version, $method->approved_at?->toIso8601String(), $study->id,
                $method->submission['signature'] ?? MethodValidationWorkflow::signature($method),
            ]),
        ];
    }

    /**
     * A budget may use a study that itself relied on a different budget.
     * Follow the recorded versions in that chain and reject a circular reference.
     *
     * @param  list<array<string,mixed>>|null  $snapshots
     * @param  list<int>  $ancestors  Budget identifiers already visited in this chain.
     * @return list<int> Study ids that require review.
     */
    public static function changed(?array $snapshots, int $lab, ?UncertaintyBudget $scope = null, array $ancestors = [], bool $lock = false): array
    {
        if (! $snapshots) {
            return [];
        }
        if ($scope) {
            $ancestors[] = $scope->id;
        }
        $workflow = app(MethodValidationWorkflow::class);
        $methods = self::methods($lab, $lock)->whereKey(array_column($snapshots, 'method'))->get()->keyBy('id');
        $issues = [];
        $current = [];
        foreach ($snapshots as $record) {
            $method = $methods->get($record['method']);
            $study = $method?->studies->firstWhere('id', $record['study']);
            if (! $study
                || ($scope && ! self::matches($method, $scope))
                || ! hash_equals($record['signature'], self::stamp($method, $study)['signature'])) {
                $issues[] = $record['study'];

                continue;
            }
            $current[$method->id] ??= $workflow->assess($method, $lock, $ancestors)['stage'] === 'approved';
            if (! $current[$method->id]) {
                $issues[] = $study->id;
            }
        }

        return $issues;
    }

    /** @return list<array<string,mixed>> */
    public static function dependents(MethodValidation $method): array
    {
        $active = UncertaintySource::where('lab_id', $method->lab_id)->where('is_active', true)
            ->whereNotNull('budget_id')->whereJsonContains('method_snapshot', ['method' => $method->id])
            ->get(['budget_id', 'method_snapshot'])->keyBy('budget_id');

        return UncertaintyBudget::where('lab_id', $method->lab_id)
            ->where(fn (Builder $q) => $q->whereIn('id', $active->keys())->orWhereJsonContains('approved_studies', [['method' => $method->id]]))
            ->orderBy('title')->get(['id', 'title', 'approved_studies'])
            ->map(function (UncertaintyBudget $budget) use ($method, $active): array {
                $approved = collect($budget->approved_studies)->firstWhere('method', $method->id);

                return [
                    'id' => $budget->id, 'title' => $budget->title, 'reference' => $budget->reference(),
                    'approved_version' => $approved['version'] ?? null, 'active_version' => $active->get($budget->id)?->method_snapshot['version'] ?? null,
                    'url' => route('uncertainty-budgets.show', $budget),
                ];
            })->all();
    }

    /** @return list<array<string,mixed>> */
    public static function snapshots(UncertaintyBudget $budget): array
    {
        return $budget->sources->where('is_active', true)->whereNotNull('method_study_id')->pluck('method_snapshot')->values()->all();
    }

    /** @param array<string,mixed> $values */
    public static function sync(UncertaintySource $source, User $actor, array $values): void
    {
        $id = $values['method_study_id'] ?? null;
        if (! $id && ! $source->method_study_id) {
            return;
        }
        if ($source->exists && ($id || $source->isDirty(self::DERIVED))) {
            throw ValidationException::withMessages(['study' => 'Os dados importados pertencem ao estudo. Desactive a fonte para a substituir.']);
        }
        if ($source->exists && (! $source->is_active || ! $source->isDirty(['budget_id', 'is_active']))) {
            return;
        }
        abort_unless($actor->canAny(MethodValidation::READ), 403);
        $budget = UncertaintyBudget::where('lab_id', $source->lab_id)->lockForUpdate()->find($source->budget_id);
        if (! $budget || (! $source->exists && ! hash_equals($budget->revision(), $values['budget_revision'] ?? ''))) {
            throw ValidationException::withMessages(['study' => 'Volte a abrir o orçamento antes de importar uma contribuição.']);
        }
        $id ??= $source->method_study_id;
        $method = self::methods($budget->lab_id, true)
            ->whereHas('studies', fn (Builder $q) => $q->where('lab_id', $budget->lab_id)->whereKey($id))->first();
        $study = $method?->studies->firstWhere('id', $id);
        if ($study) {
            abort_if(MethodValidationEvidence::restricted($actor, $study->material_use_id, $study->control_evidence), 403);
        }
        $revision = $source->exists ? $source->method_snapshot['signature'] : $values['study_revision'];
        if (! $study || ! self::matches($method, $budget) || ! ($offer = self::offer($method, $study))
            || ! hash_equals($offer['study_revision'], $revision) || app(MethodValidationWorkflow::class)->assess($method, true, [$budget->id])['stage'] !== 'approved') {
            throw ValidationException::withMessages(['study' => 'A aprovação do estudo mudou ou o âmbito é incompatível. Confira a fonte de novo.']);
        }
        if ($budget->sources()->where('is_active', true)->where('method_study_id', $id)->where('id', '!=', $source->id ?? 0)->exists()) {
            throw ValidationException::withMessages(['study' => 'Esta característica já contribui para o orçamento.']);
        }
        $value = round($offer['value'], 12);
        if ($value > 1000000000 || ($offer['value'] > 0 && $value == 0)) {
            throw ValidationException::withMessages(['study' => 'A contribuição não cabe na precisão do orçamento. Confira a escala.']);
        }
        $source->forceFill([
            'method_study_id' => $study->id, 'method_snapshot' => self::stamp($method, $study),
            'input_unit' => $method->unit, 'output_unit' => $budget->unit,
            'parameter_id' => $budget->parameter_id, 'source_type' => $offer['source_type'], 'inventory_item_id' => null,
            'value' => $value, 'is_relative' => false, 'distribution' => 'standard', 'coverage_factor' => null,
            'degrees_of_freedom' => $offer['degrees_of_freedom'], 'replicates' => null, 'readings_per_result' => null, 'evidence' => $offer['evidence'],
        ]);
    }
}
