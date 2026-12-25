<?php

namespace App\Support;

use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Services\InventoryAvailability;
use App\Services\InventoryForecast;
use Illuminate\Http\Request;

/**
 * Lines of a new need or purchase order, started from the items that ran low. Only
 * items of the active laboratory come through; nothing is stored.
 */
class ReplenishmentPrefill
{
    private const MAX_LINES = 50;

    public function __construct(private readonly InventoryForecast $forecast) {}

    /**
     * Reads `items` as ids or as {item_id, warehouse_id?, qty} rows, or a single `item_id`.
     *
     * @return list<array{item_id: int, warehouse_id: ?int, supplier_id: ?int, quantity: string, unit_price: ?string}>
     */
    public function lines(Request $request, int $labId): array
    {
        $wanted = collect($request->input('items', $request->input('item_id')))->take(self::MAX_LINES)
            ->map(function (mixed $line): ?array {
                $id = filter_var(is_array($line) ? ($line['item_id'] ?? null) : $line, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $quantity = is_array($line) ? ($line['qty'] ?? null) : null;
                $warehouse = is_array($line) && isset($line['warehouse_id'])
                    ? filter_var($line['warehouse_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
                if (! $id || $warehouse === false) {
                    return null;
                }

                return ['id' => $id, 'warehouse' => $warehouse, 'quantity' => is_numeric($quantity) && $quantity > 0 ? (float) $quantity : null];
            })->filter();

        $items = InventoryItem::forLaboratory($labId)->whereKey($wanted->pluck('id'))->whereNotNull('unit_id')
            ->with(['inventory' => fn ($stock) => $stock->select('inventory.*')->selectRaw(InventoryAvailability::usableSql().' as usable_quantity')
                ->whereHas('warehouse', fn ($warehouse) => $warehouse->where('lab_id', $labId))])
            ->get()->keyBy('id');

        return $wanted->map(function (array $line) use ($items): ?array {
            $id = $line['id'];
            $quantity = $line['quantity'];
            $item = $items->get($id);
            if (! $item) {
                return null;
            }
            $position = $line['warehouse'] ? $item->inventory->firstWhere('warehouse_id', $line['warehouse'])
                : $item->inventory->sortBy(fn (Inventory $stock): float => (float) $stock->usable_quantity - (float) $stock->reorder_point)->first();
            if ($line['warehouse'] && ! $position) {
                return null;
            }
            $quantity ??= ($position ? $this->forecast->suggestedOrder((float) $position->usable_quantity, (float) $position->reorder_point, (float) $item->reorder_qty) : null)
                ?? ((float) $item->reorder_qty ?: 1.0);
            $price = (float) $item->last_purchase_price ?: (float) $item->standard_cost;

            return [
                'item_id' => $id,
                'warehouse_id' => $position?->warehouse_id,
                'supplier_id' => $item->supplier_id,
                'quantity' => self::plain($quantity),
                'unit_price' => $price > 0 ? self::plain($price) : null,
            ];
        })->filter()->unique(fn (array $line): string => $line['item_id'].'_'.$line['warehouse_id'])->values()->all();
    }

    private static function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
    }
}
