<?php

namespace App\Http\Requests;

use App\Models\ManagementReviewDecision;
use App\Services\ManagementReviewBriefing;
use App\Services\ReviewDecisionSources;
use Illuminate\Validation\Rule;

class ReviewDecisionRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return $this->user()->can('edit_occurrences') ? 'edit_occurrences' : 'view_occurrences';
    }

    protected function fields(): array
    {
        $operation = $this->input('operation');
        $proposing = in_array($operation, ['propose', 'edit'], true);

        return [
            'operation' => ['required', Rule::in(['propose', 'edit', 'discard', 'note', 'implement', 'verify', 'rework', 'reassign', 'reopen', 'withdraw'])],
            ...($proposing ? [
                'category' => ['required', Rule::in(array_keys(ManagementReviewDecision::CATEGORIES))],
                'decision' => ['required', 'string', 'max:3000'],
                'criterion' => ['required', 'string', 'max:3000'],
                'input_key' => ['nullable', Rule::in(array_keys(ManagementReviewBriefing::TOPICS))],
                'source_type' => ['nullable', 'required_with:source_id', Rule::in(array_keys(ReviewDecisionSources::TOPICS))],
                'source_id' => ['nullable', 'required_with:source_type', 'integer', 'min:1'],
                'await_resolution' => ['sometimes', 'boolean'],
            ] : []),
            ...($proposing || $operation === 'reassign' ? [
                'owner_id' => ['required', 'integer', 'min:1'],
                'due_on' => ['required', 'date_format:Y-m-d'],
                'verify_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:due_on'],
            ] : []),
            'note' => [Rule::requiredIf(! $proposing), 'nullable', 'string', 'max:5000'],
            'source_revision' => ['nullable', 'string', 'max:128'],
            'attachment_files' => [Rule::prohibitedIf(! in_array($operation, ['note', 'implement', 'verify', 'rework'], true)), 'nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'decision.required' => 'Indique o que ficou decidido.',
            'criterion.required' => 'Defina como se confirma a eficácia.',
            'owner_id.required' => 'Escolha o responsável pela execução.',
            'due_on.required' => 'Indique o prazo de execução.',
            'verify_on.required' => 'Indique a data de verificação.',
            'verify_on.after_or_equal' => 'A verificação não pode anteceder o prazo de execução.',
            'note.required' => 'Registe a evidência ou o motivo desta alteração.',
        ];
    }
}
