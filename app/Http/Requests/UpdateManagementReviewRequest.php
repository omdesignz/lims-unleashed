<?php

namespace App\Http\Requests;

use App\Models\ManagementReview;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateManagementReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        $review = $this->route('managementReview');
        abort_unless($review instanceof ManagementReview && (int) $review->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return $this->user()?->can('edit_occurrences') ?? false;
    }

    /**
     * A review is only concluded with its conclusion, its decisions and who approved them.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $member = Rule::exists('lab_user', 'user_id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId());

        return [
            'status' => ['required', Rule::in(ManagementReview::STATUSES)],
            'review_date' => ['sometimes', 'required', 'date'],
            'scope' => ['sometimes', 'nullable', 'string', 'max:255'],
            'conducted_by_id' => ['sometimes', 'nullable', 'integer', $member],
            'summary' => ['nullable', 'required_if:status,completed', 'string', 'max:20000'],
            'decisions' => ['nullable', 'required_if:status,completed', 'string', 'max:20000'],
            'risks_and_opportunities' => ['nullable', 'string', 'max:20000'],
            'improvements' => ['nullable', 'string', 'max:20000'],
            'approved_by_id' => ['nullable', 'required_if:status,completed', 'integer', $member],
            'revision' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'summary.required_if' => 'Escreva a conclusão antes de concluir a revisão.',
            'decisions.required_if' => 'Registe as decisões antes de concluir a revisão.',
            'approved_by_id.required_if' => 'Indique quem aprova antes de concluir a revisão.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['review_date' => 'data', 'scope' => 'âmbito', 'conducted_by_id' => 'quem conduz', 'approved_by_id' => 'quem aprova', 'summary' => 'conclusão', 'decisions' => 'decisões'];
    }
}
