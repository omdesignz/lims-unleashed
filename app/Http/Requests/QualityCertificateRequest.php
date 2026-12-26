<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class QualityCertificateRequest extends FormRequest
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
        // Customer, laboratory code and site come from the accession and are never edited here.
        return [
            'obs' => ['nullable', 'string', 'max:5000'],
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
            'customer_id' => trans('gestlab.general.labels.quality_certificates.customer_id'),
            'cl_id' => trans('gestlab.general.labels.quality_certificates.cl_id'),
            'product_id' => trans('gestlab.general.labels.quality_certificates.product_id'),
            'warehouse_id' => trans('gestlab.general.labels.quality_certificates.warehouse_id'),
            'invoice_id' => trans('gestlab.general.labels.quality_certificates.invoice_id'),
            'obs' => trans('gestlab.general.labels.quality_certificates.obs'),
            'status' => trans('gestlab.general.labels.quality_certificates.status'),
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
            'customer_id' => data_get($this->input('customer_id'), 'value'),
            'warehouse_id' => data_get($this->input('warehouse_id'), 'value'),
            'cl_id' => data_get($this->input('cl_id'), 'value'),
            'product_id' => data_get($this->input('product_id'), 'value'),
            'invoice_id' => data_get($this->input('invoice_id'), 'value'),
            'status' => request()->boolean('status'),
        ]);
    }
}
