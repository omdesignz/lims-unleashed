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
            'context_lab_id' => [Rule::requiredIf($this->hasHeader('X-Inertia') || $this->filled('method_study_id') || $this->filled('chart_id') || $this->filled('controls')), 'integer', Rule::in([$labId])],
            'revision' => [Rule::requiredIf(! $this->isMethod('post') && $this->hasHeader('X-Inertia')), 'string', 'size:64'],
        ];
        if ($this->routeIs('uncertainty-sources.*')) {
            $rules['budget_revision'] = ['nullable', 'required_with:method_study_id,controls,chart_id', 'string', 'size:64'];
            $rules['previous_budget_revision'] = ['nullable', 'string', 'size:64'];
        }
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
            'method_study_id' => ['sometimes', 'integer', 'min:1', Rule::prohibitedIf(! $this->isMethod('post'))],
            'study_revision' => ['required_with:method_study_id', 'string', 'size:64'],
            'chart_id' => ['sometimes', 'integer', 'min:1', 'prohibits:method_study_id,controls,replicates', Rule::prohibitedIf(! $this->isMethod('post'))],
            'chart_component' => ['required_with:chart_id', 'in:precision,bias'],
            'chart_revision' => ['required_with:chart_id', 'string', 'size:64'],
            'controls' => ['sometimes', 'array', 'list', 'min:2', 'max:30', 'prohibits:method_study_id,replicates', Rule::prohibitedIf(! $this->isMethod('post'))],
            'controls.*' => ['array:id,revision'],
            'controls.*.id' => ['required', 'integer', 'distinct', 'min:1'],
            'controls.*.revision' => ['required', 'string', 'size:64'],
            'source_type' => ['required', 'string', Rule::in(array_keys(UncertaintySource::TYPES))],
            'parameter_id' => ['nullable', 'integer', Rule::exists('parameters', 'id')->withoutTrashed()],
            'inventory_item_id' => ['nullable', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->withoutTrashed()],
            'description' => ['nullable', 'string', 'max:5000'],
            'estimation_method' => ['nullable', 'string', 'max:5000'],
            'control_strategy' => ['nullable', 'string', 'max:5000'],
            'budget_id' => ['nullable', 'integer', Rule::exists('uncertainty_budgets', 'id')->where('lab_id', $labId)->withoutTrashed()],
            'value' => ['nullable', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,12'],
            'input_unit' => ['nullable', 'string', 'max:30', 'prohibits:chart_id,method_study_id,controls'],
            'is_relative' => ['sometimes', 'boolean'],
            'distribution' => ['nullable', 'required_with:value', Rule::in(array_keys(UncertaintyBudgetCalculation::DISTRIBUTIONS))],
            'coverage_factor' => ['nullable', 'numeric', 'min:1', 'max:20', 'decimal:0,4'],
            'sensitivity' => ['nullable', 'numeric', 'between:-1000000000,1000000000', 'decimal:0,12', 'not_in:0'],
            'degrees_of_freedom' => ['nullable', 'numeric', 'min:1', 'max:1000000', 'decimal:0,2'],
            'replicates' => ['nullable', 'array', 'list', 'min:2', 'max:200', 'prohibits:method_study_id'],
            'replicates.*' => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'readings_per_result' => ['nullable', 'required_with:replicates', 'integer', 'min:1', 'max:200'],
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
