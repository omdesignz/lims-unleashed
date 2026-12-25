<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ProficiencyPlanRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_proficiency_tests';
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $creating = $this->route('plan') === null;
        $reason = [Rule::requiredIf(! $creating), 'nullable', 'string', 'min:3', 'max:2000'];

        return [
            'operation' => ['required', Rule::in($creating ? ['configure'] : ['configure', 'pause', 'resume'])],
            'reason' => $reason,
            ...array_fill_keys(['lab_id', 'active', 'scope_key'], ['prohibited']),
            ...($this->input('operation') === 'configure' ? [
                'parameter' => ['required', 'string', 'max:255', 'regex:/[\pL\pN]/u'],
                'matrix' => ['nullable', 'string', 'max:255'],
                'method' => ['nullable', 'string', 'max:255'],
                'unit' => ['nullable', 'string', 'max:100'],
                'interval_months' => ['required', 'integer', 'between:1,60'],
                'rationale' => ['required', 'string', 'min:3', 'max:2000'],
                'alternative' => ['nullable', 'string', 'max:2000'],
                'owner_id' => ['required', 'integer', 'min:1'],
            ] : []),
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return parent::messages() + [
            'parameter.required' => 'Escreva o parâmetro.',
            'interval_months.required' => 'Diga de quantos em quantos meses o laboratório participa.',
            'interval_months.between' => 'Indique entre 1 e 60 meses.',
            'rationale.required' => 'Explique a periodicidade escolhida.',
            'owner_id.required' => 'Escolha quem acompanha este parâmetro.',
            'reason.required' => 'Diga o motivo da alteração.',
        ];
    }
}
