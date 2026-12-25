<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ReviewCalibrationReferenceRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'approve_calibrations';
    }

    public function authorize(): bool
    {
        return parent::authorize() && $this->user()->can('view_calibrations');
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        return [
            'decision' => ['required', Rule::in(['approved', 'returned'])],
            'review_note' => ['required', 'string', 'min:5', 'max:3000'],
        ];
    }
}
