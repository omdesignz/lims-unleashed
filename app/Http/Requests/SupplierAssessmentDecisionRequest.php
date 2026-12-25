<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use Illuminate\Validation\Rule;

class SupplierAssessmentDecisionRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return $this->isMethod('delete') ? 'delete_isuppliers' : 'edit_isuppliers';
    }

    public function authorize(): bool
    {
        if (! parent::authorize() || ! $this->user()->can('view_isuppliers')) {
            return false;
        }
        abort_unless($this->route('supplierAssessment')->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return true;
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        return [
            'operation' => ['required', Rule::in(['decide', 'return', 'hold', 'implement', 'verify', 'revise'])],
            'reason' => ['required', 'string', 'max:4000'],
            'confirmed' => ['required_if:operation,decide,verify,hold', 'boolean', Rule::when(in_array($this->input('operation'), ['decide', 'verify', 'hold'], true), 'accepted')],
            'attachments' => ['nullable', 'prohibited_unless:operation,implement,verify,hold', 'array', 'list', 'max:5'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
        ];
    }
}
