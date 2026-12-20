<?php

namespace App\Http\Requests;

use App\Models\QualityObjective;
use App\Services\SampleLaboratoryAccess;
use App\Support\QualityIndicators;
use Illuminate\Validation\Rule;

class QualityObjectiveRequest extends QualityRecordRequest
{
    protected const FIGURES = ['target', 'value'];

    protected function permission(): string
    {
        return QualityObjective::MANAGE;
    }

    protected function fields(): array
    {
        $figure = ['numeric', 'between:-999999999,999999999'];

        return match (true) {
            $this->routeIs('quality-objectives.store', 'quality-objectives.update') => [
                'title' => ['required', 'string', 'max:200'],
                'plan' => ['nullable', 'string', 'max:5000'],
                'source' => ['required', Rule::in([QualityObjective::MANUAL, ...array_keys(QualityIndicators::CATALOGUE)])],
                'unit' => ['nullable', 'string', 'max:30'],
                'direction' => ['required', Rule::in(array_keys(QualityObjective::DIRECTIONS))],
                'target' => ['required', ...$figure],
                'frequency' => ['required', Rule::in(array_keys(QualityObjective::FREQUENCIES))],
                'owner_id' => $this->member($this->route('objective') ? QualityObjective::query()->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())->find($this->route('objective'))?->owner_id : null),
                'starts_on' => ['required', 'date_format:Y-m-d'],
                'ends_on' => ['nullable', 'date_format:Y-m-d', 'after:starts_on'],
            ],
            $this->routeIs('quality-objectives.measure') => [
                'period_start' => ['required', 'date_format:Y-m-d'],
                'value' => ['nullable', ...$figure],
                'note' => ['nullable', 'string', 'max:2000'],
            ],
            $this->routeIs('quality-objectives.close') => ['conclusion' => ['required', 'string', 'max:5000']],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'ends_on.after' => 'O fim tem de ser depois do início.',
            'conclusion.required' => 'Escreva o que se conseguiu e o que se segue.',
        ];
    }
}
