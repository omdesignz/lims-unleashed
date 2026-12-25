<?php

namespace App\Http\Requests;

use App\Support\EnvironmentalLimits;
use Illuminate\Validation\Rule;

class EnvironmentalPlanRequest extends QualityRecordRequest
{
    protected const FIGURES = EnvironmentalLimits::FIELDS;

    protected function permission(): string
    {
        return 'edit_temperatures';
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $creating = $this->routeIs('*.store');
        $rules = [
            'operation' => ['required', Rule::in($creating ? ['configure'] : ['configure', 'pause', 'resume'])],
            'reason' => [Rule::requiredIf(! $creating), 'nullable', 'string', 'min:3', 'max:1000'],
        ];
        if ($this->input('operation') !== 'configure') {
            return $rules + ['equipment_revision' => ['nullable', 'string', 'size:64']];
        }

        return $rules + [
            'area' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'owner_id' => ['required', 'integer', 'min:1'],
            'equipment_id' => ['nullable', 'integer', 'min:1'],
            'equipment_revision' => ['required_with:equipment_id', 'nullable', 'string', 'size:64'],
            'interval_minutes' => ['required', 'integer', 'between:1,525600'],
            'instructions' => ['nullable', 'string', 'max:3000'],
            ...EnvironmentalLimits::rules($this->all()),
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return parent::messages() + [
            'area.required' => 'Indique a área a acompanhar.',
            'owner_id.required' => 'Escolha o responsável pelo ponto.',
            'interval_minutes.*' => 'Indique um intervalo de 1 a 525 600 minutos.',
            'reason.required' => 'Indique o motivo desta alteração.',
            '*.decimal' => 'Use no máximo duas casas decimais.',
            'humidity*.between' => 'Indique uma percentagem entre 0 e 100.',
            '*.gte' => 'O limite superior deve ser igual ou superior ao inferior.',
        ];
    }
}
