<?php

namespace App\Http\Requests;

use App\Models\ReferenceMaterialCertificate;
use App\Services\ReferenceMaterialRegister;
use Illuminate\Validation\Rule;

class ReviewMaterialCertificateRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'approve_calibrations';
    }

    public function authorize(): bool
    {
        return parent::authorize() && ReferenceMaterialRegister::reviewer($this->user())
            && (! $this->boolean('release') || $this->user()->can('edit_inventory'));
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $rules = [
            'decision' => ['required', Rule::in(['approved', 'returned', 'withdrawn'])],
            'review_note' => ['required', 'string', 'min:5', 'max:2000'],
            'release' => ['sometimes', 'boolean', 'prohibited_unless:decision,approved'],
        ];
        foreach (array_keys(ReferenceMaterialCertificate::CHECKS) as $key) {
            $rules[$key] = ['accepted_if:decision,approved'];
        }

        return $rules;
    }
}
