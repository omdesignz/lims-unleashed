<?php

namespace App\Http\Requests;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Services\SampleLaboratoryAccess;
use App\Support\AuditChecklist;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InternalAuditRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return InternalAudit::MANAGE;
    }

    protected function fields(): array
    {
        $clauses = ['array'];
        $clause = ['string', Rule::in(array_map(strval(...), array_keys(AuditChecklist::CLAUSES)))];

        return match (true) {
            $this->routeIs('internal-audits.store', 'internal-audits.update') => [
                'title' => ['required', 'string', 'max:200'],
                'kind' => ['required', Rule::in(array_keys(InternalAudit::KINDS))],
                'scope' => ['nullable', 'string', 'max:5000'],
                'criteria' => ['nullable', 'string', 'max:500'],
                'department_id' => ['nullable', 'integer', 'exists:departments,id'],
                'lead_auditor_id' => $this->member($this->held('lead_auditor_id')),
                'auditor_ids' => ['nullable', 'array', 'max:10'],
                'auditor_ids.*' => ['distinct', ...array_slice($this->member(...($this->held('auditor_ids') ?? [])), 1)],
                'external_auditor' => ['nullable', 'string', 'max:200', Rule::requiredIf($this->input('kind') === 'external')],
                'auditee_id' => $this->member($this->held('auditee_id')),
                'planned_from' => ['required', 'date_format:Y-m-d'],
                'planned_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:planned_from'],
                ...($this->routeIs('internal-audits.store') ? ['clauses' => ['nullable', ...$clauses], 'clauses.*' => $clause] : []),
            ],
            $this->routeIs('internal-audits.checks.starter') => ['clauses' => ['required', 'min:1', ...$clauses], 'clauses.*' => $clause],
            $this->routeIs('internal-audits.checks.store', 'internal-audits.checks.update') => [
                'clause' => ['nullable', 'string', 'max:20', 'regex:/^[4-8](\.\d{1,2}){0,4}$/'],
                'question' => ['required', 'string', 'max:2000'],
                'verdict' => ['nullable', Rule::in(array_keys(AuditCheck::VERDICTS))],
                'evidence' => ['nullable', 'string', 'max:10000', Rule::requiredIf(in_array($this->input('verdict'), AuditCheck::FINDINGS, true))],
                'non_conformity_id' => ['nullable', 'integer', Rule::exists('v_non_conformities', 'id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())],
            ],
            $this->routeIs('internal-audits.close') => [
                'strengths' => ['nullable', 'string', 'max:10000'],
                'conclusion' => ['required', 'string', 'max:10000'],
            ],
            $this->routeIs('internal-audits.cancel') => ['reason' => ['required', 'string', 'max:1000']],
            default => [],
        };
    }

    /** Nobody audits the work they answer for. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $auditee = $this->input('auditee_id');
            if ($auditee && in_array((int) $auditee, array_map(intval(...), [...(array) $this->input('auditor_ids', []), $this->input('lead_auditor_id')]), true)) {
                $validator->errors()->add('auditee_id', 'Quem responde pela área não pode auditá-la.');
            }
        }];
    }

    private function held(string $field): mixed
    {
        $id = $this->route('audit');

        return $id === null ? null : InternalAudit::query()->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())->find($id)?->{$field};
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'planned_until.after_or_equal' => 'O fim não pode ser antes do início.',
            'external_auditor.required' => 'Indique quem faz a auditoria externa.',
            'evidence.required' => 'Escreva o que viu: uma constatação sem evidência não se sustenta.',
            'clause.regex' => 'Escreva o número da cláusula, como 7.8 ou 7.8.2.',
            'conclusion.required' => 'Escreva a conclusão da auditoria.',
        ];
    }
}
