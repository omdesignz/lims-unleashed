<?php

namespace App\Http\Requests;

use App\Models\CalibrationProcedure;
use App\Models\CalibrationStandard;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Validation\Rule;

class CalibrationStandardRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'manage_calibration_resources';
    }

    public function authorize(): bool
    {
        return parent::authorize() && $this->user()->can('view_calibrations')
            && (! $this->filled('inventory_item_id') || $this->user()->can('view_iequipments'));
    }

    /** @return array<string, mixed> */
    protected function fields(): array
    {
        $labId = app(SampleLaboratoryAccess::class)->activeLabId();
        $used = $this->route('standard')?->certificates()->where('decision', '!=', 'cancelled')->exists() ?? false;

        return [
            'code' => ['required', 'string', 'max:60', Rule::unique('calibration_standards')->where('lab_id', $labId)->ignore($this->route('standard'))],
            'name' => ['required', 'string', 'max:200'],
            'discipline' => ['required', Rule::in(array_keys(CalibrationProcedure::DISCIPLINES))],
            // Results already rest on how this standard is read and in what unit.
            'kind' => ['required', Rule::in($used ? [$this->route('standard')->kind] : array_keys(CalibrationStandard::KINDS))],
            'unit' => ['required', 'string', 'max:20', ...($used ? [Rule::in([$this->route('standard')->unit])] : [])],
            'inventory_item_id' => ['nullable', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'status' => ['required', Rule::in(array_keys(CalibrationStandard::STATUSES))],
            'status_reason' => ['nullable', 'required_unless:status,active', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['code' => 'código', 'name' => 'nome', 'unit' => 'unidade', 'kind' => 'tipo', 'status' => 'estado', 'status_reason' => 'motivo'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'kind.in' => 'Este padrão já foi usado em calibrações: o tipo não pode mudar.',
            'unit.in' => 'Este padrão já foi usado em calibrações: a unidade não pode mudar.',
            'status_reason.required_unless' => 'Diga porque é que o padrão sai de uso.',
        ];
    }
}
