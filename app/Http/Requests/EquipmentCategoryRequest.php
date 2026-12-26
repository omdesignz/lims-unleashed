<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class EquipmentCategoryRequest extends FormRequest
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
        if ($this->isMethod('post')) {
            $rules = [
                'name' => 'required|min:1|unique:equipment_categories,name',
                'description' => 'nullable',
                'code' => 'required|min:1',
                'parent_id' => 'nullable|integer',
            ];
        } else {
            $rules = [
                'name' => 'required|min:1|unique:equipment_categories,name,'.request()->parent,
                'description' => 'nullable',
                'code' => 'required|min:1',
                'parent_id' => 'nullable|integer',
            ];
        }

        return $rules;
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'name' => trans('gestlab.general.labels.equipment_categories.name'),
            'code' => trans('gestlab.general.labels.equipment_categories.code'),
            'description' => trans('gestlab.general.labels.equipment_categories.description'),
            'parent_id' => trans('gestlab.general.labels.equipment_categories.parent_id'),
        ];
    }

    /**
     * Configure the validator instance.
     *
     * @param  Validator  $validator
     * @return void
     */
    public function prepareForValidation()
    {
        $this->merge([
            'parent_id' => data_get($this->input('parent_id'), 'value'),
        ]);
    }
}
