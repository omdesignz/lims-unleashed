<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class VariableRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'max:255'],
            'value' => ['required', 'numeric', 'decimal:0,2', 'between:-9999999999999,9999999999999'],
            'formula_id' => ['required', 'integer', Rule::exists('formulas', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'name' => trans('gestlab.general.labels.variables.name'),
            'value' => trans('gestlab.general.labels.variables.value'),
            'formula_id' => trans('gestlab.general.labels.variables.formula_id'),
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Configure the validator instance.
     *
     * @param  Validator  $validator
     * @return void
     */
    public function prepareForValidation()
    {
        $formulaId = request()->input('formula_id');

        $this->merge([
            'formula_id' => is_array($formulaId) ? ($formulaId['value'] ?? null) : $formulaId,
        ]);
    }
}
