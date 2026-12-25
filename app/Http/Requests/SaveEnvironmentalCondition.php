<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use App\Support\EnvironmentalLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEnvironmentalCondition extends FormRequest
{
    public function authorize(SampleLaboratoryAccess $access): bool
    {
        $permission = match ($this->method()) {
            'POST' => 'add_temperatures',
            'PUT' => 'edit_temperatures',
            'DELETE' => 'delete_temperatures',
        };
        if ($this->session()->has('impersonate') || ! $this->user()->can($permission)) {
            return false;
        }
        if ($record = $this->route('environmentalCondition')) {
            abort_unless($record->lab_id === $access->activeLabId(), 404);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->isMethod('delete')) {
            return;
        }
        $record = $this->route('environmentalCondition');
        $values = [];
        foreach ([...array_keys(EnvironmentalLimits::CHANNELS), ...EnvironmentalLimits::FIELDS] as $key) {
            $value = $this->input($key, $record?->{$key});
            $values[$key] = is_string($value) ? str_replace(',', '.', $value) : $value;
        }
        $this->merge($values);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        $rules = [
            'context_lab_id' => [Rule::requiredIf($this->hasHeader('X-Inertia')), 'integer', Rule::in([$access->activeLabId()])],
        ];
        if (! $this->isMethod('post')) {
            $rules['revision'] = ['required', 'string', 'size:64'];
            $rules['reason'] = ['required', 'string', 'min:3', 'max:1000'];
        }
        if ($this->isMethod('delete')) {
            return $rules;
        }

        return $rules + [
            'round_due_at' => [Rule::prohibitedIf(! $this->isMethod('post') || ! $this->filled('plan_id') || $this->filled('follow_up_id')), 'nullable', 'date_format:Y-m-d\\TH:i:sP'],
            'follow_up_id' => ['nullable', 'integer', 'min:1'],
            'follow_up_revision' => ['required_with:follow_up_id', 'nullable', 'string', 'size:64'],
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'plan_revision' => [Rule::requiredIf($this->isMethod('post') && $this->filled('plan_id')), 'nullable', 'string', 'size:64'],
            'equipment_id' => ['nullable', 'integer', 'min:1'],
            'equipment_revision' => [Rule::requiredIf($this->isMethod('post') && $this->filled('equipment_id')), 'nullable', 'string', 'size:64'],
            'area' => [Rule::requiredIf(! $this->filled('plan_id')), 'nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'recorded_at' => ['required', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s,Y-m-d H:i:s', 'before_or_equal:now'],
            ...EnvironmentalLimits::rules($this->all(), true),
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.*' => 'O laboratório activo mudou. Reabra o registo no laboratório correcto.',
            'area.required' => 'Indique a área da leitura.',
            'recorded_at.date_format' => 'Indique a data e a hora da leitura em Angola.',
            'recorded_at.before_or_equal' => 'A data e a hora da leitura não podem ser futuras.',
            'temperature_c.required_without_all' => 'Introduza pelo menos uma medição.',
            '*.required_with' => 'Indique a medição a que estes limites se aplicam.',
            '*.numeric' => 'Indique um valor numérico.',
            'humidity*.between' => 'Indique uma percentagem entre 0 e 100.',
            '*.decimal' => 'Use no máximo duas casas decimais.',
            '*.gte' => 'O limite superior deve ser igual ou superior ao inferior.',
            'round_due_at.*' => 'Reabra a ronda para confirmar a próxima medição deste ponto.',
            'plan_revision.*' => 'Seleccione a versão actual do ponto de monitorização.',
            'equipment_revision.*' => 'Volte a escolher o equipamento.',
            'revision.*' => 'Reabra a versão actual da leitura antes de continuar.',
            'reason.required' => 'Indique o motivo da alteração.',
            'reason.min' => 'Explique o motivo em pelo menos três caracteres.',
        ];
    }
}
