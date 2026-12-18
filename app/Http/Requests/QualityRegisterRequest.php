<?php

namespace App\Http\Requests;

use App\Models\ResponsibilityMatrixEntry;
use App\Models\UncertaintySource;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QualityRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can($this->routeIs('responsibility-matrix.*')
            ? ResponsibilityMatrixEntry::MANAGE : UncertaintySource::MANAGE);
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
            $member = ['nullable', 'integer', Rule::in($ownership->eligibleUsers($labId)->pluck('users.id'))];

            return $rules + [
                'lab_id' => ['sometimes', 'integer', Rule::in([$labId])],
                'process_area' => ['required', 'string', 'max:255'],
                'activity' => ['required', 'string', 'max:255'],
                'responsible_user_id' => $member,
                'accountable_user_id' => $member,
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
            'effective_until.after_or_equal' => 'A data final não pode ser anterior à data de início.',
        ];
    }
}
