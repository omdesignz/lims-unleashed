<?php

namespace App\Http\Requests;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CalibrationStandardCertificateRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'manage_calibration_resources';
    }

    public function authorize(): bool
    {
        if (! parent::authorize() || ! $this->user()->can('view_calibrations')) {
            return false;
        }
        $standard = $this->route('standard');
        abort_unless((int) $standard->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);
        abort_if($this->route('certificate') && $this->route('certificate')->calibration_standard_id !== $standard->id, 404);

        return $this->input('origin') !== 'internal' || $this->user()->can('view_iequipments');
    }

    /** @return array<string, mixed> */
    protected function fields(): array
    {
        $number = ['required', 'numeric', 'between:-1000000000,1000000000'];

        return [
            'revision' => ['required', 'string', 'size:64'],
            'origin' => ['required', Rule::in(array_keys(CalibrationStandardCertificate::ORIGINS))],
            'source_certificate_id' => ['nullable', 'required_if:origin,internal', 'prohibited_unless:origin,internal', 'integer', 'min:1'],
            'parent_ids' => ['nullable', 'required_if:origin,comparison', 'prohibited_unless:origin,comparison', 'array', 'list', 'max:20'],
            'parent_ids.*' => ['integer', 'min:1', 'distinct'],
            'method' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'required_if:origin,external', 'prohibited_unless:origin,external', 'string', 'max:500'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'number' => ['required', 'string', 'max:120', Rule::unique('calibration_standard_certificates')->where('calibration_standard_id', $this->route('standard')->id)->ignore($this->route('certificate'))],
            'issuer' => ['required', 'string', 'max:200'],
            'accreditation' => ['nullable', 'string', 'max:120'],
            'calibrated_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'due_at' => ['required', 'date_format:Y-m-d', 'after:calibrated_at'],
            'coverage_factor' => ['required', 'numeric', 'between:1,15', 'decimal:0,3'],
            'drift' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'values' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'values.*' => ['array:nominal,mark,value,uncertainty'],
            'values.*.nominal' => $number,
            'values.*.mark' => ['nullable', 'string', 'max:10'],
            'values.*.value' => $number,
            'values.*.uncertainty' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($this->input('origin') !== 'internal' && ! $this->hasFile('attachment') && ! $this->filled('evidence_reference')) {
                $validator->errors()->add('evidence_reference', 'Junte o documento ou indique onde consultar a cópia controlada.');
            }
            $drift = (float) $this->input('drift');
            if ($drift !== round($drift, 10)) {
                $validator->errors()->add('drift', 'Indique a deriva com até dez casas decimais.');
            }
            $scale = $this->route('standard')->kind === CalibrationStandard::SCALE;
            $seen = [];
            foreach ((array) $this->input('values') as $index => $row) {
                $piece = (float) $row['nominal'].'|'.($scale ? '' : ($row['mark'] ?? ''));
                if (isset($seen[$piece])) {
                    $validator->errors()->add("values.{$index}.nominal", $scale ? 'Cada ponto da escala deve ter um nominal diferente.' : 'Este valor já está na lista. Se houver duas peças iguais, distinga-as com a marca.');
                }
                $seen[$piece] = true;
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'origin' => 'origem', 'reference' => 'referência declarada', 'parent_ids' => 'padrões de origem', 'method' => 'método',
            'drift' => 'deriva', 'attachment' => 'documento', 'number' => 'número', 'issuer' => 'laboratório que calibrou', 'calibrated_at' => 'data da calibração', 'due_at' => 'válida até',
            'coverage_factor' => 'factor de expansão', 'values' => 'valores', 'values.*.nominal' => 'nominal', 'values.*.value' => 'valor certificado', 'values.*.uncertainty' => 'incerteza',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_map(CalibrationProcedureRequest::decimals(...), $this->only(['coverage_factor', 'drift'])));
        if (is_array($this->input('values'))) {
            $this->merge(['values' => array_map(static function (mixed $point): mixed {
                if (is_array($point)) {
                    foreach (['nominal', 'value', 'uncertainty'] as $field) {
                        $point[$field] = CalibrationProcedureRequest::decimals($point[$field] ?? null);
                    }
                }

                return $point;
            }, $this->input('values'))]);
        }
    }
}
