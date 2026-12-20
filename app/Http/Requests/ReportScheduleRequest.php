<?php

namespace App\Http\Requests;

use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\Reports\ReportCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReportScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(SampleLaboratoryAccess $access, ReportCatalogue $reports): array
    {
        return [
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
            'report' => ['required', Rule::in($reports->for($this->user())->keys())],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'frequency' => ['required', Rule::in(array_keys(ReportSchedule::FREQUENCIES))],
            'recipient_ids' => ['required', 'array', 'min:1', 'max:15'],
            'recipient_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** @return list<callable> */
    public function after(LaboratoryWorkflowOwnership $ownership, ReportCatalogue $reports): array
    {
        return [function (Validator $validator) use ($ownership, $reports): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $labId = $this->integer('context_lab_id');
            $report = $reports->all()[$this->input('report')];
            if ($report->needsCustomer() && ! $reports->customers($labId)->contains('id', $this->integer('customer_id'))) {
                $validator->errors()->add('customer_id', 'Escolha um cliente deste laboratório.');
            }
            // A report by e-mail must not reach who could not open it here.
            $people = $ownership->eligibleUsers($labId)->whereKey($this->input('recipient_ids'))->get();
            $barred = $people->reject(fn (User $person): bool => $report->allows($person));
            if ($barred->isNotEmpty()) {
                $validator->errors()->add('recipient_ids', $barred->pluck('name')->implode(', ').': sem acesso a este relatório.');
            } elseif ($people->count() !== count($this->input('recipient_ids'))) {
                $validator->errors()->add('recipient_ids', 'Escolha pessoas deste laboratório com o e-mail confirmado.');
            }
        }];
    }

    /** @return array<string, mixed> */
    public function values(ReportCatalogue $reports): array
    {
        $data = $this->safe()->only(['report', 'frequency']);

        return [...$data,
            'customer_id' => $reports->all()[$data['report']]->needsCustomer() ? $this->integer('customer_id') : null,
            'recipient_ids' => array_map(intval(...), array_values($this->validated('recipient_ids'))),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório activo mudou. Reabra a página no laboratório correcto.',
            'report.in' => 'Escolha um relatório a que tenha acesso.', 'frequency.in' => 'Escolha quando deve chegar.',
            'recipient_ids.required' => 'Escolha quem recebe.', 'recipient_ids.max' => 'Escolha até 15 pessoas.',
        ];
    }
}
