<?php

namespace App\Actions;

use App\Enums\Orders\InventoryOrderItemStatus;
use App\Enums\Orders\InventoryOrderTrackingStatus;
use App\Models\Inventory;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Services\InventoryAvailability;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SupplierQualification;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One pending purchase order per supplier for whatever is at or below its minimum stock. */
class CreateRestockOrders
{
    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access) {}

    /** @return array{orders: int, incomplete: list<string>, blocked: list<string>} Orders created, items left out and suppliers left out. */
    public function execute(int $userId, int $labId, ?int $categoryId = null, ?int $warehouseId = null): array
    {
        return DB::transaction(function () use ($userId, $labId, $categoryId, $warehouseId): array {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            // Locks the laboratory, so a second click waits and finds the orders of the first.
            $this->access->operator($userId, $labId, 'add_iorders');

            $low = $this->lowStock($labId, $categoryId, $warehouseId);
            [$ready, $incomplete] = $low->partition(fn (Inventory $stock): bool => $stock->item->unit_id !== null && $stock->item->supplier !== null);
            $suppliers = InventoryItemSupplier::query()->whereKey($ready->pluck('item.supplier_id')->unique())
                ->orderBy('id')->lockForUpdate()->get();
            $gate = app(SupplierQualification::class);
            $cards = $gate->cards($labId, $suppliers->modelKeys());
            [$blocked, $allowed] = $suppliers->partition(fn (InventoryItemSupplier $supplier): bool => (bool) $cards[$supplier->id]['blocked']['supply']);

            foreach ($allowed as $supplier) {
                $decision = $gate->commitment($labId, $supplier, 'supply', $cards[$supplier->id]);
                $this->order($userId, $labId, $supplier, $decision, $ready->where('item.supplier_id', $supplier->id));
            }

            return [
                'orders' => $allowed->count(),
                'incomplete' => $incomplete->pluck('item.name')->unique()->values()->all(),
                'blocked' => $blocked->pluck('name')->values()->all(),
            ];
        });
    }

    /** @return Collection<int, Inventory> */
    private function lowStock(int $labId, ?int $categoryId, ?int $warehouseId): Collection
    {
        $usable = InventoryAvailability::usableSql();

        return Inventory::forLaboratory($labId)->select('inventory.*')->selectRaw($usable.' as usable_quantity')
            ->whereRaw($usable.' <= inventory.min_stock_level')
            ->whereHas('item')->whereHas('warehouse')
            ->when($warehouseId, fn ($q) => $q->where('inventory.warehouse_id', $warehouseId))
            ->when($categoryId, fn ($q) => $q->whereHas('item', fn ($item) => $item->where('category_id', $categoryId)))
            ->whereNotExists(InventoryOrderDetail::query()->outstandingForPosition()->toBase())
            ->with('item.supplier')->orderBy('id')->get();
    }

    /** @param Collection<int, Inventory> $stock
     * @param array<string,mixed> $decision */
    private function order(int $userId, int $labId, InventoryItemSupplier $supplier, array $decision, Collection $stock): void
    {
        $currency = $supplier->currency ?? 'AOA';
        $order = InventoryOrder::query()->create([
            'lab_id' => $labId,
            'date' => today(),
            'user_id' => $userId,
            'supplier_id' => $supplier->id, 'supplier_decision' => $decision,
            'status' => InventoryOrderTrackingStatus::PENDING,
            'obs' => 'Reposição criada a partir da análise de inventário.',
            'order_year' => now()->year,
            'currency' => $currency,
        ]);

        foreach ($stock as $position) {
            InventoryOrderDetail::query()->create([
                'order_id' => $order->id,
                'item_id' => $position->item_id,
                'warehouse_id' => $position->warehouse_id,
                // Enough to reach three times the minimum.
                'qty' => InventoryQuantity::fromScaled(max(
                    InventoryQuantity::toScaled($position->min_stock_level) * 3 - InventoryQuantity::toScaled($position->usable_quantity), 10000)),
                'unit_price' => (float) $position->item->last_purchase_price ?: (float) $position->item->standard_cost,
                'status' => InventoryOrderItemStatus::PENDING,
                'expected_date' => today()->addDays(7),
                'currency' => $currency,
            ]);
        }

        $order->update(['total_amount' => $order->items()->sum('total_price')]);
    }
}
