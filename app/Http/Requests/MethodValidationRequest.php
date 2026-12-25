<?php

namespace App\Http\Requests;

use App\Models\MethodValidation;
use App\Models\UncertaintyBudget;
use App\Services\SampleLaboratoryAccess;
use App\Support\MethodValidationCalculation;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class MethodValidationRequest extends QualityRecordRequest
{
    protected const FIGURES = ['range_min', 'range_max', 'reference_value', 'reference_uncertainty', 'limit_min', 'limit_max', 'uncertainty_max', 'quantity_used', 'reference_factor'];

    protected function permission(): string
    {
        return MethodValidation::MANAGE;
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_array($this->input('programme'))) {
            $this->merge(['programme' => array_map(function (mixed $row): mixed {
                if (is_array($row)) {
                    foreach (['limit_min', 'limit_max'] as $field) {
                        if (is_string($row[$field] ?? null)) {
                            $row[$field] = str_replace(',', '.', trim($row[$field]));
                        }
                    }
                }

                return $row;
            }, $this->input('programme'))]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            ...parent::rules($access),
            ...($this->routeIs('method-validations.studies.*') ? ['parent_revision' => ['required', 'string', 'size:64']] : []),
        ];
    }

    /** @return array<string,mixed> */
    public function values(): array
    {
        return Arr::except(parent::values(), 'parent_revision');
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $figure = ['nullable', 'numeric', 'between:-100000000000,100000000000', 'decimal:0,12'];
        $reason = ['required', 'string', 'min:5', 'max:3000'];
        $lab = app(SampleLaboratoryAccess::class)->activeLabId();
        $revision = ['required', 'string', 'size:64'];

        return match (true) {
            $this->routeIs('method-validations.store', 'method-validations.update') => [
                'title' => ['required', 'string', 'max:200'],
                'kind' => ['required', Rule::in(array_keys(MethodValidation::KINDS))],
                'parameter_id' => ['nullable', 'integer', Rule::exists('parameters', 'id')->withoutTrashed()->where('active', true)],
                'method' => ['nullable', 'string', 'max:200'],
                'matrix' => ['nullable', 'string', 'max:120'],
                'unit' => ['nullable', 'string', 'max:30'],
                'range_min' => $figure,
                'range_max' => [...$figure, Rule::when($this->filled('range_min'), 'gte:range_min')],
                'requirements' => ['nullable', 'string', 'max:5000'],
                'responsible_id' => $this->member($this->route('validation') ? MethodValidation::where('lab_id', $lab)->find($this->route('validation'))?->responsible_id : null),
                'plan_due_at' => ['nullable', 'date_format:Y-m-d'],
                'uncertainty_max' => ['nullable', 'numeric', 'gt:0', 'max:100000000000', 'decimal:0,12'],
                'uncertainty_expression' => ['nullable', 'required_with:uncertainty_max', Rule::prohibitedIf(! $this->filled('uncertainty_max')), Rule::in(array_keys(UncertaintyBudget::EXPRESSIONS))],
                ...($this->routeIs('method-validations.store') ? [
                    'template_id' => ['sometimes', 'integer', 'min:1'],
                    'template_revision' => ['required_with:template_id', 'string', 'size:64'],
                    'programme' => ['sometimes', 'array', 'list', 'max:40'],
                    'programme.*' => ['array:characteristic,title,criterion,minimum_count,limit_min,limit_max'],
                    ...$this->criteria('programme.*.', $figure),
                ] : []),
            ],
            $this->routeIs('method-validations.studies.store', 'method-validations.studies.update') => [
                ...$this->criteria('', $figure),
                'readings' => ['prohibited'], 'judged' => ['prohibited'],
            ],
            $this->routeIs('method-validations.studies.record') => [
                'readings' => ['nullable', 'array', 'list', 'max:200'],
                'readings.*' => ['array', 'list', 'min:1', 'max:200'],
                'readings.*.*' => ['numeric', 'between:-100000000000,100000000000'],
                'reference_value' => $figure,
                'reference_uncertainty' => ['nullable', 'numeric', 'min:0', 'max:100000000000', 'decimal:0,12'],
                'judged' => ['nullable', Rule::in(['pass', 'fail'])],
                'notes' => ['nullable', 'string', 'max:5000'],
                'performed_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'performed_by_id' => ['required', ...$this->member()],
                'material_use_id' => ['nullable', 'integer', 'min:1', 'prohibits:batch_id,quantity_used'],
                'batch_id' => ['nullable', 'integer', 'min:1', 'required_with:quantity_used'],
                'quantity_used' => ['nullable', 'required_with:batch_id', 'numeric', 'decimal:0,4', 'min:0.0001'],
                'material_certificate_id' => ['nullable', 'required_with:batch_id,material_use_id', 'integer', 'min:1'],
                'property_index' => ['nullable', 'integer', 'min:0', 'max:99'],
                'reference_factor' => ['nullable', 'numeric', 'min:1', 'max:100000', 'decimal:0,10'],
                'controls' => ['nullable', 'array', 'list', 'max:30'],
                'controls.*' => ['array:id,revision'],
                'controls.*.id' => ['required', 'integer', 'min:1', 'distinct'],
                'controls.*.revision' => $revision,
                'from_controls' => ['sometimes', 'boolean'],
                'change_reason' => ['nullable', 'string', 'min:5', 'max:2000'],
                'limit_min' => ['prohibited'], 'limit_max' => ['prohibited'], 'characteristic' => ['prohibited'],
            ],
            $this->routeIs('method-validations.studies.note') => ['notes' => ['required', 'string', 'max:5000']],
            $this->routeIs('method-validations.budget') => [
                'budget_id' => ['present', 'nullable', 'integer', 'min:1'],
                'budget_revision' => ['nullable', 'required_with:budget_id', 'string', 'size:64'],
            ],
            $this->routeIs('method-validations.submit') => ['conclusion' => ['required', 'string', 'min:5', 'max:10000']],
            $this->routeIs('method-validations.approve') => [
                'review_note' => $reason, 'review_due_at' => ['required', 'date_format:Y-m-d', 'after:today'],
                'confirmed' => ['accepted'],
            ],
            $this->routeIs('method-validations.replan', 'method-validations.return') => ['reason' => $reason],
            default => [],
        };
    }

    /**
     * @param  list<string>  $figure
     * @return array<string,mixed>
     */
    private function criteria(string $prefix, array $figure): array
    {
        return [
            $prefix.'characteristic' => ['required', Rule::in(array_keys(MethodValidationCalculation::CHARACTERISTICS))],
            $prefix.'title' => ['nullable', 'string', 'max:200', 'required_if:'.$prefix.'characteristic,other'],
            $prefix.'criterion' => ['nullable', 'string', 'max:1500'],
            $prefix.'minimum_count' => ['nullable', 'integer', 'min:2', 'max:40000'],
            $prefix.'limit_min' => $figure, $prefix.'limit_max' => $figure,
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'parent_revision.*' => 'O estudo mudou. Reabra a ficha actual antes de continuar.',
            'range_max.gte' => 'O fim do intervalo não pode ser menor do que o início.',
            'title.required' => 'Dê um nome ao estudo.',
            'title.required_if' => 'Diga que característica se estuda.',
            'conclusion.required' => 'Escreva se o método serve para o uso previsto.',
            'performed_at.before_or_equal' => 'A data do ensaio não pode estar no futuro.',
            'confirmed.accepted' => 'Confirme a revisão dos critérios, resultados e evidências.',
            'review_due_at.after' => 'Escolha uma data futura para a próxima revisão.',
            'readings.*.*.numeric' => 'Confira os valores das leituras.',
        ];
    }
}
