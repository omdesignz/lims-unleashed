<?php

namespace App\Http\Requests;

use App\Models\InventoryOrder;
use App\Services\SampleLaboratoryAccess;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InventoryOrderRequest extends FormRequest
{
    public function authorize(SampleLaboratoryAccess $access): bool
    {
        $order = $this->route('order') ?? $this->route('iorder');
        if ($order instanceof InventoryOrder) {
            abort_unless($order->lab_id === $access->activeLabId(), 404);
        }

        return ! $this->session()->has('impersonate')
            && $this->user()->can($this->isMethod('post') ? 'add_iorders' : 'edit_iorders');
    }

    protected function prepareForValidation(): void
    {
        $legacy = $this->routeIs('iorders.*') && ! $this->has('order_items');
        $lines = $this->input($legacy ? 'items' : 'order_items');
        $supplier = $this->input('supplier_id');
        $status = $this->input('status', $legacy ? 'PENDING' : null);
        if (is_array($lines)) {
            foreach ($lines as $index => $line) {
                if (! is_array($line)) {
                    continue;
                }
                if ($legacy) {
                    foreach (['item_id', 'warehouse_id'] as $field) {
                        $value = $line[$field] ?? null;
                        $line[$field] = is_array($value) ? ($value['value'] ?? null) : $value;
                    }
                    $line['unit_price'] ??= 0;
                }
                if (is_string($line['status'] ?? null)) {
                    $line['status'] = strtoupper($line['status']);
                }
                $lines[$index] = $line;
            }
        }

        $this->merge([
            'supplier_id' => $legacy && is_array($supplier) ? ($supplier['value'] ?? null) : $supplier,
            'status' => is_string($status) ? strtoupper($status) : $status,
            'order_items' => $lines,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        $labId = $access->activeLabId();
        $order = $this->route('order') ?? $this->route('iorder');
        $number = ['bail', 'required', 'numeric', 'decimal:0,4', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D'];

        return [
            'supplier_id' => ['bail', 'required', 'integer', Rule::exists('i_suppliers', 'id')->whereNull('deleted_at')],
            'date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'string', Rule::in(['PENDING', 'APPROVED', 'ORDERED', 'CANCELLED'])],
            'obs' => ['nullable', 'string', 'max:500'],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'order_items' => ['required', 'array', 'list', 'min:1'],
            'order_items.*' => ['required', 'array'],
            'order_items.*.id' => $order instanceof InventoryOrder
                ? ['bail', 'nullable', 'integer', 'distinct', Rule::exists('i_order_details', 'id')->where('order_id', $order->id)->whereNull('deleted_at')]
                : ['prohibited'],
            'order_items.*.item_id' => ['bail', 'required', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->whereNotNull('unit_id')->whereNull('deleted_at')],
            'order_items.*.qty' => [...$number, 'min:0.0001'],
            'order_items.*.unit_price' => [...$number, 'min:0'],
            'order_items.*.warehouse_id' => ['bail', 'required', 'integer', Rule::exists('i_warehouses', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'order_items.*.expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
            'order_items.*.actual_date' => $this->routeIs('iorders.*') ? ['nullable', 'date_format:Y-m-d'] : ['exclude'],
            'order_items.*.status' => ['nullable', 'string', Rule::in(['PENDING', 'APPROVED', 'ORDERED', 'CANCELLED'])],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $total = BigDecimal::zero();
            foreach ($this->input('order_items') as $index => $item) {
                $line = BigDecimal::of($item['qty'])->multipliedBy($item['unit_price'])->toScale(4, RoundingMode::HalfUp);
                $total = $total->plus($line);
                if ($total->isGreaterThan('9999999999999999.9999')) {
                    $validator->errors()->add("order_items.$index.unit_price", 'O total excede o limite do pedido. Confirme o preço e a quantidade.');

                    return;
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'date' => 'data do pedido',
            'supplier_id' => 'fornecedor',
            'obs' => 'observações',
            'status' => 'estado do pedido',
            'order_items' => 'artigos',
            'order_items.*.item_id' => 'artigo',
            'order_items.*.expected_date' => 'data prevista',
            'order_items.*.unit_price' => 'preço unitário',
            'order_items.*.qty' => 'quantidade',
            'order_items.*.warehouse_id' => 'armazém',
        ];
    }
}
