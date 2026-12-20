<?php

namespace App\Http\Requests;

use App\Models\QualityRisk;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Validation\Rule;

class QualityRiskRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return QualityRisk::MANAGE;
    }

    protected function fields(): array
    {
        $scale = ['integer', 'between:1,5'];
        $lab = app(SampleLaboratoryAccess::class)->activeLabId();

        return match (true) {
            $this->routeIs('risks.store', 'risks.update') => [
                'kind' => ['required', Rule::in(array_keys(QualityRisk::KINDS))],
                'area' => ['required', Rule::in(array_keys(QualityRisk::AREAS))],
                'title' => ['required', 'string', 'max:200'],
                'cause' => ['nullable', 'string', 'max:5000'],
                'effect' => ['nullable', 'string', 'max:5000'],
                'controls' => ['nullable', 'string', 'max:5000'],
                // Once it exists, the rating changes only by rating it again, which keeps the one before.
                ...($this->routeIs('risks.store') ? ['likelihood' => ['required', ...$scale], 'impact' => ['required', ...$scale], 'audit_check_id' => ['nullable', 'integer', Rule::exists('audit_checks', 'id')->where('lab_id', $lab)]] : []),
                'target_likelihood' => ['nullable', 'required_with:target_impact', ...$scale],
                'target_impact' => ['nullable', 'required_with:target_likelihood', ...$scale],
                'treatment' => ['nullable', Rule::in(array_keys(QualityRisk::TREATMENTS[$this->input('kind') === 'opportunity' ? 'opportunity' : 'risk']))],
                'plan' => ['nullable', 'string', 'max:5000'],
                'owner_id' => $this->member($this->route('risk') ? QualityRisk::query()->where('lab_id', $lab)->find($this->route('risk'))?->owner_id : null),
                'due_at' => ['nullable', 'date_format:Y-m-d'],
                'review_interval_months' => ['nullable', 'integer', 'between:1,60'],
                'next_review_at' => ['nullable', 'date_format:Y-m-d'],
            ],
            $this->routeIs('risks.rate') => [
                'likelihood' => ['required', ...$scale],
                'impact' => ['required', ...$scale],
                'note' => ['required', 'string', 'max:2000'],
                'next_review_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
                'plan_done' => ['boolean'],
                'close' => ['boolean'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'note.required' => 'Escreva em que se baseia esta avaliação.',
            'target_likelihood.required_with' => 'Indique também a probabilidade que se pretende.',
            'target_impact.required_with' => 'Indique também o impacto que se pretende.',
            'next_review_at.after' => 'A próxima avaliação tem de ser depois de hoje.',
        ];
    }
}
