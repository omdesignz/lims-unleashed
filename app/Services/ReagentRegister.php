<?php

namespace App\Services;

use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ReagentRegister
{
    public function __construct(private readonly InventoryLotRegister $lots) {}

    public static function readable(User $user): bool
    {
        return $user->can('view_inventory') && $user->can('view_iitems');
    }

    public static function canPrepare(User $user): bool
    {
        return self::readable($user) && $user->can('edit_inventory') && $user->can('add_reagent_consumption')
            && ! session()->has('impersonate');
    }

    /** @return Builder<InventoryItem> */
    public function products(int $lab): Builder
    {
        return InventoryItem::forLaboratory($lab)->reagents()
            ->whereHas('category', fn (Builder $categories) => $categories->where('inventory_type', 'material'))
            ->whereHas('unit')->with('unit:id,code');
    }

    /** @return array<string,mixed> */
    public function form(int $lab, User $actor, ?int $item, ?int $source, ?int $repeat = null): array
    {
        abort_unless(self::canPrepare($actor), 403);
        $items = $this->products($lab)->orderBy('name')->get(['id', 'name', 'code', 'internal_code', 'unit_id', 'reagent_expiry_date'])
            ->map(fn (InventoryItem $product): array => [
                ...$product->only('id', 'name', 'code', 'internal_code'), 'unit' => $product->unit->code,
                'expiry' => $product->reagent_expiry_date?->toDateString(),
            ]);
        $template = null;
        if ($repeat) {
            $previous = $this->sources($lab, $actor)->whereNotNull('preparation_request_id')
                ->where('release_state', 'released')->findOrFail($repeat);
            $item = $previous->inventory->item_id;
            $template = [
                'id' => $previous->id, 'number' => $previous->batch_number,
                'warehouse' => $previous->inventory->warehouse_id,
                'reference' => $previous->preparation['reference'], 'storage' => $previous->preparation['storage'],
            ];
        }
        abort_if($item && ! $items->contains('id', $item), 404);
        $initial = $source ? $this->sources($lab, $actor)->findOrFail($source) : null;

        return [
            'items' => $items, 'previousPreparation' => $template, 'initialItem' => $item, 'initialLot' => $initial ? $this->source($initial) : null,
            'warehouses' => InventoryItemWarehouse::where('lab_id', $lab)->orderBy('name')->get(['id', 'name']),
            'equipment' => InventoryUsage::equipment($lab, $actor), 'canReference' => $actor->can('view_calibrations'),
            'lab' => $lab, 'requestId' => (string) Str::uuid(), 'today' => today()->toDateString(), 'operator' => $actor->name,
        ];
    }

    /** @return Builder<InventoryBatch> */
    public function sources(int $lab, User $actor, bool $quality = false): Builder
    {
        abort_unless($quality ? ReagentQualityControl::canRecord($actor) : self::canPrepare($actor), 403);
        $items = InventoryItem::forLaboratory($lab)->whereHas('category', fn (Builder $categories) => $categories->where('inventory_type', 'material'))
            ->whereHas('unit');
        $items->forConsumption($actor);

        return $this->lots->visible($lab, $actor)
            ->when($quality, fn (Builder $lots) => $lots->where(fn (Builder $q) => $q->where('is_reference_material', true)
                ->orWhereHas('inventory.item', fn (Builder $items) => $items->reagents())))
            ->whereHas('inventory', fn (Builder $stock) => $stock->forLaboratory($lab)
                ->whereIn('item_id', $items->select('id'))
                ->whereHas('warehouse', fn (Builder $warehouses) => $warehouses->where('lab_id', $lab)))
            ->with(['materialCertificate', 'inventory.item.unit:id,code', 'inventory.item.category:id,name,inventory_type', 'inventory.warehouse:id,name']);
    }

    public static function unavailable(InventoryBatch $batch, ?string $date = null): ?string
    {
        $position = $batch->inventory;
        $item = $position->item;

        return match (true) {
            InventoryQuantity::compare($batch->qty_remaining, 0) <= 0 => 'Lote sem saldo.',
            $item->is_reagent && ! InventoryAvailability::expiry($item, $batch) => 'Confirme a validade do lote.',
            default => InventoryAvailability::block($item, $position, $batch, $date),
        };
    }

    /** @return array<string,mixed> */
    private function source(InventoryBatch $batch): array
    {
        $item = $batch->inventory->item;

        return [
            'id' => $batch->id, 'number' => $batch->batch_number,
            'material' => $batch->is_reference_material, 'certificate' => $batch->materialCertificate?->identity(),
            'released' => $batch->material_released_on?->toDateString(),
            'item' => $item->name, 'unit' => $item->unit->code, 'warehouse' => $batch->inventory->warehouse->name,
            'expiry' => InventoryAvailability::expiry($item, $batch), 'received' => $batch->received_date?->toDateString(),
            'quantity' => $batch->qty_remaining, 'blocked' => self::unavailable($batch),
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    public function search(int $lab, User $actor, string $search, bool $quality): Collection
    {
        $query = $this->sources($lab, $actor, $quality)
            ->join('inventory as position', 'position.id', '=', 'i_inventory_batches.inventory_id')
            ->join('i_items as product', 'product.id', '=', 'position.item_id')
            ->select('i_inventory_batches.*');
        $search = trim($search);
        if (preg_match('/^BATCH:(\d{1,18})$/i', $search, $matches)) {
            $query->whereKey($matches[1]);
        } else {
            $pattern = '%'.addcslashes($search, '%_\\').'%';
            $query->where('qty_remaining', '>', 0)
                ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $matches) => $matches
                    ->whereLike('batch_number', $pattern)->orWhereLike('product.name', $pattern)
                    ->orWhereLike('product.code', $pattern)->orWhereLike('product.internal_code', $pattern)
                    ->orWhereHas('materialCertificate', fn (Builder $query) => $query->where('lab_id', $lab)->whereLike('number', $pattern))))
                ->orderByRaw("CASE WHEN release_state <> 'released' OR LEAST(expiry_date, product.reagent_expiry_date) < ? THEN 1 ELSE 0 END", [today()->toDateString()])
                ->orderByRaw('LEAST(expiry_date, product.reagent_expiry_date) ASC NULLS LAST');
        }

        return $query->orderBy('i_inventory_batches.id')->limit(30)->get()->map($this->source(...));
    }

    /**
     * @param  Collection<int,InventoryBatch>  $family
     * @return array<string,mixed>|null
     */
    public static function dossier(InventoryBatch $root, Collection $family, User $reader): ?array
    {
        if (! self::readable($reader)) {
            return null;
        }
        $lab = $root->lab_id;
        $details = $root->preparation;
        $equipment = ! empty($details['equipment_id']) && $reader->can('view_iequipments')
            ? InventoryItem::withTrashed()->forLaboratory($lab)->equipment()->find($details['equipment_id'], ['id', 'name', 'internal_code', 'deleted_at']) : null;
        $inputs = $details ? $root->inputs()->forLaboratory($lab)->with('materialCertificate')->orderBy('id')->get()->keyBy('batch_id') : collect();
        $usages = ReagentConsumption::forLaboratory($lab)->whereIn('batch_id', $family->keys())->unreversed();
        $outputs = ReagentTraceability::cards($lab, (clone $usages)->whereNotNull('preparation_batch_id')
            ->pluck('preparation_batch_id')->unique()->all());
        $entries = $reader->can('view_samples') ? VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()
            ->whereIn('id', (clone $usages)->whereNotNull('sample_entry_id')->select('sample_entry_id'))
            ->get(['id', 'name', 'code', 'qc_recheck_required_at'])->map(fn (VAPSampleEntry $entry): array => [
                ...$entry->only('id', 'name', 'code'), 'review' => (bool) $entry->qc_recheck_required_at,
                'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry->id]),
            ]) : collect();
        if (! $details && ! $root->inventory->item->is_reagent && $outputs->isEmpty() && $entries->isEmpty()) {
            return null;
        }

        $block = $details ? ReagentTraceability::releaseBlock($root, $reader) : null;

        return [
            'prepared' => (bool) $details, 'date' => $root->received_date?->toDateString(), 'operator' => $details['operator'] ?? null,
            'reference' => $details['reference'] ?? null, 'storage' => $details['storage'] ?? null, 'notes' => $details['notes'] ?? null,
            'quantity' => $root->qty_received, 'unit' => $details['unit'] ?? null,
            'equipment' => $equipment ? [...$equipment->only('name', 'internal_code'),
                'url' => $equipment->trashed() ? null : route('vap-inventory.items.show', $equipment)] : null,
            'inputs' => collect($details['sources'] ?? [])->filter(fn (array $source): bool => $inputs->has($source['id']))
                ->map(fn (array $source): array => [...$source, 'quantity' => $inputs[$source['id']]->quantity_used,
                    'consumption' => $inputs[$source['id']]->id, 'certificate' => $inputs[$source['id']]->materialCertificate?->identity($source['id'])])->values(),
            'outputs' => $outputs, 'controls' => $entries,
            'certificates' => $details && $reader->can('view_calibrations') ? ReagentTraceability::certificates($root) : [],
            'incidents' => $details && $reader->can('view_calibrations') ? ReagentTraceability::incidents($root) : [],
            'releaseBlock' => $block,
            'pendingSources' => $block ? ReagentTraceability::pendingSources($lab, [$root->id], $reader) : [],
        ];
    }
}
