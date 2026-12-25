<?php

namespace App\Http\Requests;

use App\Models\UncertaintyBudget;
use App\Services\MethodValidationControls;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UncertaintyControlRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can(UncertaintyBudget::MANAGE) && MethodValidationControls::readable($this->user());
    }

    /** @return array<string,mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
            'entry' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
        ];
    }
}
