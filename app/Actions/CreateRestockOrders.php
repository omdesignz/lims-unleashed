<?php

namespace App\Actions;

use App\Enums\Orders\InventoryOrderItemStatus;
use App\Enums\Orders\InventoryOrderTrackingStatus;
use App\Models\Inventory;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Services\LaboratoryWorkflowMutationAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One pending purchase order per supplier for whatever is at or below its minimum stock. */
class CreateRestockOrders
{
    /** Orders whose goods are still expected. */
    private const OPEN = [
        InventoryOrderTrackingStatus::PENDING,
        InventoryOrderTrackingStatus::APPROVED,
        InventoryOrderTrackingStatus::PLACED,
        InventoryOrderTrackingStatus::ORDERED,
        InventoryOrderTrackingStatus::PROCESS_IN_PROGRESS,
        InventoryOrderTrackingStatus::PARTIALLY_RECEIVED,
        InventoryOrderTrackingStatus::DELAYED,
    ];

    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access) {}

    /** @return array{orders: int, incomplete: list<string>, blocked: list<string>} Orders created, items left out and suppliers left out. */
    public function execute(int $userId, int $labId): array
    {
        return DB::transaction(function () use ($userId, $labId): array {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            // Locks the laboratory, so a second click waits and finds the orders of the first.
            $this->access->operator($userId, $labId, 'add_iorders');

            $low = $this->lowStock($labId);
            [$ready, $incomplete] = $low->partition(fn (Inventory $stock): bool => $stock->item->unit_id !== null && $stock->item->supplier !== null);
            $suppliers = InventoryItemSupplier::query()->whereKey($ready->pluck('item.supplier_id')->unique())
                ->with(['assessments' => fn ($query) => $query->where('lab_id', $labId)->latest('assessment_date')->latest('id')])
                ->orderBy('id')->lockForUpdate()->get();
            [$blocked, $allowed] = $suppliers->partition($this->isBlocked(...));

            foreach ($allowed as $supplier) {
                $this->order($userId, $labId, $supplier, $ready->where('item.supplier_id', $supplier->id));
            }

            return [
                'orders' => $allowed->count(),
                'incomplete' => $incomplete->pluck('item.name')->unique()->values()->all(),
                'blocked' => $blocked->pluck('name')->values()->all(),
            ];
        });
    }

    /** @return Collection<int, Inventory> */
    private function lowStock(int $labId): Collection
    {
        return Inventory::forLaboratory($labId)->whereColumn('qty_available', '<=', 'min_stock_level')
            ->whereHas('item')->whereHas('warehouse')
            ->whereNotExists(fn ($query) => $query->from('i_order_details as line')
                ->join('i_orders as purchase', 'purchase.id', '=', 'line.order_id')
                ->whereColumn('line.item_id', 'inventory.item_id')->whereColumn('line.warehouse_id', 'inventory.warehouse_id')
                ->whereColumn('line.received_qty', '<', 'line.qty')
                ->whereIn('purchase.status', array_column(self::OPEN, 'value'))
                ->whereNull('line.deleted_at')->whereNull('purchase.deleted_at'))
            ->with('item.supplier')->orderBy('id')->get();
    }

    private function isBlocked(InventoryItemSupplier $supplier): bool
    {
        $assessment = $supplier->assessments->first();

        return $assessment && (in_array($assessment->status, ['rejected', 'suspended'], true)
            || ($assessment->risk_level === 'critical' && ! $assessment->approved_supplier));
    }

    /** @param Collection<int, Inventory> $stock */
    private function order(int $userId, int $labId, InventoryItemSupplier $supplier, Collection $stock): void
    {
        $currency = $supplier->currency ?? 'AOA';
        $order = InventoryOrder::query()->create([
            'lab_id' => $labId,
            'date' => today(),
            'user_id' => $userId,
            'supplier_id' => $supplier->id,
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
                'qty' => max($position->min_stock_level * 3 - $position->qty_available, 1),
                'unit_price' => (float) $position->item->last_purchase_price ?: (float) $position->item->standard_cost,
                'status' => InventoryOrderItemStatus::PENDING,
                'expected_date' => today()->addDays(7),
                'currency' => $currency,
            ]);
        }

        $order->update(['total_amount' => $order->items()->sum('total_price')]);
    }
}
