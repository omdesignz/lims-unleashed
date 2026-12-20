<?php

namespace App\Http\Requests;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Services\SampleLaboratoryAccess;
use App\Support\MethodValidationCalculation;
use Illuminate\Validation\Rule;

class MethodValidationRequest extends QualityRecordRequest
{
    protected const FIGURES = ['range_min', 'range_max', 'reference_value', 'reference_uncertainty', 'limit_min', 'limit_max'];

    protected function permission(): string
    {
        return MethodValidation::MANAGE;
    }

    protected function fields(): array
    {
        $figure = ['nullable', 'numeric', 'between:-100000000000,100000000000'];
        $lab = app(SampleLaboratoryAccess::class)->activeLabId();

        return match (true) {
            $this->routeIs('method-validations.store', 'method-validations.update') => [
                'title' => ['required', 'string', 'max:200'],
                'kind' => ['required', Rule::in(array_keys(MethodValidation::KINDS))],
                'parameter_id' => ['nullable', 'integer', Rule::exists('parameters', 'id')->withoutTrashed()],
                'method' => ['nullable', 'string', 'max:200'],
                'matrix' => ['nullable', 'string', 'max:120'],
                'unit' => ['nullable', 'string', 'max:30'],
                'range_min' => $figure,
                'range_max' => [...$figure, Rule::when($this->filled('range_min'), 'gte:range_min')],
                'requirements' => ['nullable', 'string', 'max:5000'],
                'responsible_id' => $this->member($this->route('validation') ? MethodValidation::query()->where('lab_id', $lab)->find($this->route('validation'))?->responsible_id : null),
                'review_due_at' => ['nullable', 'date_format:Y-m-d'],
            ],
            $this->routeIs('method-validations.studies.store', 'method-validations.studies.update') => [
                'characteristic' => ['required', Rule::in(array_keys(MethodValidationCalculation::CHARACTERISTICS))],
                'title' => ['nullable', 'string', 'max:200', Rule::requiredIf($this->input('characteristic') === 'other')],
                'readings' => ['nullable', 'array', 'max:200'],
                'readings.*' => ['array', 'max:200'],
                'readings.*.*' => ['numeric', 'between:-100000000000,100000000000'],
                'reference_value' => $figure,
                'reference_uncertainty' => ['nullable', 'numeric', 'min:0', 'max:100000000000'],
                'limit_min' => $figure,
                'limit_max' => [...$figure, Rule::when($this->filled('limit_min'), 'gte:limit_min')],
                'judged' => ['nullable', Rule::in(['pass', 'fail'])],
                'notes' => ['nullable', 'string', 'max:5000'],
                'performed_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'performed_by_id' => $this->member($this->route('study') ? MethodValidationStudy::query()->where('lab_id', $lab)->find($this->route('study'))?->performed_by_id : null),
            ],
            $this->routeIs('method-validations.approve') => ['conclusion' => ['required', 'string', 'max:10000'], 'review_due_at' => ['nullable', 'date_format:Y-m-d', 'after:today']],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'range_max.gte' => 'O fim do intervalo não pode ser menor do que o início.',
            'limit_max.gte' => 'O máximo não pode ser menor do que o mínimo.',
            'title.required' => $this->routeIs('method-validations.studies.*') ? 'Diga que característica se estudou.' : 'Dê um nome ao estudo.',
            'conclusion.required' => 'Escreva se o método serve para o uso previsto.',
            'performed_at.before_or_equal' => 'A data do ensaio não pode estar no futuro.',
        ];
    }
}
