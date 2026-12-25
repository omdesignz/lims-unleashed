<?php

namespace App\Http\Requests;

use App\Models\InternalAudit;
use Illuminate\Validation\Rule;

class AuditFollowUpRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return $this->input('operation') === 'note' && ! $this->user()->can(InternalAudit::MANAGE)
            ? 'view_occurrences' : InternalAudit::MANAGE;
    }

    protected function fields(): array
    {
        return [
            'operation' => ['required', Rule::in(['plan', 'note', 'complete', 'reopen', 'link', 'unlink'])],
            'note' => ['required', 'string', 'max:5000'],
            'attachment_files' => [Rule::prohibitedIf(! in_array($this->input('operation'), ['note', 'complete'], true)), 'nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
            'owner_id' => ['required_if:operation,plan', 'integer', 'min:1'],
            'due_on' => ['required_if:operation,plan', 'date_format:Y-m-d'],
            'non_conformity_id' => ['required_if:operation,link', 'integer', 'min:1'],
            'case_revision' => ['required_if:operation,link', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'owner_id.required_if' => 'Indique quem acompanha a constatação.',
            'due_on.required_if' => 'Indique a data de revisão.',
            'note.required' => 'Registe a evidência ou o motivo desta decisão.',
            'non_conformity_id.required_if' => 'Escolha o dossier a ligar.',
            'case_revision.required_if' => 'Consulte a versão actual do dossier.',
        ];
    }
}
