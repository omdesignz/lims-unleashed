<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use App\Services\SupplierMonitoring;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view_isuppliers');
    }

    /** @return array<string,mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'metric' => ['required', 'string', Rule::in(array_keys(SupplierMonitoring::GROUPS))],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
        ];
    }
}
