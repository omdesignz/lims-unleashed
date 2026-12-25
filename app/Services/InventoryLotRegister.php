<?php

namespace App\Services;

use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventoryTransaction;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class InventoryLotRegister
{
    public function __construct(private readonly InventoryCatalogueRead $catalogue, private readonly SupplierQualification $qualification) {}

    /** @return Builder<InventoryBatch> */
    public function visible(int $lab, User $reader): Builder
    {
        abort_unless($reader->can('view_inventory') && $this->catalogue->allowedTypes($reader), 403);

        return InventoryBatch::where('i_inventory_batches.lab_id', $lab)
            ->whereIn('i_inventory_batches.inventory_id', $this->catalogue->stock($lab, $reader)->select('inventory.id'));
    }

    /** @return array<string,mixed> */
    public static function relations(): array
    {
        return [
            'inventory.item' => fn ($q) => $q->withTrashed()->with(['category:id,name,inventory_type', 'unit:id,code']),
            'inventory.warehouse' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
        ];
    }

    private const EXPIRY = 'LEAST(i_inventory_batches.expiry_date, product.reagent_expiry_date)';

    /** @param array<string,mixed> $filters
     * @return Builder<InventoryBatch> */
    public function filtered(int $lab, User $reader, array $filters): Builder
    {
        $query = $this->visible($lab, $reader)
            ->join('inventory as position', 'position.id', '=', 'i_inventory_batches.inventory_id')
            ->join('i_items as product', 'product.id', '=', 'position.item_id')
            ->when($filters['warehouse'] ?? null, fn (Builder $q, int $id) => $q->where('position.warehouse_id', $id))
            ->when($filters['category'] ?? null, fn (Builder $q, int $id) => $q->where('product.category_id', $id))
            ->when($filters['reagents'] ?? false, fn (Builder $q) => $q->whereIn('product.id', InventoryItem::forLaboratory($lab)->reagents()->select('id')))
            ->when($filters['item'] ?? null, fn (Builder $q, int $id) => $q->where('position.item_id', $id));
        $search = trim($filters['search'] ?? '');
        if (preg_match('/^BATCH:(\d{1,18})$/i', $search, $match)) {
            $query->whereKey($match[1]);
        } elseif ($search !== '') {
            $pattern = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->whereLike('batch_number', $pattern)
                ->orWhereLike('product.name', $pattern)->orWhereLike('product.code', $pattern)
                ->orWhereLike('product.internal_code', $pattern)->orWhereLike('product.barcode', $pattern)->orWhereLike('product.lot', $pattern)
                ->when($filters['materials'] ?? false, fn (Builder $search) => $search->orWhereExists(
                    ReferenceMaterialRegister::matchingVersions($pattern)->selectRaw('1')
                )));
        }

        return $query;
    }

    /** @param array<string,mixed> $filters
     * @return Builder<InventoryBatch> */
    public function matchingItems(int $lab, User $reader, array $filters): Builder
    {
        return $this->filtered($lab, $reader, $filters)->select('position.item_id');
    }

    /** @param array<string,mixed> $filters
     * @return array{active:int,held:int,expired:int,soon:int,undated:int}|null */
    public function monitor(int $lab, User $reader, array $filters = []): ?array
    {
        if (! $reader->can('view_inventory') || ! $this->catalogue->allowedTypes($reader)) {
            return null;
        }

        return $this->counts($this->filtered($lab, $reader, $filters));
    }

    /** @param array<string,mixed> $filters
     * @return Collection<int,array<string,mixed>> */
    public function attention(int $lab, User $reader, ?string $limit = null, array $filters = []): Collection
    {
        if (! $reader->can('view_inventory') || ! $this->catalogue->allowedTypes($reader)) {
            return collect();
        }
        $expiry = ReferenceMaterialRegister::MONITOR_EXPIRY;

        return ReferenceMaterialRegister::withDocument($this->filtered($lab, $reader, $filters))->where('qty_remaining', '>', 0)
            ->when($limit, fn (Builder $lots) => $lots->where(fn (Builder $q) => $q->where('release_state', 'held')->orWhereRaw("$expiry <= ?", [$limit])))
            ->withPreparationOrigin()->with([...self::relations(), 'materialCertificate:id,decision,expires_on'])
            ->orderByRaw("CASE WHEN $expiry < ? THEN 0 WHEN release_state = 'held' THEN 1 ELSE 2 END", [today()->toDateString()])
            ->orderByRaw("$expiry ASC NULLS LAST")->orderBy('i_inventory_batches.id')->limit($limit ? 30 : 5)
            ->get()->map(self::row(...));
    }

    /** @param Builder<InventoryBatch> $query
     * @return array{active:int,held:int,expired:int,soon:int,undated:int} */
    private function counts(Builder $query): array
    {
        $today = today()->toDateString();
        $soon = today()->addDays(30)->toDateString();
        $expiry = self::EXPIRY;

        return (array) (clone $query)->where('qty_remaining', '>', 0)->toBase()
            ->selectRaw("COUNT(*) AS active,
                COUNT(*) FILTER (WHERE release_state = 'held') AS held,
                COUNT(*) FILTER (WHERE $expiry < ?) AS expired,
                COUNT(*) FILTER (WHERE $expiry BETWEEN ? AND ?) AS soon,
                COUNT(*) FILTER (WHERE $expiry IS NULL) AS undated", [$today, $today, $soon])->first();
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed> */
    public function index(int $lab, User $reader, array $filters, bool $workspace = false): array
    {
        $today = today()->toDateString();
        $soon = today()->addDays(30)->toDateString();
        $expiry = self::EXPIRY;
        $query = $this->filtered($lab, $reader, $filters);
        if ($workspace) {
            $query->whereHas('inventory.item.category', fn (Builder $kind) => $kind->where('inventory_type', 'material'));
        }
        $origin = $filters['origin'] ?? null;
        if ($origin === 'opened') {
            $query->whereNotNull('opened_on');
        } elseif (in_array($origin, ['prepared', 'awaiting'], true)) {
            $query->whereIn(DB::raw('COALESCE(i_inventory_batches.root_batch_id, i_inventory_batches.id)'),
                InventoryBatch::where('lab_id', $lab)->whereNotNull('preparation_request_id')->select('id'));
            if ($origin === 'awaiting') {
                $query->where('release_state', 'held');
            }
        }
        $summary = $this->counts($query);
        $search = trim($filters['search'] ?? '');
        $filter = $filters['state'] ?? ($search !== '' ? 'all' : 'active');
        if ($filter !== 'all') {
            $query->where('qty_remaining', $filter === 'empty' ? '=' : '>', 0);
        }
        match ($filter) {
            'held' => $query->where('release_state', 'held'),
            'expired' => $query->whereRaw("$expiry < ?", [$today]),
            'soon' => $query->whereRaw("$expiry BETWEEN ? AND ?", [$today, $soon]),
            'undated' => $query->whereRaw("$expiry IS NULL"),
            default => null,
        };
        $lots = $query->withPreparationOrigin()->with(self::relations())
            ->orderByRaw("CASE WHEN release_state = 'held' THEN 0 ELSE 1 END")
            ->orderByRaw("$expiry ASC NULLS LAST")->orderByDesc('i_inventory_batches.id')
            ->paginate(25)->withQueryString()->through(self::row(...));

        return [
            'lots' => $lots, 'summary' => $summary, 'filters' => [...$filters, 'state' => $filter], 'today' => $today,
            'warehouses' => InventoryItemWarehouse::where('lab_id', $lab)->orderBy('name')->get(['id', 'name']),
            'canCount' => ! session()->has('impersonate') && $reader->can('edit_inventory'),
        ];
    }

    /** @return array<string,mixed> */
    public static function row(InventoryBatch $lot): array
    {
        $position = $lot->inventory;
        $item = $position->item;
        $expiry = InventoryAvailability::expiry($item, $lot);
        $archived = $item->trashed() || $position->warehouse->trashed();

        return [
            ...$lot->only('id', 'batch_number', 'qty_received', 'qty_remaining', 'release_state'),
            'received_date' => $lot->received_date?->toDateString(), 'expiry_date' => $lot->expiry_date?->toDateString(),
            ...($lot->is_reference_material && $lot->relationLoaded('materialCertificate') ? [
                'review' => $lot->materialCertificate?->decision, 'document_expiry' => $lot->materialCertificate?->expires_on?->toDateString(),
            ] : []),
            'material' => (bool) $lot->is_reference_material, 'material_released_on' => $lot->material_released_on?->toDateString(),
            'effective_expiry' => $expiry, 'archived' => $archived, 'root' => $lot->originId(),
            'opened_on' => $lot->opened_on?->toDateString(), 'sealed_expiry' => $lot->sealed_expiry_date?->toDateString(),
            'prepared' => (bool) ($lot->prepared_on ?? $lot->preparation_request_id),
            'prepared_on' => $lot->prepared_on ?? ($lot->preparation_request_id ? $lot->received_date?->toDateString() : null),
            'issue_block' => $archived ? 'Item ou armazém arquivado.' : InventoryAvailability::block($item, $position, $lot),
            'item' => [...$item->only('id', 'name', 'code', 'internal_code'), 'reagent' => $item->category?->inventory_type?->value === 'material' && $item->is_reagent, 'consumable' => $item->isConsumable(), 'unit' => $item->unit?->code],
            'warehouse' => $position->warehouse->only('id', 'name'),
        ];
    }

    /**
     * All warehouses descended from this receipt share a quality decision. Quantity withdrawals are local.
     *
     * @return array{lot:InventoryBatch,root:InventoryBatch,family:Collection,cases:Collection,order:?InventoryOrder,block:?string,revision:string}
     */
    public function context(int $lab, User $reader, int $id, bool $lock = false): array
    {
        $chosen = $this->visible($lab, $reader)->findOrFail($id);
        $family = InventoryBatch::fromReceipt($lab, $chosen->originId())->with(self::relations())
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())->orderBy('id')->get()->keyBy('id');
        $lot = $family->get($id);
        $root = $family->get($chosen->originId());
        abort_unless($root && $lot && $family->every(fn (InventoryBatch $part): bool => $part->inventory
            && $part->inventory->item_id === $lot->inventory->item_id && $part->order_detail_id === $root->order_detail_id), 409);
        $cases = $root->cases()->withTrashed()->where('v_non_conformities.lab_id', $lab)->orderBy('v_non_conformities.id')->get();
        $order = $root->order_detail_id ? InventoryOrder::withTrashed()->forLaboratory($lab)->findOrFail($root->orderDetail->order_id) : null;
        $block = null;
        if ($order?->supplier_id) {
            $supplier = InventoryItemSupplier::withTrashed()->whereKey($order->supplier_id)
                ->when($lock, fn (Builder $q) => $q->lockForUpdate())->firstOrFail();
            $order->setRelation('supplier', $supplier);
            $block = $this->qualification->cards($lab, [$supplier->id])[$supplier->id]['blocked']['supply'];
        }
        $revision = hash('sha256', json_encode([
            $lab, $id, $block, $order?->supplier_id, $lot->inventory->item->reagent_expiry_date?->toDateString(),
            ...($root->is_reference_material ? [$root->materialCertificate?->getRawOriginal()] : []),
            ...($root->control_required ? [RawMaterialControl::releaseBlock($root)] : []),
            $family->map(fn (InventoryBatch $part): array => [$part->getRawOriginal(), $part->inventory->qty_available, $part->inventory->status]),
            $cases->map(fn (VAPNonConformity $case): array => [$case->id, $case->workflow_revision, $case->status]),
        ], JSON_THROW_ON_ERROR));

        return compact('lot', 'root', 'family', 'cases', 'order', 'block', 'revision');
    }

    /** @return array<string,mixed> */
    public function detail(int $lab, User $reader, int $id): array
    {
        $context = $this->context($lab, $reader, $id);
        $lot = $context['lot'];
        $family = $context['family'];
        $order = $context['order'];
        $cases = $context['cases'];
        $supplier = $order?->supplier;
        $canOrder = $reader->can('view_iorders');
        $canSupplier = $reader->can('view_isuppliers');
        $writable = ! session()->has('impersonate');
        $row = self::row($lot);
        $row['prepared'] = (bool) $context['root']->preparation_request_id;
        $row['prepared_on'] = $row['prepared'] ? $context['root']->received_date->toDateString() : null;
        $balance = InventoryAvailability::describe($lot->inventory->load('batches'), $lot->inventory->item);
        $canIssue = $writable && ! $row['issue_block'] && ! $balance->issue_block && InventoryQuantity::compare($lot->qty_remaining, 0) > 0;
        $manage = $writable && ! $row['archived'] && $reader->can('edit_inventory');
        $activeCase = $cases->contains(fn (VAPNonConformity $case): bool => $case->status !== 'closed');
        $canReport = $manage && ! $activeCase && $reader->can('add_occurrences') && $reader->can('view_occurrences');
        $ids = $family->keys();
        $usages = ReagentConsumption::forLaboratory($lab)->whereIn('batch_id', $ids);
        $canReadLedger = $reader->can('view_itransactions');
        $movements = $canReadLedger ? InventoryTransaction::forLaboratory($lab)->where('batch_id', $id)->with(['type:id,name,code', 'user:id,name'])
            ->orderByDesc('id')->limit(30)->get()->map(fn (InventoryTransaction $entry): array => [
                'id' => $entry->id, 'name' => $entry->type?->name, 'reason' => $entry->reason, 'qty' => $entry->qty,
                'direction' => $entry->is_deduction ? 'out' : ($entry->is_addition ? 'in' : 'set'),
                'actor' => $entry->user?->name, 'date' => $entry->created_at?->toDateString(),
            ]) : [];
        $parts = $family->values()->map(self::row(...));
        $pending = InventoryItemTransfer::where('lab_id', $lab)->whereIn('batch_id', $ids)->whereNull('received_date')
            ->with('destination:id,name')->get()->map(fn (InventoryItemTransfer $entry): array => [
                'id' => $entry->id, 'quantity' => $entry->qty, 'destination' => $entry->destination?->name,
            ]);

        return [
            'lot' => $row, 'today' => today()->toDateString(), 'revision' => $context['revision'],
            'control' => RawMaterialControl::dossier($context['root'], $reader),
            'material' => ReferenceMaterialRegister::dossier($context, $reader),
            'provenance' => ReagentRegister::dossier($context['root'], $family, $reader),
            'receivedTransfer' => $lot->root_batch_id && $reader->can('view_itransfers')
                ? InventoryItemTransfer::where('lab_id', $lab)->where('destination_batch_id', $lot->id)->value('id') : null,
            'family' => $parts, 'transit' => $reader->can('view_itransfers') ? $pending : [],
            'hasTransit' => $pending->isNotEmpty(), 'movements' => $movements,
            'usage' => InventoryUsage::recent($usages, $reader, $lab),
            'history' => collect($lot->quality_log)->reverse()->values()->map(fn (array $entry): array => collect($entry)
                ->only(['action', 'state', 'actor', 'at', 'balance', 'expiry_date', 'reason', 'inspection', 'internal_number', 'quantity', 'evidence', 'opened_on', 'previous_expiry'])->all()),
            'activeCase' => $activeCase,
            'cases' => $reader->can('view_occurrences') ? $cases->map(fn (VAPNonConformity $case): array => [
                ...$case->only('id', 'nc_number', 'title', 'severity', 'status'), 'verified' => (bool) $case->verified_at,
            ]) : [],
            'order' => $order && $canOrder ? [...$order->only('id', 'reference'), 'archived' => $order->trashed()] : null,
            'supplier' => $supplier && $canSupplier ? [
                'id' => $supplier->id, 'name' => $supplier->name, 'assessment' => data_get($order->supplier_decision, 'assessment.reference'),
                'url' => SupplierConnections::url($supplier->id, data_get($order->supplier_decision, 'assessment.id')),
            ] : null,
            'supplierBlock' => $canSupplier ? $context['block'] : ($context['block'] ? 'A qualificação do fornecedor exige revisão.' : null),
            'permissions' => [
                'quality' => $canIssue && $row['material'] && ReagentQualityControl::canRecord($reader),
                'ledger' => $canReadLedger,
                'repeat' => $row['prepared'] && ! $row['archived'] && $lot->release_state === 'released'
                    && ! $context['root']->inventory->warehouse->trashed() && $context['root']->release_state === 'released' && ReagentRegister::canPrepare($reader),
                'prepare' => $canIssue && ($row['item']['reagent'] || $row['item']['consumable']) && ReagentRegister::canPrepare($reader),
                'identifyMaterial' => $manage && ReagentRegister::readable($reader) && ReferenceMaterialRegister::canIdentify($context),
                'open' => $manage && $canIssue && ($row['item']['reagent'] || $row['material']) && ! $lot->opened_on && (bool) $row['effective_expiry'],
                'manage' => $manage, 'report' => $canReport, 'supplier' => $canReport && $canOrder && $supplier && $canSupplier,
                'consume' => $canIssue && ($row['item']['reagent'] || $row['item']['consumable']) && $reader->can('add_reagent_consumption'),
                'transfer' => $canIssue && $reader->can('add_itransfers'),
                'replenish' => $writable && ! $row['archived'],
            ],
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    public function forCase(User $reader, VAPNonConformity $case): Collection
    {
        if (! $reader->can('view_inventory') || ! $this->catalogue->allowedTypes($reader)) {
            return collect();
        }
        $ids = DB::table('inventory_batch_cases')->where('lab_id', $case->lab_id)->where('non_conformity_id', $case->id)->pluck('batch_id');

        return $this->visible($case->lab_id, $reader)->where(fn (Builder $q) => $q->whereIn('id', $ids)->orWhereIn('root_batch_id', $ids))
            ->with(self::relations())->orderBy('id')->get()->map(self::row(...));
    }

    /** @return Collection<int,array<string,mixed>> */
    public function forOrder(InventoryOrder $order, User $reader): Collection
    {
        $canOpen = $reader->can('view_inventory') && $this->catalogue->allowedTypes($reader);
        $query = InventoryBatch::where('lab_id', $order->lab_id)->whereNull('root_batch_id')
            ->whereIn('order_detail_id', $order->items->modelKeys());
        $open = $canOpen ? $this->visible($order->lab_id, $reader)->whereIn('order_detail_id', $order->items->modelKeys())->pluck('id')->flip() : collect();

        return $query->with(['inventory.item' => fn ($q) => $q->withTrashed()->select('id', 'reagent_expiry_date')])
            ->orderByDesc('id')->get()->map(function (InventoryBatch $lot) use ($open): array {
                $expiry = $lot->inventory?->item ? InventoryAvailability::expiry($lot->inventory->item, $lot) : $lot->expiry_date?->toDateString();

                return [
                    ...$lot->only('id', 'batch_number', 'qty_received', 'release_state', 'order_detail_id', 'is_reference_material'),
                    'date' => $lot->received_date?->toDateString(), 'expiry' => $expiry,
                    'expired' => $expiry && $expiry < today()->toDateString(), 'can_open' => $open->has($lot->id),
                ];
            });
    }
}
