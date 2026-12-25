<?php

namespace App\Http\Requests;

use App\Models\QualityImprovement;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Services\ImprovementSources;
use Illuminate\Validation\Rule;

class QualityImprovementRequest extends QualityRecordRequest
{
    protected const FIGURES = ['baseline', 'target', 'result'];

    public function permission(): string
    {
        $contribution = $this->routeIs('improvements.store') || in_array($this->input('operation'), ['complete', 'note', 'verify'], true);

        return $contribution && ! $this->user()->can(QualityImprovement::MANAGE) ? 'view_occurrences' : QualityImprovement::MANAGE;
    }

    protected function fields(): array
    {
        $date = ['required', 'date_format:Y-m-d', 'after_or_equal:today'];
        $id = ['required', 'integer', 'min:1'];
        $note = ['required', 'string', 'max:4000'];
        $figure = ['numeric', 'decimal:0,4', 'between:-999999999,999999999'];
        $stamp = ['required', 'string', 'size:64'];
        $definition = [
            'title' => ['required', 'string', 'max:200'],
            'opportunity' => $note, 'benefit' => $note,
            'area' => ['required', Rule::in(array_keys(QualityRisk::AREAS))],
            'priority' => ['required', Rule::in(array_keys(QualityImprovement::PRIORITIES))],
        ];
        $source = [
            'source_type' => ['required', Rule::in(array_keys(ImprovementSources::TYPES))],
            'source_id' => $id,
            'period_start' => ['nullable', 'required_if:source_type,quality_objective', 'prohibited_unless:source_type,quality_objective', 'date_format:Y-m-d'],
            'source_stamp' => $stamp,
        ];
        $guard = [
            'lab_id' => ['prohibited'], 'status' => ['prohibited'], 'events' => ['prohibited'],
            'verified_at' => ['prohibited'], 'completed_by_id' => ['prohibited'], 'cycle' => ['prohibited'],
        ];
        if ($this->routeIs('improvements.store')) {
            return [
                ...$guard, ...$definition, 'operation' => ['prohibited'],
                ...($this->hasAny(['source_type', 'source_id', 'source_stamp', 'period_start']) ? $source : []),
            ];
        }

        $op = $this->input('operation');

        return [
            ...$guard,
            'operation' => ['required', Rule::in(['edit', 'plan', 'complete', 'verify', 'reopen', 'dismiss', 'note', 'link', 'unlink', 'reassign', 'reschedule', 'revise'])],
            ...match ($op) {
                'edit' => [...$definition, 'owner_id' => $id, 'decide_by' => $date, 'note' => $note],
                'link' => $source,
                'unlink' => ['link_id' => $id, 'note' => $note],
                'plan' => [
                    'owner_id' => $id, 'reviewer_id' => [...$id, 'different:owner_id'],
                    'method' => $note, 'verify_on' => $date,
                    'measure' => ['required', Rule::in(['manual', 'objective'])],
                    'required_links' => ['sometimes', 'array', 'list', 'max:50'],
                    'required_links.*' => [...$id, 'distinct'],
                    'actions' => ['required', 'array', 'list', 'min:1', 'max:25'],
                    'actions.*' => ['required', 'array:description,owner_id,due_on'],
                    'actions.*.description' => ['required', 'string', 'max:2000'],
                    'actions.*.owner_id' => [...$id, 'different:reviewer_id'],
                    'actions.*.due_on' => [...$date, 'before_or_equal:verify_on'],
                    'evidence_stamp' => $stamp,
                    ...($this->input('measure') === 'objective' ? [
                        'metric_link_id' => $id, 'baseline' => ['prohibited'], 'target' => ['prohibited'],
                        'direction' => ['prohibited'], 'unit' => ['prohibited'], 'indicator' => ['prohibited'],
                    ] : [
                        'indicator' => ['required', 'string', 'max:200'], 'unit' => ['required', 'string', 'max:30'],
                        'baseline' => ['required', ...$figure], 'target' => ['required', ...$figure],
                        'direction' => ['required', Rule::in(array_keys(QualityObjective::DIRECTIONS))],
                    ]),
                ],
                'reassign' => ['action_id' => $id, 'owner_id' => $id, 'due_on' => $date, 'note' => $note],
                'reschedule' => ['owner_id' => $id, 'reviewer_id' => [...$id, 'different:owner_id'], 'verify_on' => $date, 'note' => $note],
                'complete' => ['action_id' => $id, 'note' => $note, ...ObjectiveFollowUpRequest::evidence()],
                'verify' => [
                    'outcome' => ['required', Rule::in(['effective', 'ineffective'])], 'note' => $note,
                    'next_steps' => $note, 'evidence_stamp' => $stamp,
                    'result' => ['nullable', ...$figure], 'confirmation_start' => ['nullable', 'date_format:Y-m-d'],
                    'confirmation_revision' => ['nullable', 'required_with:confirmation_start', 'string', 'size:64'],
                    ...ObjectiveFollowUpRequest::evidence(),
                ],
                'note' => ['note' => $note, ...ObjectiveFollowUpRequest::evidence()],
                'reopen', 'revise', 'dismiss' => ['note' => $note],
                default => [],
            },
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reviewer_id.different' => 'A verificação deve ser independente da coordenação e da execução.',
            'actions.*.owner_id.different' => 'Escolha outra pessoa para executar a acção.',
            'actions.*.due_on.before_or_equal' => 'A execução tem de terminar até à data de verificação.',
            'actions.*.due_on.after_or_equal' => 'Escolha hoje ou uma data futura.',
            'actions.*.description.required' => 'Descreva a acção a executar.',
            'actions.*.owner_id.required' => 'Escolha o responsável pela acção.',
            'note.required' => 'Descreva a decisão ou a evidência utilizada.',
            'next_steps.required' => 'Indique o que fazer a seguir.',
            'evidence_stamp.required' => 'Actualize as origens e os resultados antes de continuar.',
            'source_stamp.required' => 'Volte a escolher um registo de origem.',
            '*.decimal' => 'Use no máximo quatro casas decimais.',
        ];
    }
}
