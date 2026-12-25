<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InventoryItemSupplierRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()?->can($this->isMethod('post') ? 'add_isuppliers' : 'edit_isuppliers');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        $id = $this->route('isupplier') ?? $this->route('supplier');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('i_suppliers', 'name')->ignore((int) $id)],
            'address' => ['required', 'string', 'max:3000'],
            'qualify' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Get custom attributes for validator errors.
     */
    public function attributes(): array
    {
        return [
            'name' => trans('gestlab.general.labels.isuppliers.name'),
            'address' => trans('gestlab.general.labels.isuppliers.address'),
        ];
    }
}
