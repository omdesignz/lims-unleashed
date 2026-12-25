<?php

namespace App\Http\Requests;

use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreManagementReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can('add_occurrences');
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        $lab = app(SampleLaboratoryAccess::class)->activeLabId();
        $member = Rule::in(app(LaboratoryWorkflowOwnership::class)->eligibleUsers($lab)->pluck('users.id')->all());

        return [
            'context_lab_id' => ['sometimes', 'required', 'integer', Rule::in([$lab])],
            'review_date' => [...($this->isMethod('post') ? [] : ['sometimes']), 'required', 'date_format:Y-m-d'],
            'scope' => ['sometimes', 'nullable', 'string', 'max:255'],
            'period_from' => ['nullable', 'required_with:period_to', 'date_format:Y-m-d'],
            'period_to' => ['nullable', 'required_with:period_from', 'date_format:Y-m-d', 'after_or_equal:period_from', 'before_or_equal:review_date'],
            'agenda' => ['nullable', 'string', 'max:5000'],
            'participant_ids' => ['nullable', 'array', 'max:100'],
            'participant_ids.*' => ['required', 'integer', 'distinct', $member],
            'summary' => ['nullable', 'string', 'max:20000'],
            'decisions' => ['nullable', 'string', 'max:20000'],
            'risks_and_opportunities' => ['nullable', 'string', 'max:20000'],
            'improvements' => ['nullable', 'string', 'max:20000'],
            'conducted_by_id' => ['nullable', 'integer', $member],
            'approved_by_id' => ['nullable', 'integer', $member],
        ];
    }

    public function attributes(): array
    {
        return ['review_date' => 'data', 'scope' => 'âmbito', 'conducted_by_id' => 'quem conduz', 'approved_by_id' => 'quem aprova', 'summary' => 'conclusão', 'decisions' => 'decisões'];
    }

    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório activo mudou. Volte à revisão no laboratório correcto.',
            'participant_ids.*.in' => 'Escolha apenas participantes activos do laboratório.',
            'period_to.after_or_equal' => 'O fim do período não pode anteceder o início.',
            'period_to.before_or_equal' => 'O período não pode terminar depois da reunião.',
            'summary.required_if' => 'Escreva a conclusão antes de concluir a revisão.',
            'decisions.required_if' => 'Registe as decisões antes de concluir a revisão.',
            'approved_by_id.required_if' => 'Indique quem aprova antes de concluir a revisão.',
        ];
    }
}
