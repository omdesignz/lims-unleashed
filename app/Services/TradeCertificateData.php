<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as Validation;
use LogicException;

class TradeCertificateData
{
    /** @return list<string> */
    private function lineFields(string $kind): array
    {
        return $kind === 'import' ? ['product_id', 'qty', 'origin', 'validity', 'lot', 'bl_no'] : ['product_id', 'qty'];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function normalize(string $kind, array $input): array
    {
        foreach (['importer_id', 'importer_warehouse_id', 'exporter_id', 'exporter_warehouse_id', 'currency_id', 'trans_type_id',
            'destination_country_id', 'country_origin_id', 'country_destination_id'] as $field) {
            if (array_key_exists($field, $input)) {
                $input[$field] = $this->option($input[$field]);
            }
        }
        if (is_array($input['items'] ?? null)) {
            $input['items'] = array_map(function (mixed $item) use ($kind): mixed {
                if (! is_array($item)) {
                    return $item;
                }
                $item = Arr::only($item, $this->lineFields($kind));
                if (array_key_exists('product_id', $item)) {
                    $item['product_id'] = $this->option($item['product_id']);
                }

                return $item;
            }, $input['items']);
        }

        return $input;
    }

    private function option(mixed $value): mixed
    {
        return is_array($value) && array_key_exists('value', $value) ? $value['value'] : $value;
    }

    /** @return array<string, mixed> */
    private function rules(string $kind, bool $observationsOnly = false): array
    {
        if (! in_array($kind, ['import', 'export'], true)) {
            throw new LogicException('Unsupported trade certificate kind.');
        }
        $rules = ['obs' => [$observationsOnly ? 'present' : 'nullable', 'nullable', 'string', 'max:5000']];
        foreach (['lab_id', 'user_id', 'cert_no', 'certificate_year', 'seq', 'invoice_id', 'invoiced', 'file_path', 'file', 'unique_hash', 'deleted_at'] as $field) {
            $rules[$field] = ['missing'];
        }
        if ($observationsOnly) {
            return $rules;
        }
        $rules += [
            'authorized_personnel' => ['required', 'string', 'max:255'], 'date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:100'], 'items.*' => ['required', 'array'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
        ];
        $directories = ['exporter_id', 'exporter_warehouse_id', 'trans_type_id'];
        $directories = array_merge($directories, $kind === 'import'
            ? ['importer_id', 'importer_warehouse_id', 'currency_id', 'destination_country_id']
            : ['country_origin_id', 'country_destination_id']);
        foreach ($directories as $field) {
            $rules[$field] = [$field === 'currency_id' ? 'nullable' : 'required', 'integer', 'min:1'];
        }
        foreach ($kind === 'import' ? ['port_exit', 'port_entry'] : ['origin_city', 'destination_city', 'expedition_location'] as $field) {
            $rules[$field] = ['required', 'string', 'max:255'];
        }
        if ($kind === 'import') {
            foreach (['vat', 'vat_cost', 'cost_freight', 'cost_insurance', 'cost_final'] as $field) {
                $rules[$field] = ['required', 'numeric', 'min:0', 'regex:/^\d{1,8}(\.\d{1,2})?$/'];
            }
            $rules['vat'][] = 'max:100';
            foreach (['origin', 'lot', 'bl_no'] as $field) {
                $rules['items.*.'.$field] = ['nullable', 'string', 'max:255'];
            }
            $rules['items.*.validity'] = ['nullable', 'date_format:Y-m-d'];
        } else {
            $rules['expedition_date'] = ['required', 'date_format:Y-m-d'];
        }

        return $rules;
    }

    /** @param array<string, mixed> $input */
    public function rejectLockedFields(Validation $validator, array $input): void
    {
        foreach (array_diff(array_keys($input), ['obs', '_method', '_token']) as $field) {
            $validator->errors()->add($field, 'O documento facturado está bloqueado. Apenas as observações podem ser corrigidas.');
        }
    }

    /** @param array<string, mixed> $input */
    public function validator(string $kind, array $input, bool $observationsOnly): Validation
    {
        $input = $this->normalize($kind, $input);
        $validator = Validator::make($input, $this->rules($kind, $observationsOnly), [], [
            'date' => 'data do certificado', 'authorized_personnel' => 'responsável autorizado',
            'obs' => 'observações', 'trans_type_id' => 'tipo de transporte',
            'importer_id' => 'importador', 'importer_warehouse_id' => 'armazém do importador',
            'exporter_id' => 'exportador', 'exporter_warehouse_id' => 'armazém do exportador',
            'port_exit' => 'porto de saída', 'port_entry' => 'porto de entrada',
            'origin_city' => 'cidade de origem', 'destination_city' => 'cidade de destino',
            'country_origin_id' => 'país de origem', 'country_destination_id' => 'país de destino',
            'destination_country_id' => 'país de destino', 'expedition_date' => 'data de expedição',
            'expedition_location' => 'local de expedição', 'currency_id' => 'moeda',
            'cost_final' => 'valor da mercadoria', 'cost_insurance' => 'seguro', 'cost_freight' => 'frete',
            'vat' => 'taxa de IVA', 'vat_cost' => 'valor do IVA',
            'items' => 'produtos', 'items.*.product_id' => 'produto', 'items.*.qty' => 'quantidade',
            'items.*.origin' => 'origem', 'items.*.validity' => 'validade', 'items.*.lot' => 'lote',
            'items.*.bl_no' => 'conhecimento de embarque',
        ]);
        if ($observationsOnly) {
            $validator->after(fn (Validation $validator) => $this->rejectLockedFields($validator, $input));
        } elseif ($kind === 'import') {
            $validator->after(function (Validation $validator) use ($input): void {
                if ($validator->errors()->hasAny(['cost_final', 'vat', 'vat_cost'])) {
                    return;
                }
                $tax = BigDecimal::of((string) $input['cost_final'])
                    ->multipliedBy((string) $input['vat'])
                    ->dividedBy(100, 2, RoundingMode::HalfUp);
                if (! $tax->isEqualTo((string) $input['vat_cost'])) {
                    $validator->errors()->add('vat_cost', 'O valor do IVA não corresponde à taxa e ao valor da mercadoria.');
                }
            });
        }

        return $validator;
    }
}
