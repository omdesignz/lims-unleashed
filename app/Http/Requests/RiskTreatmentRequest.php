<?php

namespace App\Http\Requests;

use App\Models\QualityRisk;
use App\Services\RiskConnections;
use Illuminate\Validation\Rule;

class RiskTreatmentRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        if (in_array($this->input('operation'), ['note', 'complete', 'implement'], true) && ! $this->user()->can(QualityRisk::MANAGE)) {
            return 'view_occurrences';
        }

        return QualityRisk::MANAGE;
    }

    protected function fields(): array
    {
        $op = $this->input('operation');
        $verify = in_array($op, ['verify', 'rework'], true);
        $decide = in_array($op, ['verify', 'decide'], true);
        $files = in_array($op, ['note', 'complete', 'implement', 'verify', 'rework', 'decide', 'close'], true);

        return [
            'operation' => ['required', Rule::in(['note', 'add', 'edit', 'complete', 'undo', 'remove', 'link', 'unlink', 'condition', 'implement', 'verify', 'rework', 'decide', 'revise', 'close'])],
            'note' => [Rule::requiredIf(! in_array($op, ['link', 'add'], true)), 'nullable', 'string', 'max:5000'],
            ...($op === 'add' || $op === 'edit' ? [
                'description' => ['required', 'string', 'max:2000'], 'owner_id' => ['required', 'integer', 'min:1'],
                'due_on' => ['required', 'date_format:Y-m-d'],
            ] : []),
            ...(in_array($op, ['complete', 'edit', 'undo', 'remove'], true) ? ['measure_id' => ['required', 'integer', 'min:1']] : []),
            ...(in_array($op, ['link', 'unlink', 'condition'], true) ? [
                'source_type' => ['required', Rule::in($op === 'condition' ? RiskConnections::DEPENDENCIES : array_keys(RiskConnections::TYPES))], 'source_id' => ['required', 'integer', 'min:1'],
                'await_resolution' => [Rule::requiredIf($op === 'condition'), 'boolean'], 'source_stamp' => [Rule::requiredIf($op === 'link'), 'nullable', 'string', 'size:64'],
            ] : []),
            ...($verify ? [
                'likelihood' => ['required', 'integer', 'between:1,5'], 'impact' => ['required', 'integer', 'between:1,5'],
            ] : []),
            ...($op === 'rework' ? [
                'due_at' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'verify_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:due_at'],
            ] : []),
            ...($decide || $op === 'close' ? ['source_revision' => ['nullable', 'string', 'size:64']] : []),
            ...($decide ? [
                'close' => ['sometimes', 'boolean'],
                'next_review_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
            ] : []),
            'attachment_files' => [Rule::prohibitedIf(! $files), 'nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'note.required' => 'Registe a evidência ou o motivo desta alteração.',
            'description.required' => 'Descreva a medida a executar.',
            'owner_id.required' => 'Escolha quem executa a medida.',
            'due_on.required' => 'Indique o prazo da medida.',
            'source_id.required' => 'Seleccione o registo a associar.',
            'likelihood.required' => 'Avalie a probabilidade actual.',
            'impact.required' => 'Avalie o impacto ou o benefício actual.',
            'next_review_at.after' => 'A próxima avaliação tem de ser posterior a hoje.',
            'due_at.after_or_equal' => 'Indique um novo prazo a partir de hoje.',
            'verify_on.after_or_equal' => 'A verificação não pode anteceder o prazo de execução.',
        ];
    }
}
