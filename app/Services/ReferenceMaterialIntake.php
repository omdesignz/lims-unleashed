<?php

namespace App\Services;

use App\Enums\Orders\InventoryOrderItemStatus;
use App\Enums\Orders\InventoryOrderTrackingStatus;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryOrderDetail;
use App\Models\User;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class ReferenceMaterialIntake
{
    /** @return Collection<int,array<string,mixed>> */
    public function choices(int $lab, User $actor, string $kind, string $search): Collection
    {
        abort_if(session()->has('impersonate'), 403);
        abort_unless(ReagentRegister::readable($actor) && ($kind === 'order'
            ? $actor->can('view_iorders') && $actor->can('edit_iorders')
            : $actor->can('edit_inventory')), 403);

        $items = InventoryItem::forLaboratory($lab)->forConsumption($actor)->whereHas('unit')
            ->whereHas('category', fn (Builder $q) => $q->where('inventory_type', 'material'));
        $pattern = '%'.addcslashes(trim($search), '%_\\').'%';
        $names = (clone $items)->where(fn (Builder $q) => $q->whereLike('name', $pattern)
            ->orWhereLike('code', $pattern)->orWhereLike('internal_code', $pattern)->orWhereLike('barcode', $pattern))->select('id');
        if ($kind === 'order') {
            return InventoryOrderDetail::where('lab_id', $lab)->whereColumn('qty', '>', 'received_qty')
                ->whereIn('status', [InventoryOrderItemStatus::ORDERED, InventoryOrderItemStatus::PARTIALLY_RECEIVED])
                ->whereHas('order', fn (Builder $q) => $q->where('lab_id', $lab)
                    ->whereIn('status', [InventoryOrderTrackingStatus::ORDERED, InventoryOrderTrackingStatus::PARTIALLY_RECEIVED]))
                ->whereHas('warehouse', fn (Builder $q) => $q->where('lab_id', $lab))
                ->whereIn('item_id', $items->select('id'))
                ->when(filled($search), fn (Builder $q) => $q->where(fn (Builder $matches) => $matches
                    ->whereIn('item_id', $names)->orWhereHas('order', fn (Builder $orders) => $orders->whereLike('reference', $pattern)
                    ->orWhereRaw("CONCAT('#', seq) ILIKE ?", [$pattern]))))
                ->with(['item.unit', 'warehouse:id,name', 'order:id,reference,seq'])->latest('id')->limit(30)->get()
                ->map(fn (InventoryOrderDetail $line): array => [
                    'id' => $line->id, 'name' => $line->item->name, 'number' => $line->order->reference ?: '#'.$line->order->seq,
                    'warehouse' => $line->warehouse->name, 'unit' => $line->item->unit->code,
                    'quantity' => InventoryQuantity::subtract($line->qty, $line->received_qty),
                    'url' => route('vap-inventory.orders.show', ['order' => $line->order_id, 'material_line' => $line->id]),
                ]);
        }
        $stock = Inventory::forLaboratory($lab)->whereIn('item_id', $items->select('id'))
            ->whereHas('warehouse', fn (Builder $q) => $q->where('lab_id', $lab));
        if ($kind === 'loose') {
            return $stock->whereIn('item_id', $names)
                ->whereRaw('inventory.qty_available > (SELECT COALESCE(SUM(b.qty_remaining), 0) FROM i_inventory_batches b
                    WHERE b.lab_id = inventory.lab_id AND b.inventory_id = inventory.id)')
                ->with(['item.unit', 'warehouse:id,name', 'batches'])->latest('id')->limit(30)->get()
                ->map(fn (Inventory $position): array => [
                    'id' => $position->id, 'name' => $position->item->name, 'number' => $position->item->code,
                    'warehouse' => $position->warehouse->name, 'unit' => $position->item->unit->code,
                    'quantity' => InventoryAvailability::describe($position, $position->item)->loose_quantity,
                ]);
        }

        return InventoryBatch::where('lab_id', $lab)->whereIn('inventory_id', $stock->select('id'))
            ->where('is_reference_material', false)->where('release_state', '<>', 'withdrawn')->whereNull('root_batch_id')->whereNull('preparation_request_id')
            ->whereDate('received_date', '<=', today())->whereNull('opened_on')->where('qty_remaining', '>', 0)
            ->whereColumn('qty_remaining', 'qty_received')->whereDoesntHave('consumptions')
            ->whereRaw("COALESCE(quality_log->0->>'internal_number', 'false') <> 'true'")
            ->whereNotIn('id', InventoryItemTransfer::where('lab_id', $lab)->whereNotNull('batch_id')->select('batch_id'))
            ->whereNotIn('id', InventoryBatch::where('lab_id', $lab)->whereNotNull('root_batch_id')->select('root_batch_id'))
            ->when(preg_match('/^BATCH:(\d{1,18})$/i', trim($search), $match),
                fn (Builder $q) => $q->whereKey($match[1]),
                fn (Builder $q) => $q->where(fn (Builder $matches) => $matches->whereLike('batch_number', $pattern)
                    ->orWhereHas('inventory', fn (Builder $inventory) => $inventory->whereIn('item_id', $names))))
            ->with(['inventory.item.unit', 'inventory.warehouse:id,name'])->latest('id')->limit(30)->get()
            ->map(fn (InventoryBatch $lot): array => [
                'id' => $lot->id, 'name' => $lot->inventory->item->name, 'number' => $lot->batch_number,
                'warehouse' => $lot->inventory->warehouse->name, 'unit' => $lot->inventory->item->unit->code,
                'quantity' => $lot->qty_remaining, 'url' => route('vap-inventory.lots.show', ['batch' => $lot->id, 'identify_material' => 1]),
            ]);
    }
}
