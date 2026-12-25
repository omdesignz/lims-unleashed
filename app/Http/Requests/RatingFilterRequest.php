<?php

namespace App\Http\Requests;

use App\Services\RatingLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RatingFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view_ratings') ?? false;
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        return [
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:'.today()->endOfYear()->toDateString()],
            'type' => ['nullable', Rule::in(RatingLaboratoryAccess::PORTAL_TYPES)],
            'scope' => ['nullable', Rule::in(['all', 'pending', 'mine', 'open', 'overdue', 'low', 'low_pending', 'low_overdue', 'low_closed', 'requested', 'linked', 'waiting', 'accepted', 'escalated', 'closed', 'internal', 'recheck', 'unsatisfied'])],
            'search' => ['nullable', 'string', 'max:150'],
            'criterion' => ['nullable', 'integer', 'min:1'],
            'criterion_label' => ['nullable', 'string', 'max:255'],
            'tab' => ['nullable', Rule::in(['responses', 'trends', 'invitations', 'eligible'])],
            'invitation_status' => ['nullable', Rule::in(['pending', 'completed', 'expired', 'revoked'])],
        ];
    }
}
