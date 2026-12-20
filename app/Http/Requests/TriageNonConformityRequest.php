<?php

namespace App\Http\Requests;

use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TriageNonConformityRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        abort_unless((int) $this->route('nonConformity')->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return ! $this->session()->has('impersonate') && $this->user()->can('edit_occurrences');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $labId = app(SampleLaboratoryAccess::class)->activeLabId();

        return [
            'workflow_revision' => ['required', 'integer', 'min:0'],
            'assigned_to_id' => ['required', 'integer', Rule::in(app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->pluck('users.id'))],
            'due_date' => ['required', 'date'],
            'severity' => ['required', Rule::in(['low', 'medium', 'high', 'critical'])],
            'status' => ['required', Rule::in(['opened', 'in_progress'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['assigned_to_id.in' => 'O responsável deve ser um membro activo e verificado deste laboratório.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['assigned_to_id' => 'responsável', 'due_date' => 'prazo', 'severity' => 'severidade', 'status' => 'estado'];
    }
}
