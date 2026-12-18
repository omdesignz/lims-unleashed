<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LaboratoryMetricsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view_samples') ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'date' => ['nullable', 'array:start,end'],
            'date.start' => ['nullable', 'date_format:Y-m-d'],
            'date.end' => ['nullable', 'date_format:Y-m-d', ...($this->filled('date.start') ? ['after_or_equal:date.start'] : [])],
        ];
    }
}
