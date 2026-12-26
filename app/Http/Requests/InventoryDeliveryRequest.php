<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class InventoryDeliveryRequest extends FormRequest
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
                'sales_date' => 'required|date',
                'customer_id' => 'required|exists:customers,id',
                'items' => 'required|array|min:1',
                'items.*.item_id' => 'required|exists:i_items,id',
                'items.*.qty' => 'required|numeric|decimal:0,4|min:0.0001',
                'items.*.expected_date' => 'required|date',
                'items.*.actual_date' => 'required|date',
                'items.*.warehouse_id' => 'required|exists:i_warehouses,id',
            ];
        } else {
            $rules = [
                'sales_date' => 'required|date',
                'customer_id' => 'required|exists:customers,id',
                'items' => 'required|array|min:1',
                'items.*.item_id' => 'required|exists:i_items,id',
                'items.*.qty' => 'required|numeric|decimal:0,4|min:0.0001',
                'items.*.expected_date' => 'required|date',
                'items.*.actual_date' => 'required|date',
                'items.*.warehouse_id' => 'required|exists:i_warehouses,id',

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
            'sales_date' => trans('gestlab.general.labels.ideliveries.sales_date'),
            'customer_id' => trans('gestlab.general.labels.ideliveries.customer_id'),
            'items' => trans('gestlab.general.labels.ideliverydetails.items'),
            'items.*.item_id' => trans('gestlab.general.labels.ideliverydetails.item_id'),
            'items.*.expected_date' => trans('gestlab.general.labels.ideliverydetails.expected_date'),
            'items.*.actual_date' => trans('gestlab.general.labels.ideliverydetails.actual_date'),
            'items.*.qty' => trans('gestlab.general.labels.ideliverydetails.qty'),
            'items.*.warehouse_id' => trans('gestlab.general.labels.ideliverydetails.warehouse_id'),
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
            'items.*.item_id.required' => 'É obrigatória a indicação de um valor para o campo item',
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
            'customer_id' => $this->input('customer_id.value'),
            'items' => collect($this->input('items'))->map(fn ($item): array => [
                'item_id' => data_get($item, 'item_id.value'),
                'warehouse_id' => data_get($item, 'warehouse_id.value'),
                'qty' => data_get($item, 'qty'),
                'expected_date' => data_get($item, 'expected_date'),
                'actual_date' => data_get($item, 'actual_date'),
            ])->all(),
        ]);
    }
}
