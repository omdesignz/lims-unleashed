<?php

namespace App\Http\Requests;

use App\Models\ManagementReview;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Validation\Rule;

class UpdateManagementReviewRequest extends StoreManagementReviewRequest
{
    public function authorize(): bool
    {
        $review = $this->route('managementReview');
        abort_unless($review instanceof ManagementReview && $review->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return ! $this->session()->has('impersonate') && $this->user()->can('edit_occurrences');
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        $rules = parent::rules();
        foreach (['summary', 'decisions', 'approved_by_id'] as $field) {
            $rules[$field][] = 'required_if:status,completed';
        }

        return [
            ...$rules,
            'status' => ['required', Rule::in(ManagementReview::STATUSES)],
            'revision' => ['nullable', 'string', 'size:64'],
        ];
    }
}
