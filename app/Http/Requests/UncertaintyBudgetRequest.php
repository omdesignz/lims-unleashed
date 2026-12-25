<?php

namespace App\Http\Requests;

use App\Models\MethodValidation;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UncertaintyBudgetRequest extends FormRequest
{
    private const FIGURES = ['level', 'range_min', 'range_max', 'target_uncertainty', 'fixed_factor'];

    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can(UncertaintyBudget::MANAGE);
    }

    /** People write figures with a decimal comma. */
    protected function prepareForValidation(): void
    {
        if ($this->has('fixed_factor') && ! $this->filled('fixed_factor')) {
            $this->merge(['factor_reason' => null]);
        }
        $this->merge(collect($this->only(self::FIGURES))
            ->map(fn (mixed $value): mixed => is_string($value) ? str_replace([' ', ','], ['', '.'], trim($value)) : $value)
            ->map(fn (mixed $value): mixed => $value === '' ? null : $value)->all());
    }

    /** @return array<string, mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        $rules = [
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
            'revision' => [Rule::requiredIf(! $this->routeIs('uncertainty-budgets.store')), 'string', 'size:64'],
        ];
        $note = ['required', 'string', 'min:5', 'max:3000'];
        if ($this->routeIs('uncertainty-budgets.plan-sources')) {
            return $rules + [
                'sources' => ['required', 'array', 'list', 'min:1', 'max:'.count(UncertaintySource::PROMPTS)],
                'sources.*' => ['required', 'string', 'distinct', Rule::in(array_keys(UncertaintySource::PROMPTS))],
            ];
        }
        if ($this->routeIs('uncertainty-budgets.submit')) {
            return $rules + ['conclusion' => $note, 'basis' => ['nullable', 'string', 'min:5', 'max:2000'], 'independent_sources' => ['accepted'], 'exception_reason' => ['nullable', 'string', 'min:5', 'max:2000']];
        }
        if ($this->routeIs('uncertainty-budgets.approve')) {
            return $rules + ['review_note' => $note, 'confirmed' => ['accepted'], 'review_due_at' => ['required', 'date_format:Y-m-d', 'after:today']];
        }
        if ($this->routeIs('uncertainty-budgets.withdraw', 'uncertainty-budgets.return')) {
            return $rules + ['reason' => $note];
        }
        if ($this->isMethod('delete') || $this->routeIs('uncertainty-budgets.duplicate')) {
            return $rules;
        }
        if ($this->routeIs('uncertainty-budgets.store') && $this->user()->canAny(MethodValidation::READ)) {
            $rules['origin_study'] = ['sometimes', 'integer', Rule::exists('method_validations', 'id')->where('lab_id', $access->activeLabId())->withoutTrashed()];
        }
        $figure = ['nullable', 'numeric', 'between:-1000000000,1000000000', 'decimal:0,12'];

        return $rules + [
            'title' => ['required', 'string', 'max:200'],
            'parameter_id' => ['nullable', 'integer', Rule::exists('parameters', 'id')->withoutTrashed()],
            'method' => ['nullable', 'string', 'max:200'],
            'matrix' => ['nullable', 'string', 'max:120'],
            'unit' => ['nullable', 'string', 'max:30'],
            'level' => $figure,
            'range_min' => $figure,
            'range_max' => [...$figure, Rule::when($this->filled('range_min'), 'gte:range_min')],
            'expression' => ['required', Rule::in(array_keys(UncertaintyBudget::EXPRESSIONS))],
            'target_uncertainty' => ['nullable', 'numeric', 'gt:0', 'max:1000000000', 'decimal:0,12'],
            'fixed_factor' => ['nullable', 'numeric', 'between:1,20', 'decimal:0,4'],
            'factor_reason' => ['nullable', 'required_with:fixed_factor', 'string', 'min:5', 'max:500'],
            'review_due_at' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório activo mudou. Reabra o orçamento no laboratório correcto.',
            'revision.required' => 'Reabra a versão actual antes de continuar.',
            'range_max.gte' => 'O fim do intervalo não pode ser menor do que o início.',
            'factor_reason.required_with' => 'Fundamente o factor escolhido e indique a sua origem.',
            'independent_sources.accepted' => 'Confirme que as contribuições são independentes e não estão repetidas.',
            'confirmed.accepted' => 'Confirme a revisão dos valores e das evidências.',
            'review_due_at.after' => 'Indique uma data futura para a revisão.',
            'target_uncertainty.gt' => 'A incerteza máxima tem de ser maior do que zero.',
        ];
    }
}
