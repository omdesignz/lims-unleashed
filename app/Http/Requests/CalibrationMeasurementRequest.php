<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The bench sheet of a job. Anything may still be missing: it is saved as the work goes. */
class CalibrationMeasurementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can('edit_calibrations') && $this->user()->can('view_calibrations');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $number = ['nullable', 'numeric', 'between:-1000000000,1000000000'];
        $rules = [
            'reference_versions' => ['sometimes', 'array', 'max:500'],
            'reference_versions.*' => ['string', 'size:64'],
            'revision' => ['required', 'integer'],
            'calibrated_at' => ['nullable', 'date', 'before_or_equal:today'],
            'adjusted' => ['required', 'boolean'],
            'adjustment_notes' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'deviation_notes' => ['nullable', 'string', 'max:2000'],
            'environment' => ['nullable', 'array'],
            'environment.temperature_start' => ['nullable', 'numeric', 'between:-100,200'],
            'environment.temperature_end' => ['nullable', 'numeric', 'between:-100,200'],
            'environment.humidity_start' => ['nullable', 'numeric', 'between:0,100'],
            'environment.humidity_end' => ['nullable', 'numeric', 'between:0,100'],
            'environment.pressure' => ['nullable', 'numeric', 'between:300,1200'],
            'measurements' => ['required', 'array:as_found,as_left'],
        ];
        $standards = Rule::exists('calibration_standards', 'id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())->whereNull('deleted_at');
        foreach (['as_found', 'as_left'] as $run) {
            $path = "measurements.{$run}";
            $rules += [
                $path => ['nullable', 'array'],
                "{$path}.conversion_factor" => ['nullable', 'numeric', 'gt:0', 'max:1000000000'],
                "{$path}.points" => ['nullable', 'array', 'max:120'],
                "{$path}.points.*.nominal" => $number,
                "{$path}.points.*.direction" => ['nullable', Rule::in(['up', 'down'])],
                "{$path}.points.*.references" => ['nullable', 'array', 'max:20'],
                "{$path}.points.*.references.*.standard_id" => ['nullable', 'integer', $standards],
                "{$path}.points.*.references.*.nominal" => $number,
                "{$path}.points.*.references.*.mark" => ['nullable', 'string', 'max:10'],
                "{$path}.points.*.readings" => ['nullable', 'array', 'max:50'],
                "{$path}.points.*.readings.*" => $number,
                "{$path}.points.*.reference_readings" => ['nullable', 'array', 'max:50'],
                "{$path}.points.*.reference_readings.*" => $number,
                "{$path}.checks" => ['nullable', 'array:repeatability,eccentricity'],
                "{$path}.checks.*.load" => $number,
                "{$path}.checks.*.readings" => ['nullable', 'array', 'max:50'],
                "{$path}.checks.*.readings.*" => $number,
            ];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return collect(['as_found', 'as_left'])->flatMap(fn (string $run): array => [
            "measurements.{$run}.points.*.readings.*" => 'leitura', "measurements.{$run}.points.*.reference_readings.*" => 'leitura do padrão',
            "measurements.{$run}.points.*.nominal" => 'ponto', "measurements.{$run}.checks.*.readings.*" => 'leitura', "measurements.{$run}.checks.*.load" => 'carga',
        ])->all() + ['calibrated_at' => 'data da calibração'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_map(CalibrationProcedureRequest::decimals(...), $this->only(['environment', 'measurements'])));
    }
}
