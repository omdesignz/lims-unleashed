<?php

namespace App\Http\Requests;

use App\Models\AnalysisCategory;
use App\Models\Formula;
use App\Models\NormativeWorkProcedure;
use App\Models\Parameter;
use App\Models\Profile;
use App\Models\Protocol;
use App\Models\ResultCategory;
use App\Models\Standard;
use App\Models\Unit;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class ProfileRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        $codeRule = Rule::unique('profiles', 'code');

        if (! $this->isMethod('post')) {
            $codeRule->ignore((int) $this->route('profile'));
        }

        return [
            'name' => 'required|string|max:255',
            'code' => ['nullable', 'string', 'min:1', 'max:255', $codeRule],
            'description' => 'nullable|string',
            'category_id' => ['bail', $this->isMethod('post') ? 'required' : 'nullable', 'integer', Rule::exists('analysis_categories', 'id')->whereNull('deleted_at')],
            'parameters' => 'required|array|list|min:1',
            'parameters.*' => 'array',
            'parameters.*.parameter_id' => ['bail', 'required', 'integer', Rule::exists('parameters', 'id')->whereNull('deleted_at')],
            'parameters.*.unit_id' => ['bail', 'required', 'integer', Rule::exists('units', 'id')->whereNull('deleted_at')],
            'parameters.*.protocol_id' => ['bail', 'nullable', 'integer', Rule::exists('protocols', 'id')->whereNull('deleted_at')],
            'parameters.*.nwp_id' => ['bail', 'nullable', 'integer', Rule::exists('nwps', 'id')->whereNull('deleted_at')],
            'parameters.*.standard_id' => ['bail', 'nullable', 'integer', Rule::exists('standards', 'id')->whereNull('deleted_at')],
            'parameters.*.count' => 'boolean',
            'parameters.*.min_ref_value' => 'required',
            'parameters.*.max_ref_value' => 'nullable',
            'parameters.*.dilutions' => 'nullable',
            'parameters.*.extra_data' => 'nullable',
            'parameters.*.category_id' => ['bail', 'required', 'integer', Rule::exists('result_categories', 'id')->whereNull('deleted_at')],
            'parameters.*.formula_id' => ['bail', 'nullable', 'integer', Rule::exists('formulas', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'parameters.*.optimal_analysis_time' => 'nullable',
            'parameters.*.ref_val_origin' => 'nullable',
            'parameters.*.accredited' => 'boolean',
            'parameters.*.subcontractor' => 'nullable|string|max:255',
            'parameters.*.uncertainty_coverage_factor' => 'nullable|numeric|min:1|max:10',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     */
    public function attributes(): array
    {
        return [
            'name' => trans('gestlab.general.labels.profiles.name'),
            'code' => trans('gestlab.general.labels.profiles.code'),
            'description' => trans('gestlab.general.labels.profiles.description'),
            'price' => trans('gestlab.general.labels.profiles.price'),
            'category_id' => trans('gestlab.general.labels.profiles.category_id_1'),
            'parameters' => trans('gestlab.general.labels.profiles.parameters'),
            'parameters.*.parameter_id' => trans('gestlab.general.labels.profiles.parameter_id'),
            'parameters.*.formula_id' => trans('gestlab.general.labels.profiles.formula_id'),
            'parameters.*.unit_id' => trans('gestlab.general.labels.profiles.unit_id'),
            'parameters.*.protocol_id' => trans('gestlab.general.labels.profiles.protocol_id'),
            'parameters.*.dilutions' => trans('gestlab.general.labels.profiles.dilutions'),
            'parameters.*.nwp_id' => trans('gestlab.general.labels.profiles.nwp_id'),
            'parameters.*.standard_id' => trans('gestlab.general.labels.profiles.standard_id'),
            'parameters.*.min_ref_value' => trans('gestlab.general.labels.profiles.min_ref_value'),
            'parameters.*.max_ref_value' => trans('gestlab.general.labels.profiles.max_ref_value'),
            'parameters.*.category_id' => trans('gestlab.general.labels.profiles.category_id'),
            'parameters.*.optimal_analysis_time' => trans('gestlab.general.labels.profiles.optimal_analysis_time'),
            'parameters.*.ref_val_origin' => trans('gestlab.general.labels.profiles.ref_val_origin'),
            'parameters.*.accredited' => 'ensaio acreditado',
            'parameters.*.subcontractor' => 'laboratório subcontratado',
            'parameters.*.uncertainty_coverage_factor' => 'factor de expansão (k)',
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'parameters.*.parameter_id.required' => 'É obrigatória a indicação de um valor para o campo parâmetro',
        ];
    }

    public function prepareForValidation(): void
    {
        $parameters = $this->input('parameters');

        $this->merge([
            'category_id' => $this->optionValue($this->input('category_id')),
            'parameters' => is_array($parameters) ? collect($parameters)->map(function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                return [
                    'parameter_id' => $this->optionValue(data_get($item, 'parameter_id')),
                    'unit_id' => $this->optionValue(data_get($item, 'unit_id')),
                    'protocol_id' => $this->optionValue(data_get($item, 'protocol_id')),
                    'nwp_id' => $this->optionValue(data_get($item, 'nwp_id')),
                    'standard_id' => $this->optionValue(data_get($item, 'standard_id')),
                    'count' => data_get($item, 'count', true),
                    'formula_id' => $this->optionValue(data_get($item, 'formula_id')),
                    'category_id' => $this->optionValue(data_get($item, 'category_id')),
                    'min_ref_value' => data_get($item, 'min_ref_value'),
                    'max_ref_value' => data_get($item, 'max_ref_value'),
                    'dilutions' => $this->encodeJsonValue(data_get($item, 'dilutions')),
                    'extra_data' => $this->encodeJsonValue(data_get($item, 'extra_data')),
                    'optimal_analysis_time' => data_get($item, 'optimal_analysis_time'),
                    'ref_val_origin' => data_get($item, 'ref_val_origin'),
                    'accredited' => (bool) filter_var(data_get($item, 'accredited', false), FILTER_VALIDATE_BOOL),
                    'subcontractor' => filled(data_get($item, 'subcontractor')) ? trim((string) data_get($item, 'subcontractor')) : null,
                    'uncertainty_coverage_factor' => filled(data_get($item, 'uncertainty_coverage_factor')) ? str_replace(',', '.', (string) data_get($item, 'uncertainty_coverage_factor')) : null,
                ];
            })->all() : $parameters,
        ]);
    }

    private function optionValue(mixed $option): mixed
    {
        if (is_array($option) || is_object($option)) {
            return data_get($option, 'value');
        }

        return $option === '' ? null : $option;
    }

    /** @return array{attributes:array<string,mixed>, parameters:array<int,array<string,mixed>>} */
    public function configuration(): array
    {
        $parameters = collect($this->validated('parameters'))->keyBy('parameter_id');
        $prices = Parameter::query()->whereKey($parameters->keys())->where('active', true)
            ->sharedLock()->pluck('price', 'id');
        if ($prices->count() !== $parameters->count()) {
            throw ValidationException::withMessages(['parameters' => 'A lista de parâmetros mudou. Verifique a selecção.']);
        }

        $references = [
            'unit' => [Unit::class, 'code'],
            'category' => [ResultCategory::class, 'name'],
            'protocol' => [Protocol::class, 'code'],
            'standard' => [Standard::class, 'code'],
            'nwp' => [NormativeWorkProcedure::class, 'code'],
            'formula' => [Formula::class, 'name'],
        ];
        foreach ($references as $field => [$model, $column]) {
            $ids = $parameters->pluck($field.'_id')->filter()->unique();
            if ($ids->isEmpty()) {
                $values = collect();
            } else {
                $query = $model::query()->whereKey($ids);
                if ($field === 'formula') {
                    $query->where('is_active', true);
                }
                $values = $query->orderBy('id')->sharedLock()->pluck($column, 'id');
                if ($values->count() !== $ids->count()) {
                    throw ValidationException::withMessages(['parameters' => 'As referências de um ensaio mudaram. Reveja as opções seleccionadas.']);
                }
            }
            $parameters->transform(function (array $parameter) use ($field, $values): array {
                $parameter[$field.'_label'] = $values->get($parameter[$field.'_id'] ?? null);

                return $parameter;
            });
        }

        $attributes = $this->safe()->except(['parameters']);
        $attributes['price'] = $parameters->filter(fn (array $item): bool => (bool) $item['count'])
            ->sum(fn (array $item): float => (float) $prices->get($item['parameter_id']));

        return ['attributes' => $attributes, 'parameters' => $parameters->all()];
    }

    private function encodeJsonValue(mixed $value): string
    {
        if (is_string($value)) {
            json_decode($value, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $value;
            }
        }

        return json_encode($value ?? [], JSON_THROW_ON_ERROR);
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! is_array($this->input('parameters')) || $validator->errors()->has('parameters')) {
                    return;
                }
                $parameterIds = collect($this->input('parameters', []))
                    ->pluck('parameter_id')
                    ->filter(fn (mixed $id): bool => filter_var($id, FILTER_VALIDATE_INT) !== false)
                    ->map(fn ($id) => (int) $id)
                    ->values();

                if ($parameterIds->duplicates()->isNotEmpty()) {
                    $validator->errors()->add('parameters', 'O perfil não pode repetir o mesmo parâmetro.');
                }

                if ($parameterIds->isEmpty()) {
                    return;
                }

                $inactiveParameters = Parameter::query()
                    ->whereIn('id', $parameterIds)
                    ->where('active', false)
                    ->pluck('name');

                if ($inactiveParameters->isNotEmpty()) {
                    $validator->errors()->add(
                        'parameters',
                        'Todos os parâmetros do perfil devem estar activos. Inactivos: '.$inactiveParameters->implode(', ')
                    );
                }

                collect($this->input('parameters', []))
                    ->each(function (mixed $parameter, int $index) use ($validator): void {
                        if (! is_array($parameter)) {
                            return;
                        }

                        $min = data_get($parameter, 'min_ref_value');
                        $max = data_get($parameter, 'max_ref_value');

                        if ($min !== null && $min !== '' && ! is_numeric($min)) {
                            $validator->errors()->add("parameters.$index.min_ref_value", 'O limite mínimo deve ser numérico.');
                        }

                        if ($max !== null && $max !== '' && ! is_numeric($max)) {
                            $validator->errors()->add("parameters.$index.max_ref_value", 'O limite máximo deve ser numérico.');
                        }

                        if (
                            $min !== null && $min !== ''
                            && $max !== null && $max !== ''
                            && is_numeric($min) && is_numeric($max)
                            && (float) $max < (float) $min
                        ) {
                            $validator->errors()->add("parameters.$index.max_ref_value", 'O limite máximo não pode ser inferior ao mínimo.');
                        }
                    });

                $categoryId = $this->input('category_id');

                $profile = $this->isMethod('post') ? null : Profile::query()->find((int) $this->route('profile'));
                if (! $categoryId && ! $profile?->matrixes()->exists()) {
                    return;
                }
                if ($validator->errors()->has('category_id')) {
                    return;
                }
                $analysisCategory = AnalysisCategory::query()->with('department:id')->find($categoryId);
                if (! $analysisCategory?->department) {
                    $validator->errors()->add(
                        'category_id',
                        'A categoria analítica do perfil deve estar vinculada a um departamento.'
                    );

                    return;
                }

                if ($profile) {
                    $conflicts = $profile->matrixes()->whereHas('profiles', fn ($query) => $query
                        ->whereKeyNot($profile->id)
                        ->whereDoesntHave('type', fn ($category) => $category->where('department_id', $analysisCategory->department_id)))
                        ->pluck('matrixes.code');
                    if ($conflicts->isNotEmpty()) {
                        $validator->errors()->add('category_id', 'O departamento não corresponde aos outros perfis das matrizes '.$conflicts->join(', ').'.');
                    }
                }
            },
        ];
    }
}
