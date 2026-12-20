<?php

namespace App\Http\Requests;

use App\Models\UncertaintyBudget;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UncertaintyBudgetRequest extends FormRequest
{
    private const FIGURES = ['level', 'range_min', 'range_max', 'target_uncertainty'];

    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can(UncertaintyBudget::MANAGE);
    }

    /** People write figures with a decimal comma. */
    protected function prepareForValidation(): void
    {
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
        if ($this->isMethod('delete') || $this->routeIs('uncertainty-budgets.approve', 'uncertainty-budgets.duplicate')) {
            return $rules;
        }
        $figure = ['nullable', 'numeric', 'between:-1000000000,1000000000'];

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
            'target_uncertainty' => ['nullable', 'numeric', 'gt:0', 'max:1000000000'],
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
            'target_uncertainty.gt' => 'A incerteza máxima tem de ser maior do que zero.',
        ];
    }
}
