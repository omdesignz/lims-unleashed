<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use App\Support\OccurrenceQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterOccurrencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(SampleLaboratoryAccess::class)->activeLabId();

        return $this->user()->can('view_occurrences');
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'filter' => ['nullable', 'in:trashed'],
            'stage' => ['nullable', Rule::in([...OccurrenceQuery::STAGES, 'overdue'])],
            'date' => ['nullable', 'array:start,end'],
            'date.start' => ['required_with:date.end', 'nullable', 'date'],
            'date.end' => ['required_with:date.start', 'nullable', 'date', 'after_or_equal:date.start'],
        ];
    }
}
