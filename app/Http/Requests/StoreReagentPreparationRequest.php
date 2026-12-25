<?php

namespace App\Http\Requests;

use App\Services\ReagentRegister;

class StoreReagentPreparationRequest extends QualityRecordRequest
{
    protected const FIGURES = ['quantity'];

    protected function permission(): string
    {
        return 'edit_inventory';
    }

    public function authorize(): bool
    {
        return parent::authorize() && ReagentRegister::canPrepare($this->user())
            && (! $this->filled('equipment_id') || $this->user()->can('view_iequipments'))
            && (! $this->input('reference_ids') || $this->user()->can('view_calibrations'));
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_array($this->input('sources'))) {
            $this->merge(['sources' => array_map(static function (mixed $source): mixed {
                if (is_array($source) && is_string($source['quantity'] ?? null)) {
                    $source['quantity'] = str_replace(',', '.', trim($source['quantity']));
                }

                return $source;
            }, $this->input('sources'))]);
        }
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $quantity = ['bail', 'required', 'numeric', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D', 'min:0.0001'];

        return [
            'request_id' => ['required', 'uuid'],
            'item_id' => ['required', 'integer', 'min:1'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'batch_number' => ['nullable', 'string', 'max:64'],
            'quantity' => $quantity,
            'prepared_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expiry_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'after_or_equal:prepared_on'],
            'reference' => ['required', 'string', 'min:3', 'max:180'],
            'storage' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'equipment_id' => ['nullable', 'integer', 'min:1'],
            'reference_ids' => ['nullable', 'array', 'list', 'max:20'],
            'reference_ids.*' => ['integer', 'distinct', 'min:1'],
            'sources' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'sources.*' => ['required', 'array:batch_id,quantity,material_certificate_id'],
            'sources.*.batch_id' => ['required', 'integer', 'distinct', 'min:1'],
            'sources.*.material_certificate_id' => ['nullable', 'integer', 'min:1'],
            'sources.*.quantity' => $quantity,
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'quantity.regex' => 'Indique uma quantidade com até quatro casas decimais.',
            'sources.*.quantity.regex' => 'Indique uma quantidade com até quatro casas decimais.',
            'sources.*.batch_id.distinct' => 'O lote já consta da preparação. Registe a quantidade total numa só linha.',
            'sources.required' => 'Identifique pelo menos um lote de origem.',
            'sources.*.batch_id.required' => 'Seleccione o lote de origem.',
            'sources.*.quantity.required' => 'Indique a quantidade utilizada.',
            'expiry_date.after_or_equal' => 'A validade deve incluir o dia da preparação e a data actual.',
        ];
    }
}
