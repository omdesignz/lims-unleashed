<?php

namespace App\Http\Requests;

use App\Actions\RecordCompetence;
use App\Models\CompetencePlan;
use App\Services\CompetenceSources;
use Illuminate\Validation\Rule;

class CompetencePlanRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_users';
    }

    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && (CompetencePlan::manages($this->user())
            || ($this->routeIs('competence-plans.work') && in_array($this->input('operation'), ['complete', 'assess'], true)));
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $id = ['required', 'integer', 'min:1'];
        $reason = ['required', 'string', 'max:3000'];
        $due = ['required', 'date_format:Y-m-d', 'after_or_equal:today'];
        $documents = [
            'document_version_ids' => ['sometimes', 'array', 'list', 'max:10'],
            'document_version_ids.*' => ['required', 'uuid', 'distinct'],
        ];
        $source = [
            'source_type' => ['required', 'string', Rule::in(array_keys(CompetenceSources::TYPES))],
            'source_id' => $id,
            'source_revision' => ['required', 'string', 'size:64'],
        ];
        $evidence = [
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ];
        $protected = array_fill_keys(['lab_id', 'user_id', 'status', 'qualification_id', 'qualified_by_id', 'cycle', 'events', 'authorized_from', 'is_active'], ['prohibited']);
        $schedule = [
            'trainer_id' => $id, 'assessor_id' => $id, 'programme' => $reason,
            'method' => ['required', Rule::in(array_keys(CompetencePlan::METHODS))], 'criteria' => $reason,
            'scheduled_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:due_on'],
            'minimum_score' => ['nullable', 'required_if:method,test', 'integer', 'between:1,100'],
        ];

        if ($this->routeIs('competence-plans.store')) {
            return [
                ...$protected, 'operation' => ['prohibited'],
                'user_ids' => ['required', 'list', 'array', 'min:1', 'max:50'], 'user_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
                'capability' => ['required', 'string', 'max:255', 'not_in:*'],
                'department_id' => ['nullable', 'integer', 'min:1'],
                'priority' => ['required', Rule::in(['normal', 'high'])], 'need' => $reason, 'due_on' => $due,
                'renewal_of_id' => ['nullable', 'integer', 'min:1'],
                'schedule_now' => ['sometimes', 'boolean'], ...($this->boolean('schedule_now') ? $schedule : []),
                ...$documents, 'issue_readings' => ['sometimes', 'boolean'],
                'document_version_ids' => [$this->boolean('issue_readings') ? 'required' : 'sometimes', 'array', 'list', 'max:10'],
                ...($this->filled('source_type') || $this->filled('source_id') ? $source : []),
            ];
        }
        $op = $this->input('operation');

        return [
            ...$protected, 'operation' => ['required', 'string', Rule::in(array_keys(RecordCompetence::EVENTS))],
            ...match ($op) {
                'plan' => ['due_on' => $due, ...$schedule],
                'reschedule' => ['due_on' => $due, 'assessor_id' => $id, 'reason' => $reason],
                'complete' => [
                    'trained_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                    'training_reference' => ['required', 'string', 'max:255'], 'evidence' => $reason, ...$evidence,
                ],
                'assess' => [
                    'assessed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                    'score' => ['nullable', 'integer', 'between:0,100'], 'evidence' => $reason,
                    'outcome' => ['required', Rule::in(['passed', 'retrain'])],
                    'next_steps' => ['nullable', 'required_if:outcome,retrain', 'string', 'max:3000'], ...$evidence,
                ],
                'authorize' => ['authorized_until' => ['required', 'date_format:Y-m-d', 'after:today'], 'reason' => $reason],
                'documents', 'review' => [...$documents, 'document_version_ids' => ['present', 'array', 'list', 'max:10'], 'reason' => $reason],
                'distribute' => ['version_id' => ['required', 'uuid'], 'due_on' => $due],
                'link' => [...$source, 'reason' => $reason],
                'unlink' => ['link_id' => $id, 'reason' => $reason],
                default => ['reason' => $reason],
            },
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'capability.not_in' => 'Escolha uma actividade específica, sem autorização universal.',
            'scheduled_on.before_or_equal' => 'Planeie a formação até ao prazo de conclusão.',
            'authorized_until.after' => 'A validade tem de terminar depois de hoje.',
            'minimum_score.required_if' => 'Defina a classificação mínima para a prova.',
            'user_ids.required' => 'Indique pelo menos uma pessoa.',
        ];
    }
}
