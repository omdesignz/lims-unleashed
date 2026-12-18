<?php

namespace App\Support;

use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\VAPProposal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ValidatedInput;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as LaravelValidator;

class ProposalAuthoringPayload
{
    /** @param array<string, mixed> $data
     */
    public static function validator(array $data, bool $creating, bool $requireRevision = false): LaravelValidator
    {
        if (is_array($data['items'] ?? null)) {
            foreach ($data['items'] as &$item) {
                if (is_array($item) && is_string($item['itemable_type'] ?? null)) {
                    $type = str_replace('\\\\', '\\', $item['itemable_type']);
                    $item['itemable_type'] = Relation::getMorphedModel($type) ?? $type;
                }
            }
            unset($item);
        }

        $rules = [
            'service_location' => ['required', 'string', 'max:255'],
            'obs' => ['nullable', 'string'],
            'tolerance_days' => ['required', 'integer', 'min:1', 'max:365'],
            'withhold_tax' => ['boolean'],
            'use_matrix_price' => ['boolean'],
            'items' => ['required', 'array', 'list', 'min:1'],
            'items.*' => ['array'],
            'items.*.item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.item_description' => ['required', 'string', 'max:255'],
            'items.*.standard_id' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'items.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'items.*.itemable_type' => ['nullable', 'required_with:items.*.itemable_id', Rule::in([Matrix::class, Parameter::class])],
            'items.*.itemable_id' => ['nullable', 'required_with:items.*.itemable_type', 'integer', 'min:1'],
            'items.*.discount_percentage' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'items.*.discount_id' => ['nullable', 'integer', 'min:1'],
            'items.*.tax_percentage' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'items.*.tax_id' => ['nullable', 'integer', 'min:1'],
            'items.*.charge_tax' => ['boolean'],
            'items.*.withhold_tax' => ['boolean'],
            'items.*.exemption_id' => ['nullable', 'integer', 'min:1'],
            'items.*.exemption_code' => ['nullable', 'string', 'max:50'],
            'items.*.obs' => ['nullable', 'string'],
        ];
        if ($creating) {
            $rules += [
                'customer_id' => ['required', 'integer', 'min:1'],
                'warehouse_id' => ['required', 'integer', 'min:1'],
                'department_id' => ['required', 'integer', 'min:1'],
                'template_id' => ['required', 'integer', 'min:1'],
            ];
        } else {
            $rules['revision'] = [$requireRevision ? 'required' : 'sometimes', 'string', 'size:64'];
            $rules['revision_reason'] = ['required', 'string', 'min:10'];
        }

        $validator = Validator::make($data, $rules);
        $validator->after(function (LaravelValidator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($validator->getData()['items'] as $index => $item) {
                if (filled($item['itemable_type'] ?? null) && isset($item['item_id']) && (int) $item['item_id'] !== (int) $item['itemable_id']) {
                    $validator->errors()->add("items.{$index}.item_id", 'A referência do item não corresponde à origem seleccionada.');
                }
            }
        });

        return $validator;
    }

    public static function revision(VAPProposal $proposal): string
    {
        return hash('sha256', json_encode([
            $proposal->getRawOriginal(),
            $proposal->items->sortBy('id')->map->getRawOriginal()->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /** Lock referenced records in a consistent order and recheck them after model events.
     * @param  array<string, mixed>  $data
     */
    public function checkReferences(array $data): void
    {
        $references = [];
        if (isset($data['template_id'])) {
            $references = [
                'proposal_templates' => ['template_id' => $data['template_id']],
                'customers' => ['customer_id' => $data['customer_id']],
                'warehouses' => ['warehouse_id' => $data['warehouse_id']],
                'departments' => ['department_id' => $data['department_id']],
            ];
        }
        $catalogues = [
            'unit_id' => 'units', 'standard_id' => 'standards', 'discount_id' => 'discount_categories',
            'tax_id' => 'tax_types', 'exemption_id' => 'tax_exemptions',
        ];
        foreach ($data['items'] as $index => $item) {
            foreach ($catalogues as $key => $table) {
                if (isset($item[$key])) {
                    $references[$table]["items.{$index}.{$key}"] = $item[$key];
                }
            }
            if (isset($item['itemable_type'])) {
                $table = $item['itemable_type'] === Matrix::class ? 'matrixes' : 'parameters';
                $references[$table]["items.{$index}.itemable_id"] = $item['itemable_id'];
            }
        }

        $errors = [];
        ksort($references);
        foreach ($references as $table => $fields) {
            $source = DB::table($table)->whereNull('deleted_at')->whereIntegerInRaw('id', array_unique(array_values($fields)));
            if ($table === 'warehouses') {
                $source->where('customer_id', $data['customer_id']);
            }

            $source->orderBy('id')->lockForUpdate();
            $ids = $table === 'proposal_templates' ? $source->get()->pluck('id') : $source->pluck('id');
            foreach (array_diff($fields, $ids->all()) as $field => $id) {
                $errors[$field] = $table === 'warehouses'
                    ? 'Escolha um armazém activo do cliente seleccionado.'
                    : 'A referência seleccionada já não está disponível.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>|ValidatedInput  $data
     * @return array<string, mixed>
     */
    public function forWrite(array|ValidatedInput $data, bool $creating): array
    {
        $validated = $data instanceof ValidatedInput ? $data->all() : self::validator($data, $creating)->validate();
        $this->checkReferences($validated);
        $items = $validated['items'];
        $subtotal = $discount = $tax = BigDecimal::of('0.00');
        $lines = [];
        foreach ($items as $index => $item) {
            $gross = BigDecimal::of((string) $item['unit_price'])->multipliedBy((string) $item['qty'])->toScale(2, RoundingMode::HalfUp);
            if ($gross->isGreaterThan('99999999.99')) {
                throw ValidationException::withMessages(["items.{$index}.unit_price" => 'O valor da linha excede o limite permitido.']);
            }
            $percent = BigDecimal::of((string) ($item['discount_percentage'] ?? 0));
            $reduction = $percent->isPositive()
                ? $gross->multipliedBy($percent)->dividedBy(100, 2, RoundingMode::HalfUp)
                : BigDecimal::of((string) ($item['discount_amount'] ?? 0))->toScale(2);
            if ($reduction->isGreaterThan($gross)) {
                throw ValidationException::withMessages(["items.{$index}.discount_amount" => 'O desconto não pode exceder o valor da linha.']);
            }
            $net = $gross->minus($reduction);
            $taxPercent = $item['tax_percentage'] ?? 0;
            $charge = ($item['charge_tax'] ?? false)
                ? $net->multipliedBy((string) $taxPercent)->dividedBy(100, 2, RoundingMode::HalfUp)
                : BigDecimal::of('0.00');
            $lines[] = [
                'item_id' => $item['item_id'] ?? null,
                'itemable_type' => $item['itemable_type'] ?? null,
                'itemable_id' => $item['itemable_id'] ?? null,
                'item_description' => $item['item_description'],
                'standard_id' => $item['standard_id'] ?? null,
                'unit_id' => $item['unit_id'],
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'total' => (string) $net,
                'discount_percentage' => (string) $percent,
                'discount_amount' => (string) $reduction,
                'discount_id' => $item['discount_id'] ?? null,
                'tax_percentage' => $taxPercent,
                'tax_amount' => (string) $charge,
                'tax_id' => $item['tax_id'] ?? null,
                'charge_tax' => (bool) ($item['charge_tax'] ?? false),
                'withhold_tax' => (bool) ($item['withhold_tax'] ?? false),
                'exemption_id' => $item['exemption_id'] ?? null,
                'exemption_code' => $item['exemption_code'] ?? null,
                'obs' => $item['obs'] ?? null,
            ];
            $subtotal = $subtotal->plus($net);
            $discount = $discount->plus($reduction);
            $tax = $tax->plus($charge);
        }

        $total = $subtotal->plus($tax);
        if ($total->isGreaterThan('99999999.99') || $discount->isGreaterThan('99999999.99')) {
            throw ValidationException::withMessages(['items' => 'O total da proposta excede o limite permitido.']);
        }

        return [...$validated, 'items' => $lines, 'totals' => [
            'sub_total' => (string) $subtotal,
            'discount' => (string) $discount,
            'tax' => (string) $tax,
            'total' => (string) $total,
        ]];
    }
}
