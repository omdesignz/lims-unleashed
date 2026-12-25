<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryOrder;
use App\Models\Product;
use App\Models\Profile;
use App\Models\RawMaterialPlan;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Connects a received stock lot with the internal samples that decide whether it may be used.
 * The decision on the samples applies to every part of the lot, in all warehouses.
 */
final class RawMaterialControl
{
    public const PENDING = 'Controlo interno do lote pendente.';

    public function __construct(private readonly SupplierQualification $qualification) {}

    public static function required(InventoryItem $item): bool
    {
        return RawMaterialPlan::where('lab_id', $item->lab_id)->where('inventory_item_id', $item->id)->where('active', true)->exists();
    }

    /**
     * Each department signs its own sample, so the plan is split by the department of its profiles.
     * Profiles that left the product's matrix are not analysed and leave the plan incomplete.
     *
     * @return array{complete:bool, departments:array<int, list<int>>}
     */
    public static function scope(RawMaterialPlan $plan): array
    {
        $profiles = $plan->product?->matrix?->profiles()->whereKey($plan->profile_ids)->with('type:id,department_id')->orderBy('profiles.id')->get()
            ->filter(fn (Profile $profile): bool => (bool) $profile->type?->department_id) ?? collect();

        return [
            'complete' => $plan->profile_ids !== [] && $profiles->count() === count($plan->profile_ids)
                && $plan->customer && $plan->warehouse && $plan->warehouse->customer_id === $plan->customer_id,
            'departments' => $profiles->groupBy(fn (Profile $profile): int => $profile->type->department_id)
                ->map(fn (Collection $group): array => $group->modelKeys())->all(),
        ];
    }

    public static function plan(InventoryBatch $root): ?RawMaterialPlan
    {
        return RawMaterialPlan::where('lab_id', $root->lab_id)->where('inventory_item_id', $root->inventory->item_id)
            ->with(['product.matrix', 'customer:id,name', 'warehouse:id,name,customer_id'])->first();
    }

    /** @return Collection<int, VAPSampleEntry> */
    public static function samples(InventoryBatch $root): Collection
    {
        return VAPSampleEntry::withTrashed()->where('lab_id', $root->lab_id)->where('inventory_batch_id', $root->id)
            ->with(['department:id,name', 'discards:id,sample_id,created_at'])->orderBy('id')->get();
    }

    /** Archived and cancelled samples no longer count, except when they had already rejected the lot. */
    private static function active(VAPSampleEntry $entry): bool
    {
        return ! $entry->trashed() && $entry->status !== 'CANCELADO';
    }

    /** Disposing of a sample after its release is routine and does not reopen the lot. */
    private static function accepted(VAPSampleEntry $entry): bool
    {
        if ($entry->retention_status === 'discarded' && $entry->qc_recheck_required_at) {
            return data_get($entry->client_submitted_info, 'qc_release.decision') === 'released'
                && $entry->discards->contains(fn ($discard): bool => $discard->created_at?->lte($entry->qc_recheck_required_at) ?? false);
        }

        return $entry->qualityControlDecision() === 'released';
    }

    /**
     * Departments whose control still needs a sample.
     *
     * @param  Collection<int, VAPSampleEntry>  $samples
     * @return array<int, list<int>>
     */
    public static function missing(?RawMaterialPlan $plan, Collection $samples): array
    {
        return $plan ? array_diff_key(self::scope($plan)['departments'],
            $samples->filter(self::active(...))->keyBy('department_id')->all()) : [];
    }

    /** @param Collection<int, VAPSampleEntry>|null $samples */
    public static function releaseBlock(InventoryBatch $root, ?Collection $samples = null): ?string
    {
        if (! $root->control_required) {
            return null;
        }
        $samples ??= self::samples($root);
        $name = fn (VAPSampleEntry $entry): string => $entry->code ?: '#'.$entry->id;
        $rejected = $samples->first(fn (VAPSampleEntry $entry): bool => data_get($entry->client_submitted_info, 'qc_release.decision') === 'rejected');
        if ($rejected) {
            return 'O controlo interno rejeitou este lote · '.$name($rejected).'.';
        }
        $active = $samples->filter(self::active(...));
        if ($active->isEmpty()) {
            return 'Registe as amostras de controlo antes de libertar este lote.';
        }
        $waiting = $active->reject(self::accepted(...));
        if ($waiting->isNotEmpty()) {
            return 'O lote aguarda a decisão do controlo interno · '.$waiting->map($name)->join(', ').'.';
        }

        // Only a cancelled sample can leave a department uncovered: a plan registers all its samples together.
        $replaced = $samples->reject(self::active(...))->pluck('department_id')->unique();

        return $replaced->isNotEmpty() && array_intersect_key(self::missing(self::plan($root), $samples), $replaced->flip()->all())
            ? 'Falta substituir a amostra de controlo cancelada.' : null;
    }

    /**
     * A signed release was withdrawn or is due for review: stop the use of the stock it covered.
     *
     * @param  list<int>  $roots
     */
    public static function suspend(int $lab, array $roots, ?User $actor = null): void
    {
        foreach (InventoryBatch::where('lab_id', $lab)->whereKey(array_unique($roots))->where('control_required', true)->orderBy('id')->get() as $root) {
            if ($block = self::releaseBlock($root)) {
                self::hold($root, $actor ?? auth('web')->user(), $block);
            }
        }
    }

    private static function hold(InventoryBatch $root, ?User $actor, string $reason): bool
    {
        $changed = false;
        foreach (InventoryBatch::fromReceipt($root->lab_id, $root->id)->orderBy('id')->lockForUpdate()->get() as $part) {
            if ($part->release_state === 'released') {
                $part->release_state = 'held';
                $part->recordDecision($actor, 'control', $reason, ['by_control' => true]);
                abort_unless($part->save(), 409);
                $changed = true;
            }
        }
        if ($changed) {
            ReagentTraceability::flagSource($root, $actor);
        }

        return $changed;
    }

    /**
     * Carry a decision on a sample over to its stock lot, inside the transaction that signs it.
     * A lot held for any other reason stays held until someone releases it in stock.
     *
     * @return string|null what happened to the stock, for the operator
     */
    public function apply(VAPSampleEntry $entry, User $actor): ?string
    {
        if (! $entry->inventory_batch_id) {
            return null;
        }
        $root = InventoryBatch::where('lab_id', $entry->lab_id)->with(['inventory.item', 'orderDetail'])->findOrFail($entry->inventory_batch_id);
        if ($block = self::releaseBlock($root)) {
            $held = self::hold($root, $actor, $block);
            if (! $held && data_get($entry->client_submitted_info, 'qc_release.decision') === 'rejected') {
                $root->refresh()->recordDecision($actor, 'control', $block, ['by_control' => (bool) data_get(last($root->quality_log ?? []), 'by_control')]);
                abort_unless($root->save(), 409);
            }

            return $held ? 'O lote no inventário ficou em quarentena.' : 'O lote no inventário mantém-se em quarentena.';
        }

        $parts = InventoryBatch::fromReceipt($root->lab_id, $root->id)->with('inventory.item')->orderBy('id')->lockForUpdate()->get();
        $held = $parts->where('release_state', 'held');
        if ($held->isEmpty()) {
            return null;
        }
        if ($root->preparation) {
            return 'O controlo está concluído. Falta verificar a preparação na ficha do lote.';
        }
        if ($held->contains(fn (InventoryBatch $part): bool => ! data_get(last($part->quality_log ?? []), 'by_control')) || $this->otherBlock($root, $held)) {
            return 'O controlo está concluído, mas o lote no inventário tem outra retenção. Liberte-o na ficha do lote.';
        }
        foreach ($held as $part) {
            $part->release_state = 'released';
            $part->recordDecision($actor, 'control', 'Libertado pelo controlo interno · '.($entry->code ?: '#'.$entry->id).'.', ['by_control' => true]);
            abort_unless($part->save(), 409);
        }

        return 'O lote no inventário foi libertado.';
    }

    /** @param Collection<int, InventoryBatch> $held */
    private function otherBlock(InventoryBatch $root, Collection $held): bool
    {
        if ($root->cases()->withTrashed()->where('status', '<>', 'closed')->exists() || $root->is_reference_material || $root->preparation) {
            return true;
        }
        if ($held->contains(function (InventoryBatch $part): bool {
            $expiry = InventoryAvailability::expiry($part->inventory->item, $part);

            return $expiry ? $expiry < today()->toDateString() : $part->inventory->item->is_reagent;
        })) {
            return true;
        }
        $supplier = self::order($root)?->supplier_id;

        return $supplier && $this->qualification->cards($root->lab_id, [$supplier])[$supplier]['blocked']['supply'];
    }

    public static function order(InventoryBatch $root): ?InventoryOrder
    {
        return $root->order_detail_id
            ? InventoryOrder::withTrashed()->forLaboratory($root->lab_id)->with('supplier')->find($root->orderDetail->order_id) : null;
    }

    /** Lots waiting in quarantine for their first sample, oldest first.
     * @return Builder<InventoryBatch> */
    public static function awaiting(int $lab): Builder
    {
        return InventoryBatch::where('lab_id', $lab)->whereNull('root_batch_id')->where('control_required', true)->where('release_state', 'held')
            ->whereNotExists(VAPSampleEntry::query()->select('id')->whereColumn('inventory_batch_id', 'i_inventory_batches.id')
                ->whereColumn('sample_entries.lab_id', 'i_inventory_batches.lab_id')
                ->where(fn (Builder $q) => $q->whereNull('status')->orWhere('status', '<>', 'CANCELADO'))->toBase())
            ->with(['inventory.item' => fn ($q) => $q->withTrashed()->with('unit:id,code')])->orderBy('received_date')->orderBy('id');
    }

    /** @return array{total:int, lots:list<array<string, mixed>>} */
    public static function waiting(int $lab, User $reader): array
    {
        $query = self::awaiting($lab)->where('qty_remaining', '>', 0);

        return [
            'total' => (clone $query)->count(),
            'lots' => $query->limit(10)->get()->map(fn (InventoryBatch $lot): array => [
                'id' => $lot->id, 'number' => $lot->batch_number, 'item' => $lot->inventory->item->name,
                'received_date' => $lot->received_date?->toDateString(), 'quantity' => $lot->qty_remaining,
                'unit' => $lot->inventory->item->unit?->code,
                'url' => $reader->can('view_inventory') ? route('vap-inventory.lots.show', $lot->id) : null,
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null The stock behind a sample, for whoever decides on it. */
    public static function stock(VAPSampleEntry $entry, User $reader): ?array
    {
        $root = $entry->inventory_batch_id ? InventoryBatch::where('lab_id', $entry->lab_id)
            ->with(['inventory.item' => fn ($q) => $q->withTrashed()->with('unit:id,code')])->find($entry->inventory_batch_id) : null;
        if (! $root) {
            return null;
        }

        return [
            'id' => $root->id, 'number' => $root->batch_number, 'item' => $root->inventory->item->name,
            'state' => $root->release_state, 'unit' => $root->inventory->item->unit?->code,
            'quantity' => (string) InventoryBatch::fromReceipt($root->lab_id, $root->id)->sum('qty_remaining'),
            'url' => $reader->can('view_inventory') ? route('vap-inventory.lots.show', $root->id) : null,
            'others' => self::samples($root)->reject(fn (VAPSampleEntry $other): bool => $other->id === $entry->id || $other->trashed())
                ->map(fn (VAPSampleEntry $other): array => [
                    'id' => $other->id, 'code' => $other->code ?: '#'.$other->id, 'department' => $other->department?->name,
                    'status' => $other->status, 'retention_status' => $other->retention_status,
                    'decision' => self::accepted($other) ? 'released' : ($other->qualityControlDecision() ?: 'pending'),
                ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function panel(InventoryItem $item, User $reader): array
    {
        $plan = RawMaterialPlan::where('lab_id', $item->lab_id)->where('inventory_item_id', $item->id)
            ->with(['product.matrix', 'customer:id,name', 'warehouse:id,name,customer_id', 'author:id,name'])->first();

        return [
            'editable' => ! session()->has('impersonate') && ! $item->trashed() && $reader->can('edit_iitems'),
            'plan' => $plan ? [
                ...$plan->only(['active', 'product_id', 'customer_id', 'warehouse_id', 'profile_ids', 'material_category', 'sampling_notes']),
                'complete' => self::scope($plan)['complete'],
                'product' => $plan->product?->name, 'customer' => $plan->customer?->name, 'warehouse' => $plan->warehouse?->name,
                'profiles' => Profile::whereKey($plan->profile_ids)->with('type.department:id,name')->orderBy('name')->get()
                    ->map(fn (Profile $profile): array => ['id' => $profile->id, 'name' => $profile->name, 'department' => $profile->type?->department?->name])->all(),
                'author' => $plan->author?->name, 'updated_at' => $plan->updated_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** @return array<string, mixed> Choices for the plan, with the place used by the last internal sample. */
    public static function options(int $lab, User $reader): array
    {
        abort_unless($reader->can('view_samples') && $reader->can('edit_iitems'), 403);
        $latest = VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()->latest('id')->first(['customer_id', 'warehouse_id']);

        return [
            'products' => Product::with(['matrix:id,description', 'matrix.profiles' => fn ($q) => $q->with('type.department:id,name')->withCount('activeParameters')->orderBy('name')])
                ->whereNotNull('matrix_id')->orderBy('name')->get(['id', 'name', 'matrix_id'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id, 'name' => $product->name, 'matrix' => $product->matrix?->description,
                    'profiles' => $product->matrix?->profiles
                        ->filter(fn (Profile $profile): bool => $profile->type?->department && $profile->active_parameters_count > 0)
                        ->map(fn (Profile $profile): array => [
                            'id' => $profile->id, 'name' => $profile->name, 'department' => $profile->type->department->name, 'parameters' => $profile->active_parameters_count,
                        ])->values()->all() ?? [],
                ])->filter(fn (array $product): bool => $product['profiles'] !== [])->values()->all(),
            'customers' => Customer::orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::orderBy('name')->get(['id', 'name', 'customer_id'])->map->only(['id', 'name', 'customer_id']),
            'default' => ['customer_id' => $latest?->customer_id, 'warehouse_id' => $latest?->warehouse_id],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function dossier(InventoryBatch $root, User $reader): ?array
    {
        if (! $root->control_required) {
            return null;
        }
        $samples = self::samples($root);
        $plan = self::plan($root);
        $missing = self::missing($plan, $samples);
        $readable = $reader->can('view_samples');

        return [
            'block' => self::releaseBlock($root, $samples),
            'samples' => $samples->map(fn (VAPSampleEntry $entry): array => [
                'id' => $entry->id, 'code' => $entry->code ?: '#'.$entry->id, 'department' => $entry->department?->name,
                'status' => $entry->trashed() ? 'CANCELADO' : $entry->status, 'retention_status' => $entry->retention_status,
                'decision' => self::accepted($entry) ? 'released' : ($entry->qualityControlDecision() ?: 'pending'),
                'url' => $readable && ! $entry->trashed() ? route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry->id]) : null,
            ])->values()->all(),
            'missing' => count($missing),
            'plan_ready' => $plan && self::scope($plan)['complete'],
            'notes' => $plan?->sampling_notes,
            'can_register' => $missing !== [] && $root->release_state === 'held' && InventoryQuantity::compare($root->qty_remaining, 0) > 0
                && ! session()->has('impersonate') && $reader->can('add_samples'),
        ];
    }
}
