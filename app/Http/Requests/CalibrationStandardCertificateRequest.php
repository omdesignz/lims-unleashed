<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CalibrationStandardCertificateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage_calibration_resources');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $number = ['required', 'numeric', 'between:-1000000000,1000000000'];

        return [
            'number' => ['required', 'string', 'max:120', Rule::unique('calibration_standard_certificates')->where('calibration_standard_id', $this->route('standard')->id)->ignore($this->route('certificate'))],
            'issuer' => ['required', 'string', 'max:200'],
            'accreditation' => ['nullable', 'string', 'max:120'],
            'calibrated_at' => ['required', 'date', 'before_or_equal:today'],
            'due_at' => ['required', 'date', 'after:calibrated_at'],
            'coverage_factor' => ['required', 'numeric', 'between:1,15'],
            'drift' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'values' => ['required', 'array', 'min:1', 'max:200'],
            'values.*.nominal' => $number,
            'values.*.mark' => ['nullable', 'string', 'max:10'],
            'values.*.value' => $number,
            'values.*.uncertainty' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $seen = [];
            foreach ((array) $this->input('values') as $index => $row) {
                $piece = (float) ($row['nominal'] ?? 0).'|'.($row['mark'] ?? '');
                if (isset($seen[$piece])) {
                    $validator->errors()->add("values.{$index}.nominal", 'Este valor já está na lista. Se houver duas peças iguais, distinga-as com a marca.');
                }
                $seen[$piece] = true;
            }
        });
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'number' => 'número', 'issuer' => 'laboratório que calibrou', 'calibrated_at' => 'data da calibração', 'due_at' => 'válida até',
            'coverage_factor' => 'factor de expansão', 'values' => 'valores', 'values.*.nominal' => 'nominal', 'values.*.value' => 'valor certificado', 'values.*.uncertainty' => 'incerteza',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_map(CalibrationProcedureRequest::decimals(...), $this->only(['coverage_factor', 'drift', 'values'])));
    }
}
