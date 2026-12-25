<?php

namespace App\Services;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Support\UncertaintyBudgetCalculation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MethodValidationEvidence
{
    public function __construct(
        private readonly MethodValidationMaterials $materials,
        private readonly MethodValidationControls $controls,
    ) {}

    /** @param array<mixed> $values */
    public static function signature(array $values): string
    {
        $fields = Arr::dot($values);
        ksort($fields);

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    /** Do not infer conversions or fold SI prefixes to lower case. */
    public static function sameUnit(?string $first, ?string $second): bool
    {
        return UncertaintyBudgetCalculation::sameUnit($first, $second);
    }

    /** @return array<string,bool> */
    public static function access(User $actor): array
    {
        return [
            'material' => ReagentRegister::readable($actor),
            'consume' => ReagentRegister::readable($actor) && $actor->can('add_reagent_consumption'),
            'controls' => MethodValidationControls::readable($actor),
            'budgets' => $actor->canAny(UncertaintyBudget::READ),
            'newBudget' => $actor->can(UncertaintyBudget::MANAGE) && ! session()->has('impersonate'),
        ];
    }

    /** @param list<array<string,mixed>>|null $controls */
    public static function restricted(User $reader, ?int $materialUse, ?array $controls): bool
    {
        return ($materialUse && ! ReagentRegister::readable($reader))
            || ($controls && ! MethodValidationControls::readable($reader));
    }

    /**
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    public static function visibleResult(array $result, bool $restricted): array
    {
        return $restricted ? ['value' => null, 'figures' => [], 'meets' => $result['meets'], 'issue' => null] : $result;
    }

    public static function canInspect(MethodValidation $method, User $actor): bool
    {
        return (! $method->budget_id || $actor->canAny(UncertaintyBudget::READ))
            && (! $method->studies->contains(fn (MethodValidationStudy $s): bool => (bool) $s->material_use_id) || ReagentRegister::readable($actor))
            && (! $method->studies->contains(fn (MethodValidationStudy $s): bool => (bool) $s->control_evidence) || MethodValidationControls::readable($actor));
    }

    /** @param array<string,mixed> $data
     * @return Collection<int,array<string,mixed>> */
    public function choices(MethodValidation $method, User $actor, array $data): Collection
    {
        $search = trim($data['search'] ?? '');

        return match ($data['kind']) {
            'material', 'usage' => $this->materials->choices($method->lab_id, $actor, $search, $data['kind'] === 'usage'),
            'control' => $this->controls->choices($method, $actor, $search, $data['entry'] ?? null),
            'budget' => $this->budgets($method, $actor, $search),
        };
    }

    /** @return Collection<int,array<string,mixed>> */
    public function budgets(MethodValidation $method, User $actor, string $search = ''): Collection
    {
        abort_unless($actor->canAny(UncertaintyBudget::READ), 403);
        if (! $method->parameter_id) {
            return collect();
        }
        $pattern = '%'.addcslashes(trim($search), '%_\\').'%';

        return UncertaintyBudget::where('lab_id', $method->lab_id)
            ->where(fn (Builder $match) => $match->where('parameter_id', $method->parameter_id)
                ->orWhere('approval->scope->parameter_id', $method->parameter_id))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $match) => $match
                ->whereLike('title', $pattern)->orWhereLike('method', $pattern)
                ->orWhereLike('approval->scope->title', $pattern)->orWhereLike('approval->scope->method', $pattern)
                ->orWhereRaw("CONCAT('OI-', LPAD(id::text, GREATEST(4, length(id::text)), '0')) ILIKE ?", [$pattern])))
            ->with(['sources' => fn ($rows) => $rows->where('lab_id', $method->lab_id)])
            ->orderByRaw('case when approved_at is not null then 0 else 1 end')->orderByDesc('approved_at')->orderByDesc('id')->limit(30)->get()
            ->map(fn (UncertaintyBudget $budget): array => [
                ...$this->budgetCard($budget), 'issue' => $this->budgetIssue($method, $budget),
            ])->sortBy(fn (array $budget): bool => (bool) $budget['issue'])->values();
    }

    /** @return array<string,mixed>|null */
    public function candidate(MethodValidation $method, int $id): ?array
    {
        $budget = UncertaintyBudget::where('lab_id', $method->lab_id)->find($id);

        return $budget ? [...$this->budgetCard($budget), 'issue' => $this->budgetIssue($method, $budget)] : null;
    }

    /** @return array<string,mixed> */
    private function budgetCard(UncertaintyBudget $budget): array
    {
        return [
            'id' => $budget->id,
            ...Arr::only(UncertaintyBudgetWorkflow::approvedScope($budget), ['title', 'unit', 'level', 'expression', 'range_min', 'range_max', 'method', 'matrix']),
            ...($budget->approval ? ['version' => $budget->approval_version, 'version_stamp' => UncertaintyBudgetWorkflow::stamp($budget)] : []),
            'reference' => $budget->reference(), 'revision' => $budget->revision(),
            'approved' => $budget->approved_at?->toIso8601String(), 'due' => $budget->approval['due'] ?? $budget->review_due_at?->toDateString(),
            ...Arr::only($budget->approved_result ?? [], ['absolute', 'relative', 'coverage_factor', 'combined']),
        ];
    }

    private function budgetIssue(MethodValidation $method, ?UncertaintyBudget $budget, bool $lock = false, array $ancestors = []): ?string
    {
        if (! $budget || $budget->lab_id !== $method->lab_id || ! $method->parameter_id || $method->parameter_id !== UncertaintyBudgetWorkflow::approvedScope($budget)['parameter_id']) {
            return 'Escolha um orçamento deste parâmetro e laboratório.';
        }
        if (! $budget->approved_at || ! $budget->approved_result) {
            return 'Aguarda aprovação do orçamento.';
        }
        $release = app(UncertaintyBudgetWorkflow::class)->release($budget, $lock, $ancestors);
        if ($release['issue']) {
            return $release['issue'];
        }
        $budget = clone $budget;
        $budget->forceFill(UncertaintyBudgetWorkflow::approvedScope($budget));
        if (! self::sameUnit($method->unit, $budget->unit)) {
            return 'A unidade não coincide com o método.';
        }
        foreach (['method' => 'método', 'matrix' => 'matriz'] as $field => $label) {
            if (filled($budget->$field) && Str::lower(Str::squish($budget->$field)) !== Str::lower(Str::squish((string) $method->$field))) {
                return 'O âmbito não coincide com '.$label.'.';
            }
        }
        if (($method->range_min !== null && $budget->range_min !== null && $budget->range_min > $method->range_min)
            || ($method->range_max !== null && $budget->range_max !== null && $budget->range_max < $method->range_max)
            || ($budget->level !== null && (($method->range_min !== null && $budget->level < $method->range_min)
                || ($method->range_max !== null && $budget->level > $method->range_max)))) {
            return 'Confira o nível e o intervalo do orçamento.';
        }

        return is_numeric($budget->approved_result[$method->uncertainty_expression ?? $budget->expression] ?? null)
            ? null : 'O orçamento não fornece a expressão de incerteza prevista.';
    }

    /** @param array<string,mixed> $data */
    public function linkBudget(MethodValidation $method, User $actor, array $data): void
    {
        abort_unless($actor->canAny(UncertaintyBudget::READ), 403);
        if (! $data['budget_id']) {
            $method->budget_id = null;
            $method->budget_snapshot = null;

            return;
        }
        $budget = UncertaintyBudget::where('lab_id', $method->lab_id)->lockForUpdate()->find($data['budget_id']);
        if ($issue = $this->budgetIssue($method, $budget, true)) {
            throw ValidationException::withMessages(['budget_id' => $issue]);
        }
        if (! hash_equals($budget->revision(), $data['budget_revision'])) {
            throw ValidationException::withMessages(['budget_id' => 'O orçamento mudou. Confira a versão aprovada antes de associar.']);
        }
        $method->budget_id = $budget->id;
        $method->budget_snapshot = $this->budgetCard($budget);
    }

    public function budgetBlock(MethodValidation $method, bool $lock = false, array $ancestors = []): ?string
    {
        if (! $method->budget_id) {
            return $method->uncertainty_max !== null ? 'Associe o orçamento aprovado para avaliar a incerteza máxima.' : null;
        }
        $budget = $method->budget;
        if ($issue = $this->budgetIssue($method, $budget, $lock, $ancestors)) {
            return $issue;
        }
        $ignore = $budget->approval ? ['revision'] : [];
        if (Arr::except($this->budgetCard($budget), $ignore) != Arr::except($method->budget_snapshot ?? [], $ignore)) {
            return 'O orçamento mudou. Volte a confirmar a versão aprovada.';
        }
        if ($method->uncertainty_max !== null && $budget->approved_result[$method->uncertainty_expression] > $method->uncertainty_max) {
            return 'A incerteza expandida ultrapassa o máximo definido no plano.';
        }

        return null;
    }

    /** @param array<string,mixed> $values */
    public function record(MethodValidation $method, MethodValidationStudy $study, User $actor, User $performer, array $values): void
    {
        $this->controls->record($method, $study, $actor, $values);
        $this->materials->record($method, $study, $actor, $performer, $values);
    }

    /** @return array{material:bool,controls:list<int>} */
    public function issues(MethodValidation $method, MethodValidationStudy $study, bool $lock): array
    {
        return [
            'material' => $this->materials->changed($study),
            'controls' => $this->controls->changed($method, $study, $lock),
        ];
    }

    /** @param array{material:bool,controls:list<int>} $issues
     * @return array<string,mixed> */
    public function links(MethodValidationStudy $study, User $actor, array $issues): array
    {
        return [
            'material' => $this->materials->card($study, $actor),
            'controls' => MethodValidationControls::cards($study, $actor, $issues['controls']),
            'restricted' => self::restricted($actor, $study->material_use_id, $study->control_evidence),
            'materialChanged' => $issues['material'], 'controlsChanged' => (bool) $issues['controls'],
        ];
    }

    /** Return only links the reader can follow, never the study data or its other sources.
     * @return list<array<string,mixed>> */
    public static function related(User $actor, int $lab, string $type, int $source): array
    {
        if (! $actor->canAny(MethodValidation::READ)) {
            return [];
        }
        $methods = MethodValidation::withTrashed()->where('lab_id', $lab);
        if ($type === 'budget') {
            $methods->where('budget_id', $source);
        } else {
            $methods->whereHas('studies', fn (Builder $q) => $q->where('lab_id', $lab)->when($type === 'control',
                fn (Builder $studies) => $studies->whereNotNull('control_evidence')->whereJsonContains('control_evidence', [['id' => $source]]),
                fn (Builder $studies) => $studies->whereHas('materialUse', fn (Builder $use) => $use->where('lab_id', $lab)
                    ->when($type === 'use', fn (Builder $use) => $use->whereKey($source),
                        fn (Builder $use) => $use->whereHas('materialCertificate', fn (Builder $document) => $document->where('lab_id', $lab)->where('batch_id', $source))))
            ));
        }

        return $methods->latest('id')->get(['id', 'title', 'plan_version', 'deleted_at'])->map(fn (MethodValidation $method): array => [
            'id' => $method->id, 'title' => $method->title, 'reference' => $method->reference(), 'version' => $method->plan_version, 'archived' => $method->trashed(),
            'url' => route('method-validations.show', $method),
        ])->all();
    }
}
