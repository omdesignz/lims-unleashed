<?php

namespace App\Http\Requests;

use App\Actions\RecordEquipmentWork;
use App\Services\EquipmentLinks;
use Illuminate\Validation\Rule;

class EquipmentWorkRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'view_iequipments';
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('checks'))) {
            $checks = $this->input('checks');
            foreach ($checks as $index => $check) {
                foreach (['target', 'measured', 'tolerance'] as $field) {
                    if (is_array($check) && is_string($check[$field] ?? null)) {
                        $checks[$index][$field] = str_replace(',', '.', trim($check[$field]));
                    }
                }
            }
            $this->merge(['checks' => $checks]);
        }
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $id = ['required', 'integer', 'min:1'];
        $reason = ['required', 'string', 'max:3000'];
        $note = ['nullable', 'string', 'max:3000'];
        $past = ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'];
        $task = ['task_id' => $id, 'task_revision' => ['required', 'string', 'size:64']];
        $source = [
            'source_type' => ['required', 'string', Rule::in(array_keys(EquipmentLinks::TYPES))],
            'source_id' => $id, 'source_revision' => ['required', 'string', 'size:64'],
        ];
        $evidence = [
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ];
        $number = ['required_if:checks.*.kind,measurement', 'nullable', 'regex:/^-?\d{1,9}(\.\d{1,6})?$/D'];

        return [
            ...array_fill_keys(['lab_id', 'state', 'events', 'verified_by_id', 'calibration_disposition', 'impact_required', 'passed', 'active_task_id'], ['prohibited']),
            'operation' => ['required', 'string', Rule::in(RecordEquipmentWork::OPERATIONS)],
            ...match ($this->input('operation')) {
                'configure' => [
                    'owner_id' => $id, 'critical' => ['required', 'boolean'], 'calibration_required' => ['required', 'boolean'],
                    'procedure' => $reason, 'interval_days' => ['required', 'integer', 'between:1,3650'],
                    'first_due_on' => ['nullable', 'date_format:Y-m-d'],
                ],
                'plan' => [
                    'name' => ['required', 'string', 'max:255'], 'category_id' => $id, 'description' => $note,
                    'due_date' => ['required', 'date_format:Y-m-d'], 'periodicity' => ['nullable', 'integer', 'between:1,10000'],
                    'periodicity_unit' => ['nullable', Rule::in(['days', 'weeks', 'months', 'years'])],
                    'supplier_id' => ['nullable', 'integer', 'min:1'], 'acceptance_criteria' => ['nullable', 'string', 'max:255'],
                    ...($this->filled('task_id') ? $task : []),
                ],
                'start' => $task,
                'assess' => [
                    ...($this->filled('task_id') ? $task : []), 'calibration_status' => ['required', Rule::in(['approved', 'rejected'])],
                    'calibration_certificate_no' => ['nullable', 'string', 'max:255'],
                    'valid_until' => ['required_if:calibration_status,approved', 'nullable', 'date_format:Y-m-d'],
                    'reason' => $reason, 'as_found_failed' => ['sometimes', 'boolean'], 'affected_from' => $past, ...$evidence,
                ],
                'complete' => [
                    ...$task, 'performed_on' => ['required', ...$past],
                    'result' => ['required', 'string', 'max:10000'], 'calibration_status' => ['nullable', Rule::in(['approved', 'rejected', 'pending'])],
                    'calibration_certificate_no' => ['nullable', 'string', 'max:255'],
                    'valid_until' => ['nullable', 'date_format:Y-m-d', 'after:performed_on'],
                    'as_found_failed' => ['sometimes', 'boolean'], 'affected_from' => $past, ...$evidence,
                ],
                'hold' => ['reason' => $reason, 'affected_from' => $past, ...$evidence],
                'verify' => [
                    'verified_on' => ['required', ...$past], 'verification_due_on' => ['nullable', 'date_format:Y-m-d', 'after:verified_on'],
                    'reference' => ['required', 'string', 'max:500'], 'notes' => $note, 'affected_from' => $past,
                    'checks' => ['required', 'array', 'list', 'min:1', 'max:50'],
                    'checks.*' => ['required', 'array:kind,label,observation,outcome,target,measured,tolerance,unit'],
                    'checks.*.kind' => ['required', Rule::in(['observation', 'measurement'])],
                    'checks.*.label' => ['required', 'string', 'max:500'],
                    'checks.*.observation' => ['required_if:checks.*.kind,observation', 'nullable', 'string', 'max:1000'],
                    'checks.*.outcome' => ['required_if:checks.*.kind,observation', 'nullable', Rule::in(['pass', 'fail'])],
                    'checks.*.unit' => ['required_if:checks.*.kind,measurement', 'nullable', 'string', 'max:50'],
                    'checks.*.target' => $number, 'checks.*.measured' => $number,
                    'checks.*.tolerance' => ['required_if:checks.*.kind,measurement', 'nullable', 'regex:/^\d{1,9}(\.\d{1,6})?$/D'],
                    ...$evidence,
                ],
                'release','retire' => ['reason' => $reason, 'impact_assessment' => $note, ...$evidence],
                'request','link' => [...$source, 'reason' => $reason, 'affected_from' => $past],
                'withdraw' => [...$source, 'link_id' => $id, 'reason' => $reason],
                'stop','reactivate','return' => ['reason' => $reason],
                default => [],
            },
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'checks.*.label.required' => 'Indique o critério de aceitação.',
            'checks.*.*.required_if' => 'Preencha este campo.',
            'checks.*.*.regex' => 'Use até 9 algarismos inteiros e 6 casas decimais. A tolerância deve ser positiva ou zero.',
            'checks.required' => 'Registe pelo menos um critério e o resultado observado.',
            'reason.required' => 'Registe a justificação desta decisão.',
            'verified_on.before_or_equal' => 'A verificação não pode ter data futura.',
            'performed_on.before_or_equal' => 'A execução não pode ter data futura.',
            'verification_due_on.after' => 'A próxima verificação tem de ser posterior à execução.',
        ];
    }
}
