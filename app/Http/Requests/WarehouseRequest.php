<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can($this->isMethod('post') ? 'add_warehouses' : 'edit_warehouses');
    }

    protected function prepareForValidation(): void
    {
        if (is_array($customer = $this->input('customer_id'))) {
            $this->merge(['customer_id' => $customer['value'] ?? null]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $id = (int) $this->route('warehouse');
        $text = ['nullable', 'string', 'max:255'];

        return [
            'email' => ['required', 'string', 'email', 'min:6', 'max:255', Rule::unique('warehouses')->ignore($id)],
            'invoicing_email' => [...$text, 'email', 'min:6'],
            'primary_phone' => $text,
            'alternative_phone' => $text,
            'nif' => $text,
            'address' => ['required', 'string'],
            'municipality' => $text,
            'province' => $text,
            'focal_point' => $text,
            'focal_point_email' => [...$text, 'email'],
            'focal_point_contact' => $text,
            'description' => ['nullable', 'string'],
            'code' => [...$text, 'min:6', Rule::unique('warehouses')->ignore($id)],
            'name' => [...$text, 'min:6', Rule::unique('warehouses')->ignore($id)],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->withoutTrashed()],
        ];
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return [
            'email' => trans('gestlab.general.labels.warehouses.email'),
            'primary_phone' => trans('gestlab.general.labels.warehouses.primary_phone'),
            'alternative_phone' => trans('gestlab.general.labels.warehouses.alternative_phone'),
            'nif' => trans('gestlab.general.labels.warehouses.nif'),
            'address' => trans('gestlab.general.labels.warehouses.address'),
            'description' => trans('gestlab.general.labels.warehouses.description'),
            'customer_id' => trans('gestlab.general.labels.warehouses.customer_id'),
            'code' => trans('gestlab.general.labels.warehouses.code'),
            'name' => trans('gestlab.general.labels.warehouses.name'),
            'focal_point' => trans('gestlab.general.labels.warehouses.focal_point'),
            'focal_point_email' => trans('gestlab.general.labels.warehouses.focal_point_email'),
            'focal_point_contact' => trans('gestlab.general.labels.warehouses.focal_point_contact'),
        ];
    }
}
