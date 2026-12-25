<?php

namespace App\Http\Requests;

use App\Models\Complaint;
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
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', Rule::in(ComplaintQuery::STATUSES)],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('start_date'), 'after_or_equal:start_date')],
            'category' => ['nullable', Rule::in(array_keys(Complaint::CATEGORIES))],
            'severity' => ['nullable', Rule::in(ComplaintQuery::SEVERITIES)],
            'scope' => ['nullable', Rule::in(['mine', 'unassigned', 'unacknowledged', 'critical', 'portal', 'unread', 'review', 'follow_up', 'overdue', 'customer', 'reopened', 'recheck', 'silent', 'missed', 'accepted', 'ever_reopened'])],
        ];
    }
}
