<?php

namespace App\Http\Requests;

use App\Support\ComplaintQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ComplaintFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view_occurrences') ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', Rule::in(ComplaintQuery::STATUSES)],
            'severity' => ['nullable', Rule::in(ComplaintQuery::SEVERITIES)],
            'scope' => ['nullable', Rule::in(['mine', 'unassigned', 'unacknowledged', 'critical'])],
        ];
    }
}
