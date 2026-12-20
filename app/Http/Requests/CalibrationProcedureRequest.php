<?php

namespace App\Http\Requests;

use App\Models\CalibrationProcedure;
use App\Services\SampleLaboratoryAccess;
use App\Support\CalibrationEngine;
use App\Support\CalibrationTemplates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CalibrationProcedureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage_calibration_resources');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $number = ['nullable', 'numeric', 'between:-1000000000,1000000000'];
        $positive = ['nullable', 'numeric', 'min:0', 'max:1000000000'];

        return [
            'code' => ['required', 'string', 'max:40', Rule::unique('calibration_procedures')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())->ignore($this->route('procedure'))],
            'title' => ['required', 'string', 'max:200'],
            'discipline' => ['required', Rule::in(array_keys(CalibrationProcedure::DISCIPLINES))],
            'model' => ['required', Rule::in(array_keys(CalibrationProcedure::MODELS))],
            'unit' => ['required', 'string', 'max:20'],
            'method_reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:8000'],
            'configuration' => ['required', 'array'],
            'configuration.points' => ['required', 'array', 'min:1', 'max:60'],
            'configuration.points.*.value' => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'configuration.points.*.kind' => ['required', Rule::in(['percent', 'absolute'])],
            'configuration.repetitions' => ['required', 'integer', 'between:1,50'],
            'configuration.directions' => ['required', Rule::in(['up', 'up_down'])],
            'configuration.conversion_factor' => ['nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'configuration.checks.repeatability' => ['nullable', 'array'],
            'configuration.checks.repeatability.readings' => ['required_with:configuration.checks.repeatability', 'integer', 'between:2,50'],
            'configuration.checks.eccentricity' => ['nullable', 'array'],
            'configuration.checks.eccentricity.positions' => ['required_with:configuration.checks.eccentricity', 'integer', 'between:3,9'],
            'configuration.checks.*.load.value' => ['nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'configuration.checks.*.load.kind' => ['nullable', Rule::in(['percent', 'absolute'])],
            'configuration.components' => ['required', 'array', 'min:1', 'max:40'],
            'configuration.components.*.key' => ['required', 'string', 'max:60', 'distinct'],
            'configuration.components.*.label' => ['required', 'string', 'max:160'],
            'configuration.components.*.source' => ['required', Rule::in(CalibrationEngine::SOURCES)],
            'configuration.components.*.value' => $positive,
            'configuration.components.*.value_unit' => ['nullable', Rule::in(['absolute', 'percent'])],
            'configuration.components.*.distribution' => ['nullable', Rule::in(array_keys(CalibrationEngine::DISTRIBUTIONS))],
            'configuration.components.*.sensitivity' => $number,
            'configuration.components.*.degrees_of_freedom' => ['nullable', 'integer', 'between:1,1000000'],
            'configuration.tolerance' => ['nullable', 'array'],
            'configuration.tolerance.absolute' => $positive,
            'configuration.tolerance.percent_reading' => $positive,
            'configuration.tolerance.percent_span' => $positive,
            'configuration.decision_rule' => ['required', Rule::in(['none', 'simple', 'guard', 'guard_conditional'])],
            'configuration.cmc' => ['nullable', 'array'],
            'configuration.cmc.absolute' => $positive,
            'configuration.cmc.percent_reading' => $positive,
            'configuration.environment' => ['nullable', 'array'],
            'configuration.environment.temperature_min' => $number,
            'configuration.environment.temperature_max' => [...$number, ...$this->atLeast('temperature_min')],
            'configuration.environment.humidity_min' => ['nullable', 'numeric', 'between:0,100'],
            'configuration.environment.humidity_max' => ['nullable', 'numeric', 'between:0,100', ...$this->atLeast('humidity_min')],
            'configuration.accredited' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'code' => 'código', 'title' => 'título', 'unit' => 'unidade', 'configuration.points' => 'pontos', 'configuration.points.*.value' => 'valor do ponto',
            'configuration.repetitions' => 'leituras por ponto', 'configuration.components' => 'contribuições', 'configuration.components.*.label' => 'nome da contribuição',
            'configuration.components.*.value' => 'valor da contribuição', 'configuration.conversion_factor' => 'factor de conversão',
            'configuration.environment.temperature_max' => 'temperatura máxima', 'configuration.environment.temperature_min' => 'temperatura mínima',
            'configuration.environment.humidity_max' => 'humidade máxima', 'configuration.environment.humidity_min' => 'humidade mínima',
        ];
    }

    /** @return list<string> */
    private function atLeast(string $limit): array
    {
        return $this->filled('configuration.environment.'.$limit) ? ['gte:configuration.environment.'.$limit] : [];
    }

    /** The configuration with every key present and nothing that was not asked for. @return array<string, mixed> */
    public function procedure(): array
    {
        $data = $this->validated();
        $data['configuration'] = [...CalibrationTemplates::blankConfiguration(), ...$data['configuration']];

        return $data;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['configuration' => self::decimals($this->input('configuration', []))]);
    }

    /** Accepts a decimal comma in every figure. */
    public static function decimals(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::decimals(...), $value);
        }

        return is_string($value) && preg_match('/^\s*[-+]?[\d ]*,?\d+([eE][-+]?\d+)?\s*$/', $value) ? str_replace([' ', ','], ['', '.'], trim($value)) : $value;
    }
}
