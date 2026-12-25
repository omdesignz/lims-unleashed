<?php

namespace App\Http\Requests;

class SupplierCaseRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_isuppliers';
    }

    public function authorize(): bool
    {
        return parent::authorize() && $this->user()->can('view_isuppliers')
            && $this->user()->can('view_occurrences') && $this->user()->can('edit_occurrences');
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        return [
            'non_conformity_id' => ['required', 'integer', 'min:1'],
            'case_revision' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
