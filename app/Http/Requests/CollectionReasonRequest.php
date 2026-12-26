<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CollectionReasonRequest extends FormRequest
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
                'name' => 'required|min:1|unique:collection_reasons,name',
                'description' => 'nullable',
                'code' => 'required|min:1',
                'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            ];
        } else {
            $rules = [
                'name' => 'required|min:1|unique:collection_reasons,name,'.request()->reason,
                'description' => 'nullable',
                'code' => 'required|min:1',
                'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],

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
            'name' => trans('gestlab.general.labels.collection_reasons.name'),
            'code' => trans('gestlab.general.labels.collection_reasons.code'),
            'description' => trans('gestlab.general.labels.collection_reasons.description'),
            'department_id' => trans('gestlab.general.labels.collection_reasons.department_id'),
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
        $department = $this->input('department_id');

        $this->merge([
            'department_id' => is_array($department) ? data_get($department, 'value') : $department,
        ]);
    }
}
