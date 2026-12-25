<?php

namespace App\Http\Requests;

use App\Models\Profile;
use App\Models\TaxExemption;
use App\Models\TaxType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MatrixRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'min:1',
                'max:255',
                Rule::unique('matrixes', 'code')->ignore((int) $this->route('matrix')),
            ],
            'description' => ['nullable', 'string'],
            'fixed_price' => ['required', 'numeric', 'min:0'],
            'charge_tax' => ['required', 'boolean'],
            'withhold_tax' => ['required', 'boolean'],
            'exemption_id' => [
                'bail', Rule::requiredIf(fn (): bool => ! $this->boolean('charge_tax')),
                'nullable', 'integer',
                Rule::exists('tax_exemptions', 'id')->whereNull('deleted_at'),
            ],
            'tax_id' => [
                'bail', Rule::requiredIf(fn (): bool => $this->boolean('charge_tax')),
                'nullable', 'integer',
                Rule::exists('tax_types', 'id')->whereNull('deleted_at'),
            ],
            'profiles' => ['required', 'array', 'list', 'min:1'],
            'profiles.*.profile_id' => ['bail', 'required', 'integer', 'min:1'],
        ];
    }

    public function attributes(): array
    {
        return [
            'code' => trans('gestlab.general.labels.matrixes.code'),
            'description' => trans('gestlab.general.labels.matrixes.description'),
            'price' => trans('gestlab.general.labels.matrixes.price'),
            'tax_id' => trans('gestlab.general.labels.matrixes.tax_id'),
            'charge_tax' => trans('gestlab.general.labels.matrixes.charge_tax'),
            'withhold_tax' => trans('gestlab.general.labels.matrixes.withhold_tax'),
            'exemption_id' => trans('gestlab.general.labels.matrixes.exemption_id'),
            'fixed_price' => trans('gestlab.general.labels.matrixes.fixed_price'),
            'profiles' => trans('gestlab.general.labels.matrixes.profiles'),
            'profiles.*.profile_id' => trans('gestlab.general.labels.matrixes.profile_id'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'profiles.*.profile_id.required' => 'É obrigatória a indicação de um valor para o campo perfil',
        ];
    }

    protected function prepareForValidation(): void
    {
        $chargeTax = $this->boolean('charge_tax');
        $profiles = $this->input('profiles');
        $this->merge([
            'charge_tax' => $chargeTax,
            'withhold_tax' => $this->boolean('withhold_tax'),
            'tax_id' => $chargeTax ? $this->optionValue($this->input('tax_id')) : null,
            'exemption_id' => $chargeTax ? null : $this->optionValue($this->input('exemption_id')),
            'profiles' => is_array($profiles) ? array_map(fn (mixed $item): array => [
                'profile_id' => $this->optionValue(data_get($item, 'profile_id')),
            ], $profiles) : $profiles,
        ]);
    }

    private function optionValue(mixed $option): mixed
    {
        return is_array($option) ? ($option['value'] ?? null) : $option;
    }

    /** @return array{attributes:array<string,mixed>,profiles:array<int,array{profile:string}>} */
    public function configuration(): array
    {
        $ids = collect($this->validated('profiles'))->pluck('profile_id')->map(fn (mixed $id): int => (int) $id);
        if ($ids->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['profiles' => 'A matriz não pode repetir o mesmo perfil.']);
        }

        $profiles = Profile::query()->with(['type.department:id', 'parameters:id,active,price'])
            ->whereKey($ids)->orderBy('id')->sharedLock()->get();
        if ($profiles->count() !== $ids->count()) {
            throw ValidationException::withMessages(['profiles' => 'Um dos perfis já não está disponível. Reveja a selecção.']);
        }
        $incomplete = $profiles->reject(fn (Profile $profile): bool => $profile->parameters->contains('active', true));
        if ($incomplete->isNotEmpty()) {
            throw ValidationException::withMessages([
                'profiles' => 'Escolha perfis com parâmetros activos. Verifique '.$incomplete->pluck('name')->join(', ', ' e ').'.',
            ]);
        }
        if ($profiles->contains(fn (Profile $profile): bool => ! $profile->type?->department)) {
            throw ValidationException::withMessages(['profiles' => 'Cada perfil deve ter uma categoria analítica com departamento definido.']);
        }
        if ($profiles->pluck('type.department.id')->unique()->count() !== 1) {
            throw ValidationException::withMessages(['profiles' => 'A matriz deve reunir perfis do mesmo departamento.']);
        }

        $attributes = $this->safe()->except(['profiles']);
        $attributes['price'] = $profiles->sum->price_based_on_parameters;
        $tax = $attributes['charge_tax'] ? TaxType::query()->sharedLock()->find($attributes['tax_id']) : null;
        $exemption = $attributes['charge_tax'] ? null : TaxExemption::query()->sharedLock()->find($attributes['exemption_id']);
        if (! $tax && ! $exemption) {
            $key = $attributes['charge_tax'] ? 'tax_id' : 'exemption_id';
            throw ValidationException::withMessages([$key => 'A opção fiscal já não está disponível. Seleccione outra.']);
        }
        $attributes['exemption_code'] = $exemption?->code;
        $attributes['tax_percentage'] = (float) ($tax?->percent ?? 0);

        return [
            'attributes' => $attributes,
            'profiles' => $profiles->mapWithKeys(fn (Profile $profile): array => [$profile->id => ['profile' => $profile->name]])->all(),
        ];
    }
}
