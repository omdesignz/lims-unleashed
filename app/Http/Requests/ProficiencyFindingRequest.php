<?php

namespace App\Http\Requests;

use App\Models\ProficiencyFinding;
use Illuminate\Validation\Rule;

class ProficiencyFindingRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_proficiency_tests';
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $id = ['required', 'integer', 'min:1'];
        $note = ['required', 'string', 'min:3', 'max:5000'];
        $assignment = ['owner_id' => $id, 'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']];
        $lots = ['lot_ids' => ['array', 'max:100'], 'lot_ids.*' => ['required', 'integer', 'min:1', 'distinct']];
        $byDocument = $this->input('evidence') === 'document';

        return [
            'operation' => ['required', Rule::in(array_keys(ProficiencyFinding::EVENTS))],
            'key' => ['required', 'string', 'max:255'],
            'attachment_files' => ['array', 'max:10', ...($this->input('operation') === 'verify' && $byDocument ? ['required', 'min:1'] : ['nullable'])],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
            ...array_fill_keys(['state', 'verified_by_id', 'verified_at', 'proficiency_test_id', 'events', 'lab_id'], ['prohibited']),
            ...match ($this->input('operation')) {
                'assess' => [...$assignment, 'impact' => $note, ...$lots],
                'assign' => [...$assignment, 'reason' => $note],
                'impact' => [...$lots, 'lot_ids' => ['required', 'array', 'min:1', 'max:100'], 'reason' => $note],
                'exclude' => ['impact_id' => $id, 'reason' => $note],
                'investigate' => ['cause' => $note, 'correction' => $note, 'corrected_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'rationale' => $note],
                'link' => ['non_conformity_id' => $id, 'case_revision' => ['required', 'integer', 'min:0'], 'reason' => $note],
                'verify' => [
                    'evidence' => ['required', Rule::in(array_keys(ProficiencyFinding::EVIDENCE))],
                    'evidence_id' => $byDocument ? ['prohibited'] : $id, 'verification' => $note,
                ],
                'reopen', 'return' => ['reason' => $note],
                default => [],
            },
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return parent::messages() + [
            'owner_id.required' => 'Escolha o responsável pelo seguimento.',
            'due_on.after_or_equal' => 'Defina um prazo a partir de hoje.',
            'impact.required' => 'Descreva o efeito nos resultados já emitidos.',
            'lot_ids.required' => 'Escolha pelo menos um lote de CQ.',
            'corrected_on.before_or_equal' => 'A correcção não pode estar no futuro.',
            'rationale.required' => 'Explique porque não é precisa uma não conformidade.',
            'evidence_id.required' => 'Escolha a ronda ou a carta que mostra a recuperação.',
            'attachment_files.required' => 'Anexe o documento que mostra a recuperação.',
            'verification.required' => 'Escreva o que confirma a eficácia.',
            'attachment_files.*.max' => 'Cada ficheiro pode ter até 10 MB.',
        ];
    }
}
