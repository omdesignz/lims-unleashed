<?php

namespace App\Http\Requests;

use App\Services\ManagementReviewBriefing;
use Illuminate\Validation\Rule;

class ReviewMinutesRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_occurrences';
    }

    protected function fields(): array
    {
        return [
            'operation' => ['required', Rule::in(['assess', 'submit', 'approve', 'return', 'reopen'])],
            'reason' => ['nullable', 'required_if:operation,return,reopen', 'string', 'max:2000'],
            'input_key' => ['nullable', 'required_if:operation,assess', Rule::in(array_keys(ManagementReviewBriefing::TOPICS))],
            'assessment' => ['nullable', 'required_if:operation,assess', Rule::in(array_keys(ManagementReviewBriefing::ASSESSMENTS))],
            'note' => ['nullable', 'required_if:assessment,attention,not_applicable', 'string', 'max:4000'],
            'input_revision' => ['required_if:operation,assess,submit', 'string', 'size:64'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reason.required_if' => 'Indique o motivo antes de confirmar.',
            'note.required_if' => 'Registe a análise que fundamenta esta avaliação.',
            'input_revision.required_if' => 'Actualize as entradas antes de continuar.',
        ];
    }
}
