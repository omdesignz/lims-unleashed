<?php

namespace App\Http\Requests;

use App\Models\QualityObjective;
use App\Services\SampleLaboratoryAccess;
use App\Support\QualityIndicators;
use Illuminate\Validation\Rule;

class QualityObjectiveRequest extends QualityRecordRequest
{
    protected const FIGURES = ['target', 'value', 'baseline'];

    protected function permission(): string
    {
        return $this->routeIs('quality-objectives.measure') && ! $this->user()->can(QualityObjective::MANAGE)
            ? 'view_occurrences' : QualityObjective::MANAGE;
    }

    protected function fields(): array
    {
        $figure = ['numeric', 'decimal:0,4', 'between:-999999999,999999999'];

        return match (true) {
            $this->routeIs('quality-objectives.store', 'quality-objectives.update') => [
                ...($this->routeIs('quality-objectives.store') ? [
                    'previous_id' => ['nullable', 'required_with:previous_revision', 'integer', 'min:1'],
                    'previous_revision' => ['nullable', 'required_with:previous_id', 'string', 'size:64'],
                ] : []),
                'title' => ['required', 'string', 'max:200'],
                'definition' => ['nullable', 'string', 'max:2000'],
                'baseline' => ['nullable', ...$figure],
                'plan' => ['nullable', 'string', 'max:5000'],
                'source' => ['required', Rule::in([QualityObjective::MANUAL, ...array_keys(QualityIndicators::CATALOGUE)])],
                'unit' => ['nullable', 'string', 'max:30'],
                'direction' => ['required', Rule::in(array_keys(QualityObjective::DIRECTIONS))],
                'target' => ['required', ...$figure],
                'frequency' => ['required', Rule::in(array_keys(QualityObjective::FREQUENCIES))],
                'owner_id' => $this->member($this->route('objective') ? QualityObjective::query()->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())->find($this->route('objective'))?->owner_id : null),
                'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:9999-12-31'],
                'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            ],
            $this->routeIs('quality-objectives.measure') => [
                'period_start' => ['required', 'date_format:Y-m-d'],
                'value' => ['nullable', ...$figure],
                'note' => ['nullable', 'string', 'max:2000'],
                'reason' => ['nullable', 'string', 'max:2000'],
                'period_revision' => ['nullable', 'string', 'size:64'],
                ...ObjectiveFollowUpRequest::evidence(),
            ],
            $this->routeIs('quality-objectives.close') => [
                'conclusion' => ['required', 'string', 'max:5000'],
                'acknowledge_absence' => ['sometimes', 'boolean'],
                'progress_revision' => ['required', 'string', 'size:64'],
                ...ObjectiveFollowUpRequest::evidence(),
            ],
            $this->routeIs('quality-objectives.reopen') => ['reason' => ['required', 'string', 'max:2000']],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'ends_on.after_or_equal' => 'O fim não pode ser anterior ao início.',
            'progress_revision.required' => 'Volte a consultar os resultados antes de encerrar.',
            'reason.required' => 'Explique o motivo da reabertura.',
            '*.decimal' => 'Use no máximo quatro casas decimais.',
            'conclusion.required' => 'Escreva o que se conseguiu e o que se segue.',
        ];
    }
}
