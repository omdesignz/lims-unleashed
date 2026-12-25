<?php

namespace App\Http\Requests;

use App\Models\QualityObjective;
use App\Services\ObjectiveConnections;
use Illuminate\Validation\Rule;

class ObjectiveFollowUpRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return $this->input('operation') === 'implement' && ! $this->user()->can(QualityObjective::MANAGE)
            ? 'view_occurrences' : QualityObjective::MANAGE;
    }

    protected function fields(): array
    {
        $op = $this->input('operation');

        return [
            'operation' => ['required', Rule::in(['document_gap', 'plan', 'implement', 'reassign', 'verify', 'rework', 'link', 'unlink'])],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_revision' => ['required', 'string', 'size:64'],
            'note' => [Rule::requiredIf(! in_array($op, ['plan', 'link'], true)), 'nullable', 'string', 'max:5000'],
            ...($op === 'plan' ? [
                'analysis' => ['required', 'string', 'max:3000'],
                'action_plan' => ['required', 'string', 'max:3000'],
                'criterion' => ['required', 'string', 'max:2000'],
                'owner_id' => ['required', 'integer', 'min:1'],
                'reviewer_id' => ['required', 'integer', 'different:owner_id', 'min:1'],
                'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'verify_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:due_on'],
            ] : []),
            ...($op === 'reassign' ? [
                'reviewer_id' => ['required', 'integer', 'min:1'],
                'verify_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            ] : []),
            ...(in_array($op, ['link', 'unlink'], true) ? [
                'source_type' => ['required', Rule::in(ObjectiveConnections::TYPES)],
                'source_id' => ['required', 'integer', 'min:1'],
                'source_stamp' => [Rule::requiredIf($op === 'link'), 'nullable', 'string', 'size:64'],
            ] : self::evidence()),
            ...($op === 'verify' ? [
                'confirmation_start' => ['nullable', 'date_format:Y-m-d', 'after:period_start'],
                'confirmation_revision' => ['required_with:confirmation_start', 'nullable', 'string', 'size:64'],
            ] : []),
        ];
    }

    /** @return array<string,array<int,string>> */
    public static function evidence(): array
    {
        return [
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reviewer_id.different' => 'A verificação cabe a outra pessoa.',
            'due_on.after_or_equal' => 'O prazo não pode ser anterior a hoje.',
            'verify_on.after_or_equal' => $this->input('operation') === 'reassign' ? 'O prazo não pode ser anterior a hoje.' : 'A verificação deve ser prevista para o dia da execução ou depois.',
            'note.required' => 'Descreva o que constatou e a evidência utilizada.',
        ];
    }
}
