<?php

namespace App\Http\Requests;

class RecordCalibrationReferenceRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_samples';
    }

    public function authorize(): bool
    {
        return parent::authorize() && $this->user()->can('view_samples') && $this->user()->can('view_calibrations');
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        return [
            'reference_ids' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'reference_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'used_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'purpose' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
