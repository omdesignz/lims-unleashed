<?php

namespace App\Http\Requests;

use App\Models\ResponsibilityMatrixEntry;
use App\Models\UncertaintySource;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\UncertaintyBudgetCalculation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QualityRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can($this->routeIs('responsibility-matrix.*')
            ? ResponsibilityMatrixEntry::MANAGE : UncertaintySource::MANAGE);
    }

    /** People write figures with a decimal comma. */
    protected function prepareForValidation(): void
    {
        $figures = collect($this->only(['value', 'coverage_factor', 'sensitivity', 'degrees_of_freedom']))
            ->map(fn (mixed $value): mixed => is_string($value) ? str_replace([' ', ','], ['', '.'], trim($value)) : $value)
            ->map(fn (mixed $value): mixed => $value === '' ? null : $value);
        if ($figures->isNotEmpty()) {
            $this->merge($figures->all());
        }
    }

    /** @return array<string,mixed> */
    public function rules(SampleLaboratoryAccess $access, LaboratoryWorkflowOwnership $ownership): array
    {
        $labId = $access->activeLabId();
        $rules = [
            'context_lab_id' => [Rule::requiredIf($this->hasHeader('X-Inertia')), 'integer', Rule::in([$labId])],
            'revision' => [Rule::requiredIf(! $this->isMethod('post') && $this->hasHeader('X-Inertia')), 'string', 'size:64'],
        ];
        if ($this->isMethod('delete')) {
            return $rules;
        }

        $rules += [
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->withoutTrashed()],
            'is_active' => ['sometimes', 'boolean'],
        ];

        if ($this->routeIs('responsibility-matrix.*')) {
            $members = Rule::in($ownership->eligibleUsers($labId)->pluck('users.id'));
            $member = ['nullable', 'integer', $members];
            $people = ['nullable', 'array', 'max:50'];

            return $rules + [
                'lab_id' => ['sometimes', 'integer', Rule::in([$labId])],
                'process_area' => ['required', 'string', 'max:255'],
                'activity' => ['required', 'string', 'max:255'],
                'responsible_user_id' => $member,
                'accountable_user_id' => $member,
                'deputy_user_id' => [...$member, Rule::when($this->filled('responsible_user_id'), 'different:responsible_user_id')],
                'consulted_user_ids' => $people,
                'consulted_user_ids.*' => ['integer', 'distinct', $members],
                'informed_user_ids' => $people,
                'informed_user_ids.*' => ['integer', 'distinct', $members],
                'clause' => ['nullable', 'string', 'max:20', 'regex:/^\d+(\.\d+)*$/'],
                'consulted_roles' => ['nullable', 'string', 'max:255'],
                'informed_roles' => ['nullable', 'string', 'max:255'],
                'evidence_requirement' => ['nullable', 'string', 'max:5000'],
                'effective_from' => ['nullable', 'date_format:Y-m-d'],
                'effective_until' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('effective_from'), 'after_or_equal:effective_from')],
            ];
        }

        return $rules + [
            'title' => ['required', 'string', 'max:255'],
            'source_type' => ['required', 'string', Rule::in(array_keys(UncertaintySource::TYPES))],
            'parameter_id' => ['nullable', 'integer', Rule::exists('parameters', 'id')->withoutTrashed()],
            'inventory_item_id' => ['nullable', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->withoutTrashed()],
            'description' => ['nullable', 'string', 'max:5000'],
            'estimation_method' => ['nullable', 'string', 'max:5000'],
            'control_strategy' => ['nullable', 'string', 'max:5000'],
            'budget_id' => ['nullable', 'integer', Rule::exists('uncertainty_budgets', 'id')->where('lab_id', $labId)->withoutTrashed()],
            'value' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'is_relative' => ['sometimes', 'boolean'],
            'distribution' => ['nullable', 'required_with:value', Rule::in(array_keys(UncertaintyBudgetCalculation::DISTRIBUTIONS))],
            'coverage_factor' => ['nullable', 'numeric', 'min:1', 'max:20'],
            'sensitivity' => ['nullable', 'numeric', 'between:-1000000000,1000000000', 'not_in:0'],
            'degrees_of_freedom' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            'replicates' => ['nullable', 'array', 'max:200'],
            'replicates.*' => ['numeric'],
            'evidence' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório activo mudou. Reabra o registo no laboratório correcto.',
            'context_lab_id.required' => 'Seleccione o laboratório antes de guardar.',
            'revision.required' => 'Reabra a versão actual antes de continuar.',
            'source_type.in' => 'Seleccione o tipo de fonte de incerteza.',
            'responsible_user_id.in' => 'Escolha um responsável activo deste laboratório.',
            'accountable_user_id.in' => 'Escolha um aprovador activo deste laboratório.',
            'deputy_user_id.in' => 'Escolha um substituto activo deste laboratório.',
            'deputy_user_id.different' => 'O substituto tem de ser outra pessoa.',
            'consulted_user_ids.*.in' => 'Escolha pessoas activas deste laboratório.',
            'informed_user_ids.*.in' => 'Escolha pessoas activas deste laboratório.',
            'clause.regex' => 'Escreva só o número da cláusula, como 7.8.',
            'distribution.required_with' => 'Diga como o valor se distribui.',
            'sensitivity.not_in' => 'Com sensibilidade zero, a fonte não conta. Desactive-a.',
            'effective_until.after_or_equal' => 'A data final não pode ser anterior à data de início.',
        ];
    }
}
