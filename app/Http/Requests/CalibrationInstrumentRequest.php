<?php

namespace App\Http\Requests;

use App\Models\CalibrationProcedure;
use App\Models\InventoryItem;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CalibrationInstrumentRequest extends FormRequest
{
    private const FIGURES = ['range_min', 'range_max', 'resolution', 'tolerance'];

    public function authorize(): bool
    {
        return $this->user()->can($this->isMethod('post') ? 'add_calibrations' : 'edit_calibrations');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $labId = app(SampleLaboratoryAccess::class)->activeLabId();

        return [
            'code' => ['nullable', 'string', 'max:30', Rule::unique('calibration_instruments')->where('lab_id', $labId)->ignore($this->route('instrument'))],
            'name' => ['required', 'string', 'max:200'],
            'discipline' => ['required', Rule::in(array_keys(CalibrationProcedure::DISCIPLINES))],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'inventory_item_id' => ['nullable', 'integer', 'prohibits:customer_id', Rule::exists('i_items', 'id')->where('lab_id', $labId)->whereNull('deleted_at')
                ->where(fn (Builder $query): Builder => $query->whereIn('id', InventoryItem::equipment()
                    ->whereDoesntHave('equipmentControl', fn ($control) => $control->where('state', 'retired'))->select('id')))],
            'calibration_procedure_id' => ['nullable', 'integer', Rule::exists('calibration_procedures', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'customer_tag' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:200'],
            'unit' => ['required', 'string', 'max:20'],
            'range_min' => ['nullable', 'numeric', 'between:-1000000000,1000000000'],
            'range_max' => ['nullable', 'numeric', 'between:-1000000000,1000000000', ...($this->filled('range_min') ? ['gt:range_min'] : [])],
            'resolution' => ['nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'accuracy_class' => ['nullable', 'string', 'max:60'],
            'tolerance' => ['nullable', 'array'],
            'tolerance.absolute' => ['nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'tolerance.percent_reading' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'tolerance.percent_span' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'interval_months' => ['nullable', 'integer', 'between:1,120'],
            'status' => ['sometimes', Rule::in(['active', 'retired'])],
            'notes' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nome', 'unit' => 'unidade', 'range_min' => 'mínimo da escala', 'range_max' => 'máximo da escala', 'resolution' => 'resolução',
            'interval_months' => 'periodicidade', 'inventory_item_id' => 'equipamento do inventário', 'customer_id' => 'cliente',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_map(CalibrationProcedureRequest::decimals(...), $this->only(self::FIGURES)));
    }
}
