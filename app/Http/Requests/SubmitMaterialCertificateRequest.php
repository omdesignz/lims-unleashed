<?php

namespace App\Http\Requests;

use App\Services\ReagentRegister;
use Illuminate\Validation\Rule;

class SubmitMaterialCertificateRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return 'edit_inventory';
    }

    public function authorize(): bool
    {
        return parent::authorize() && ReagentRegister::readable($this->user());
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_array($this->input('properties'))) {
            $this->merge(['properties' => collect($this->input('properties'))->map(function (mixed $property): mixed {
                if (is_array($property)) {
                    foreach (['value', 'uncertainty'] as $field) {
                        if (is_string($property[$field] ?? null)) {
                            $property[$field] = str_replace(',', '.', trim($property[$field]));
                        }
                    }
                }

                return $property;
            })->all()]);
        }
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $number = ['bail', 'regex:/^(?=.{1,48}$)[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,2})?$/D', 'numeric'];

        return [
            'kind' => ['required', Rule::in(['certified', 'reference'])],
            'number' => ['required', 'string', 'max:120'],
            'producer' => ['required', 'string', 'max:200'],
            'producer_lot' => ['required', 'string', 'max:120'],
            'matrix' => ['required', 'string', 'max:200'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['required', 'date_format:Y-m-d', 'after:issued_on', 'after_or_equal:today'],
            'storage' => ['required', 'string', 'max:500'],
            'intended_use' => ['required', 'string', 'max:1000'],
            'traceability' => ['required', 'string', 'min:5', 'max:2000'],
            'properties' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'properties.*' => ['array:name,value,unit,uncertainty,coverage'],
            'properties.*.name' => ['required', 'string', 'distinct:ignore_case', 'max:150'],
            'properties.*.value' => ['required', ...$number],
            'properties.*.unit' => ['required', 'string', 'max:60'],
            'properties.*.uncertainty' => ['required_if:kind,certified', 'nullable', ...$number, 'gt:0'],
            'properties.*.coverage' => ['required_if:kind,certified', 'nullable', 'string', 'max:120'],
            'evidence_reference' => ['required_without:attachment', 'nullable', 'string', 'max:255'],
            'attachment' => ['required_without:evidence_reference', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'reference_ids' => ['nullable', 'array', 'list', 'max:20'],
            'reference_ids.*' => ['integer', 'distinct', 'min:1'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'evidence_reference.required_without' => 'Anexe o documento ou indique a referência do arquivo controlado.',
            'attachment.required_without' => 'Anexe o documento ou indique a referência do arquivo controlado.',
            'properties.*.name.distinct' => 'Cada propriedade deve ter uma identificação distinta.',
            'properties.*.uncertainty.required_if' => 'Indique a incerteza declarada para cada valor certificado.',
            'properties.*.coverage.required_if' => 'Indique o factor ou o intervalo de cobertura declarado.',
        ];
    }
}
