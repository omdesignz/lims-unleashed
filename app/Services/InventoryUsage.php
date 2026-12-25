<?php

namespace App\Services;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Support\EquipmentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class InventoryUsage
{
    /** @return Collection<int,array<string,mixed>> */
    public static function equipment(int $lab, User $actor): Collection
    {
        if (! $actor->can('view_iequipments') || ! $actor->can('add_reagent_consumption')) {
            return collect();
        }

        return InventoryItem::forLaboratory($lab)->equipment()->with(EquipmentStatus::SUMMARY)
            ->orderBy('name')->get()->map(function (InventoryItem $item): array {
                $status = EquipmentStatus::summary($item);

                return [...$item->only('id', 'name', 'internal_code', 'code'), 'ready' => $status['ready'], 'status' => $status['label']];
            });
    }

    /** Recheck readiness under the lab lock and after stock writes. */
    public static function checkEquipment(int $lab, int $user, int $id, int $materialId): string
    {
        app(LaboratoryWorkflowMutationAccess::class)->operator($user, $lab, 'view_iequipments');
        $item = InventoryItem::forLaboratory($lab)->equipment()->where('id', '!=', $materialId)->lockForUpdate()->find($id);
        if (! $item) {
            throw ValidationException::withMessages(['equipment_id' => 'Escolha um equipamento activo deste laboratório.']);
        }
        $control = EquipmentControl::where('inventory_item_id', $id)->lockForUpdate()->first();
        $item->setRelation('equipmentControl', $control);
        $status = EquipmentStatus::summary($item);
        if (! $status['ready']) {
            throw ValidationException::withMessages(['equipment_id' => 'O equipamento não está disponível. '.$status['label'].'.']);
        }

        return EquipmentStatus::revision($item, $control);
    }

    /** @param Builder<ReagentConsumption> $query
     * @return array{count:int,rows:Collection<int,array<string,mixed>>}|null */
    public static function recent(Builder $query, User $reader, int $lab): ?array
    {
        if (! $reader->can('view_inventory') || ! $reader->can('view_iitems')) {
            return null;
        }
        $query->forLaboratory($lab)->whereHas('item', fn (Builder $items) => $items->withTrashed()->whereHas('category',
            fn (Builder $category) => $category->withTrashed()->where('inventory_type', 'material')))->unreversed();
        $count = (clone $query)->count();
        $showEquipment = $reader->can('view_iequipments');
        $rows = $query->with(['materialCertificate:id,number,version,decision', 'batch:id,batch_number', 'equipment:id,name,internal_code', 'item' => fn ($item) => $item->withTrashed()->with('unit:id,code')])
            ->latest('date')->latest('id')->limit(12)->get()
            ->map(fn (ReagentConsumption $entry): array => [
                'id' => $entry->id, 'name' => $entry->reagent_name, 'date' => $entry->date->toDateString(),
                'quantity' => $entry->quantity_used, 'unit' => $entry->item?->unit?->code,
                'batch_id' => $entry->batch_id, 'batch' => $entry->batch?->batch_number,
                ...($entry->materialCertificate ? [
                    'certificate' => $entry->materialCertificate->only('number', 'version', 'decision'),
                    'expiry_at_use' => $entry->expiry_at_use, 'operator' => $entry->used_by,
                ] : []),
                'equipment' => $showEquipment ? $entry->equipment?->only('id', 'name', 'internal_code') : null,
            ]);

        return compact('count', 'rows');
    }
}
