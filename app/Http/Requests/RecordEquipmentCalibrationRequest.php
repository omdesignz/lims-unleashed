<?php

namespace App\Http\Requests;

use App\Actions\RecordEquipmentCalibration;
use App\Models\InventoryItem;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordEquipmentCalibrationRequest extends FormRequest
{
    public function authorize(SampleLaboratoryAccess $access): bool
    {
        $item = $this->route('item');
        abort_unless($item instanceof InventoryItem && (int) $item->lab_id === $access->activeLabId()
            && InventoryItem::query()->equipment()->whereKey($item->id)->exists(), 404);

        return RecordEquipmentCalibration::allowed($this) && (! $this->input('reference_ids')
            || ($this->user()->can('view_calibrations') && $this->user()->can('view_iequipments')));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'reference_ids' => ['nullable', 'list', 'array', 'max:20'],
            'reference_ids.*' => ['integer', 'distinct', 'min:1'],
            'revision' => ['required_with:reference_ids', 'string', 'size:64'],
            'context_lab_id' => ['required_with:revision', 'integer', Rule::in([$access->activeLabId()])],
            'affected_from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:calibration_date'],
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
            'kind' => ['required', Rule::in(array_keys(RecordEquipmentCalibration::CATEGORIES))],
            'outcome' => ['required', Rule::in(array_keys(RecordEquipmentCalibration::OUTCOMES))],
            'calibration_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'as_found_failed' => ['exclude_unless:outcome,adjusted', 'sometimes', 'boolean'],
            'next_calibration_date' => ['exclude_if:outcome,failed,pending', 'required', 'date_format:Y-m-d', 'after:calibration_date'],
            'performed_by' => ['required', 'string', 'max:255'],
            'supplier_id' => ['exclude_unless:kind,external', 'nullable', 'integer', Rule::exists('i_suppliers', 'id')->whereNull('deleted_at')],
            'certificate_number' => ['nullable', 'string', 'max:255'],
            'range' => ['nullable', 'string', 'max:255'],
            'tolerance' => ['nullable', 'string', 'max:255'],
            'standards_used' => ['nullable', 'string', 'max:1000'],
            'measurement_before' => ['nullable', 'string', 'max:255'],
            'measurement_after' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'calibration_date.before_or_equal' => 'A calibração não pode ter uma data futura.',
            'next_calibration_date.required' => 'Indique até quando a calibração é válida.',
            'next_calibration_date.after' => 'A próxima calibração tem de ser depois desta.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'calibration_date' => 'data da calibração',
            'next_calibration_date' => 'próxima calibração',
            'performed_by' => 'executada por',
            'supplier_id' => 'prestador',
            'certificate_number' => 'número do certificado',
        ];
    }
}
