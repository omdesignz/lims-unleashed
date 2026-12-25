<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EnvironmentalConditionFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view_temperatures') ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:critical,pending,within_limits,archived,unresolved,verified'],
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'manual' => ['nullable', 'boolean'],
            'reading' => ['nullable', 'integer', 'min:1'],
            'equipment_id' => ['nullable', 'integer', 'min:1', Rule::prohibitedIf(! $this->user()->can('view_iequipments'))],
            'area' => ['nullable', 'string', 'max:255'],
            'period' => ['nullable', 'integer', 'in:7,30,90'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('from'), ['after_or_equal:from'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'to.after_or_equal' => 'A data final deve ser igual ou posterior à data inicial.',
            'period.in' => 'Escolha um período de 7, 30 ou 90 dias.',
        ];
    }
}
