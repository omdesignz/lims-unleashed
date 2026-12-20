<?php

namespace App\Http\Requests;

use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Changes to an order already in the laboratory. */
class CalibrationJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('edit_calibrations');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $labId = app(SampleLaboratoryAccess::class)->activeLabId();

        return [
            'revision' => ['required', 'integer'],
            'calibration_procedure_id' => ['required', 'integer', Rule::exists('calibration_procedures', 'id')->where('lab_id', $labId)->where('status', 'active')->whereNull('deleted_at')],
            'received_at' => ['required', 'date', 'before_or_equal:today'],
            'due_at' => ['nullable', 'date', 'after_or_equal:received_at'],
            'site' => ['required', Rule::in(['laboratory', 'customer'])],
            'site_address' => ['nullable', 'required_if:site,customer', 'string', 'max:255'],
            'customer_reference' => ['nullable', 'string', 'max:120'],
            'condition_notes' => ['nullable', 'string', 'max:2000'],
            'conformity_requested' => ['required', 'boolean'],
            'interval_agreed' => ['required', 'boolean'],
            'technician_id' => ['nullable', 'integer', Rule::in(app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->pluck('users.id'))],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'calibration_procedure_id' => 'procedimento', 'received_at' => 'data de recepção', 'due_at' => 'prazo',
            'site_address' => 'local', 'technician_id' => 'técnico',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['calibration_procedure_id.exists' => 'Escolha um procedimento em vigor.', 'site_address.required_if' => 'Indique onde foi feita a calibração.'];
    }
}
