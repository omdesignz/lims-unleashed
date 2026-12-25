<?php

namespace App\Http\Requests;

use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Instruments that came in together: one job is opened for each. */
class CalibrationReceptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('add_calibrations');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $labId = app(SampleLaboratoryAccess::class)->activeLabId();

        return [
            'customer_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.calibration_instrument_id' => ['required', 'integer', 'distinct', Rule::exists('calibration_instruments', 'id')->where('lab_id', $labId)->where('status', 'active')->whereNull('deleted_at')],
            'items.*.calibration_procedure_id' => ['required', 'integer', Rule::exists('calibration_procedures', 'id')->where('lab_id', $labId)->where('status', 'active')->whereNull('deleted_at')],
            'items.*.condition_notes' => ['nullable', 'string', 'max:2000'],
            'received_at' => ['required', 'date', 'before_or_equal:today'],
            'due_at' => ['nullable', 'date', 'after_or_equal:received_at'],
            'site' => ['required', Rule::in(['laboratory', 'customer'])],
            'site_address' => ['nullable', 'required_if:site,customer', 'string', 'max:255'],
            'customer_reference' => ['nullable', 'string', 'max:120'],
            'conformity_requested' => ['required', 'boolean'],
            'interval_agreed' => ['required', 'boolean'],
            'technician_id' => ['nullable', 'integer', Rule::in(app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->pluck('users.id'))],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'items' => 'instrumentos', 'items.*.calibration_procedure_id' => 'procedimento', 'received_at' => 'data de recepção', 'due_at' => 'prazo',
            'site_address' => 'local', 'technician_id' => 'técnico',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'items.required' => 'Escolha pelo menos um instrumento.', 'items.*.calibration_procedure_id.required' => 'Escolha o procedimento.',
            'items.*.calibration_procedure_id.exists' => 'Escolha um procedimento em vigor.', 'site_address.required_if' => 'Indique onde será feita a calibração.',
        ];
    }
}
