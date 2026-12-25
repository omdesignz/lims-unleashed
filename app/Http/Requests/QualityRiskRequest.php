<?php

namespace App\Http\Requests;

use App\Models\QualityRisk;
use App\Services\RiskConnections;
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
        $later = $this->boolean('assess_later');
        $rating = $later ? ['prohibited'] : ['required', ...$scale];

        return match (true) {
            $this->routeIs('risks.store', 'risks.update') => [
                'kind' => ['required', Rule::in(array_keys(QualityRisk::KINDS))],
                'area' => ['required', Rule::in(array_keys(QualityRisk::AREAS))],
                'title' => ['required', 'string', 'max:200'],
                'cause' => ['nullable', 'string', 'max:5000'],
                'effect' => ['nullable', 'string', 'max:5000'],
                'controls' => ['nullable', 'string', 'max:5000'],
                ...($this->routeIs('risks.store') ? [
                    'assess_later' => ['sometimes', 'boolean'],
                    'likelihood' => $rating, 'impact' => $rating,
                    'basis' => ['nullable', 'string', 'max:2000'],
                    'audit_check_id' => ['nullable', 'integer', Rule::exists('audit_checks', 'id')->where('lab_id', $lab)],
                    'source_type' => ['nullable', 'required_with:source_id', Rule::in(array_keys(RiskConnections::TYPES))],
                    'source_id' => ['nullable', 'required_with:source_type', 'integer', 'min:1'],
                    'source_stamp' => ['nullable', 'required_with:source_type', 'string', 'size:64'],
                    'await_resolution' => ['sometimes', 'boolean'],
                ] : ['reason' => ['nullable', 'string', 'max:2000']]),
                'target_likelihood' => ['nullable', 'required_with:target_impact', ...$scale],
                'target_impact' => ['nullable', 'required_with:target_likelihood', ...$scale],
                'treatment' => ['nullable', Rule::in(array_keys(QualityRisk::TREATMENTS[$this->input('kind') === 'opportunity' ? 'opportunity' : 'risk']))],
                'plan' => ['nullable', 'string', 'max:5000'],
                'owner_id' => $this->member($this->route('risk') ? QualityRisk::query()->where('lab_id', $lab)->find($this->route('risk'))?->owner_id : null),
                'due_at' => ['nullable', 'date_format:Y-m-d'],
                'criterion' => ['nullable', 'string', 'max:3000'],
                'reviewer_id' => ['nullable', 'integer', 'min:1'],
                'verify_on' => ['nullable', 'date_format:Y-m-d'],
                'review_interval_months' => ['nullable', 'integer', 'between:1,60'],
                'next_review_at' => ['nullable', 'date_format:Y-m-d'],
            ],
            $this->routeIs('risks.rate') => [
                'likelihood' => ['required', ...$scale],
                'impact' => ['required', ...$scale],
                'note' => ['required', 'string', 'max:2000'],
                'next_review_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
                'due_at' => ['nullable', 'required_with:verify_on', 'date_format:Y-m-d', 'after_or_equal:today'],
                'verify_on' => ['nullable', 'required_with:due_at', 'date_format:Y-m-d', 'after_or_equal:due_at'],
                'plan_done' => ['sometimes', 'declined'],
                'close' => ['sometimes', 'declined'],
            ],
            $this->routeIs('risks.reopen') => ['note' => ['required', 'string', 'max:3000']],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'note.required' => 'Registe o fundamento desta alteração.',
            'close.declined' => 'Confirme a eficácia ou fundamente a decisão antes de encerrar.',
            'plan_done.declined' => 'Registe a execução no plano de tratamento.',
            'likelihood.required' => 'Escolha a probabilidade.',
            'impact.required' => 'Escolha o impacto ou o benefício.',
            'target_likelihood.required_with' => 'Indique também a probabilidade que se pretende.',
            'target_impact.required_with' => 'Indique também o impacto que se pretende.',
            'due_at.required_with' => 'Indique quando vai repetir a execução.',
            'due_at.after_or_equal' => 'Indique um novo prazo a partir de hoje.',
            'verify_on.required_with' => 'Indique a data da nova verificação.',
            'verify_on.after_or_equal' => 'A verificação não pode anteceder o prazo de execução.',
            'next_review_at.after' => 'A próxima avaliação tem de ser depois de hoje.',
        ];
    }
}
