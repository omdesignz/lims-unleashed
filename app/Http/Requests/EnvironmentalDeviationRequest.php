<?php

namespace App\Http\Requests;

use App\Models\EnvironmentalDeviation;
use Illuminate\Validation\Rule;

class EnvironmentalDeviationRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_temperatures';
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $id = ['required', 'integer', 'min:1'];
        $note = ['required', 'string', 'min:3', 'max:5000'];
        $time = ['required', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s,Y-m-d H:i:s', 'before_or_equal:now'];
        $assignment = ['owner_id' => $id, 'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']];
        $lots = ['lot_ids' => ['array', 'max:100'], 'lot_ids.*' => ['required', 'integer', 'min:1', 'distinct']];

        return [
            'operation' => ['required', Rule::in(array_keys(EnvironmentalDeviation::EVENTS))],
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
            ...array_fill_keys(['state', 'verified_by_id', 'verified_at', 'condition_id', 'events', 'lab_id'], ['prohibited']),
            ...match ($this->input('operation')) {
                'contain' => [
                    ...$assignment, 'containment' => $note, 'impact' => $note, 'affected_from' => $time, ...$lots,
                ],
                'assign' => [...$assignment, 'reason' => $note],
                'impact' => [...$lots, 'lot_ids' => ['required', 'array', 'min:1', 'max:100'], 'reason' => $note],
                'exclude' => ['impact_id' => $id, 'reason' => $note],
                'investigate' => [
                    'cause' => $note, 'correction' => $note, 'corrected_at' => $time,
                    'disposition' => ['required', Rule::in(['local', 'escalate'])], 'rationale' => $note,
                ],
                'link' => ['non_conformity_id' => $id, 'case_revision' => ['required', 'integer', 'min:0'], 'reason' => $note],
                'verify' => ['recovery_id' => $id, 'recovery_revision' => ['required', 'string', 'size:64'], 'verification' => $note],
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
            'lot_ids.required' => 'Escolha pelo menos um lote de CQ.',
            'corrected_at.before_or_equal' => 'A correcção não pode estar no futuro.',
            'affected_from.before_or_equal' => 'Indique quando o impacto pode ter começado.',
            'recovery_id.required' => 'Registe uma nova leitura no mesmo ponto após a correcção.',
            'verification.required' => 'Documente a confirmação da recuperação.',
            'attachment_files.*.max' => 'Cada ficheiro pode ter até 10 MB.',
        ];
    }
}
