<?php

namespace App\Http\Requests;

use App\Services\ReagentQualityControl;

class RecordQualityReagentRequest extends QualityRecordRequest
{
    protected const FIGURES = ['quantity'];

    protected function permission(): string
    {
        return 'edit_samples';
    }

    public function authorize(): bool
    {
        return parent::authorize() && ReagentQualityControl::canRecord($this->user())
            && (! $this->filled('equipment_id') || $this->user()->can('view_iequipments'));
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        return [
            'open_control' => ['sometimes', 'boolean'],
            'material_certificate_id' => ['nullable', 'integer', 'min:1'],
            'batch_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['bail', 'required', 'numeric', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D', 'min:0.0001'],
            'used_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'purpose' => ['required', 'string', 'min:3', 'max:500'],
            'equipment_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
