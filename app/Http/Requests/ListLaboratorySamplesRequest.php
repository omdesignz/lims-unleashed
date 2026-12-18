<?php

namespace App\Http\Requests;

use App\Support\SampleDeadline;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListLaboratorySamplesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->routeIs('dashboard') || $this->user()?->can('view_samples');
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $fields = [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(SampleDeadline::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];

        return $this->routeIs('dashboard') ? $fields : $fields + [
            'due' => ['nullable', Rule::in(['overdue'])],
            'per_page' => ['sometimes', 'integer', Rule::in([25, 50, 100])],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('search'))) {
            $this->merge(['search' => trim($this->input('search'))]);
        }
    }
}
