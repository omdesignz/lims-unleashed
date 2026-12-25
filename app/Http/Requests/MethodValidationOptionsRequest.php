<?php

namespace App\Http\Requests;

use App\Models\MethodValidation;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MethodValidationOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can(MethodValidation::MANAGE);
    }

    /** @return array<string,mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
            'kind' => ['required', 'in:material,usage,control,budget'],
            'search' => ['nullable', 'string', 'max:180'],
            'entry' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
