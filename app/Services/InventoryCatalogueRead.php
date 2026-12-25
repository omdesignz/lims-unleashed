<?php

namespace App\Services;

use App\Enums\InventoryCategoryType;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Support\EquipmentStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class InventoryCatalogueRead
{
    /** What in the catalogue needs somebody to act. */
    public const ATTENTION = ['reorder', 'out', 'expiring', 'expired', 'calibration'];

    public const EQUIPMENT_ATTENTION = ['verification', 'review', 'service', 'retired'];

    public const EXPIRY_NOTICE_DAYS = 60;

    public const CALIBRATION_NOTICE_DAYS = 30;

    public function __construct(private readonly InventoryCatalogueAccess $access) {}

    /** @return list<string> */
    public function allowedTypes(?User $user, string $ability = 'view'): array
    {
        $types = $this->access->allowedTypes($user, 'view');

        return $ability === 'view' ? $types : array_values(array_intersect($types, $this->access->allowedTypes($user, $ability)));
    }

    /** @param Builder<InventoryItem> $query @return Builder<InventoryItem> */
    public function constrainItems(Builder $query, int $labId, ?User $user, string $ability = 'view'): Builder
    {
        return $query->where($query->qualifyColumn('lab_id'), $labId)
            ->whereHas('category', fn (Builder $categories): Builder => $categories->withTrashed()
                ->whereIn('inventory_type', $this->allowedTypes($user, $ability)));
    }

    /** @return Builder<InventoryItem> */
    public function items(int $labId, ?User $user, string $ability = 'view'): Builder
    {
        return $this->constrainItems(InventoryItem::query(), $labId, $user, $ability);
    }

    /**
     * @param  Builder<InventoryItem>  $items
     * @param  array<string,mixed>  $filters
     * @return Builder<InventoryItem>
     */
    public function filterItems(Builder $items, int $labId, array $filters, bool $maintenance, ?int $actorId): Builder
    {
        $localStock = fn (Builder $query) => $query->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('lab_id', $labId));
        $focus = $filters['equipment_filter'] ?? null;
        if ($focus) {
            $items->equipment();
            match ($focus) {
                'mine' => $items->whereHas('equipmentControl', fn (Builder $q) => $q->where('owner_id', $actorId ?? 0)),
                'unassigned' => $items->whereDoesntHave('equipmentControl', fn (Builder $q) => $q->whereNotNull('owner_id')),
                'critical' => $items->whereHas('equipmentControl', fn (Builder $q) => $q->where('critical', true)),
                'impact' => $items->whereHas('equipmentControl', fn (Builder $q) => $q->where('impact_required', true)),
            };
        }
        $items
            ->when($filters['attention'] ?? null, fn (Builder $query, string $kind): Builder => $this->needing($query, $labId, $kind))
            ->when($maintenance, fn (Builder $q) => $q->withMin(['maintenance_tasks as next_service_date' => fn (Builder $task) => $task->where('is_executed', false)], 'due_date'))
            ->when(filled($filters['search'] ?? null), function (Builder $query) use ($filters, $localStock): void {
                $search = trim($filters['search']);
                $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(function (Builder $query) use ($pattern, $search, $localStock, $filters): void {
                    $query->whereHas('inventory', fn (Builder $stock) => $localStock($stock)
                        ->when($filters['warehouse_id'] ?? null, fn (Builder $q, int $id) => $q->where('warehouse_id', $id))
                        ->whereHas('batches', fn (Builder $lot) => preg_match('/^BATCH:(\d{1,18})$/i', $search, $match)
                            ? $lot->whereKey($match[1])
                            : $lot->whereLike('batch_number', $pattern)));
                    foreach (['name', 'code', 'internal_code', 'barcode', 'serial_number', 'model', 'brand', 'lot', 'location'] as $column) {
                        $query->orWhereLike($column, $pattern);
                    }
                });
            })
            ->when($filters['warehouse_id'] ?? null, fn (Builder $query, $warehouse): Builder => $query
                ->whereHas('inventory', fn ($stock) => $localStock($stock)->where('warehouse_id', $warehouse)));
        foreach (['category_id', 'type_id', 'status_id', 'supplier_id'] as $column) {
            $items->when($filters[$column] ?? null, fn (Builder $query, $value): Builder => $query->where($column, $value));
        }

        return $items;
    }

    /**
     * Narrows the catalogue to the items that need one kind of action. Equipment is
     * kept by its calibration, so stock limits only speak for materials.
     *
     * @param  Builder<InventoryItem>  $query
     * @return Builder<InventoryItem>
     */
    public function needing(Builder $query, int $labId, string $attention): Builder
    {
        $positions = fn (Builder $stock): Builder => $stock->whereHas('warehouse', fn (Builder $warehouse): Builder => $warehouse->where('lab_id', $labId));
        $materials = fn (Builder $query): Builder => $query->whereHas('category', fn (Builder $category): Builder => $category->withTrashed()
            ->where('inventory_type', InventoryCategoryType::MATERIAL->value));
        $today = today()->toDateString();
        $expires = fn (Builder $query, string $operator, string $date): Builder => $query->where(fn (Builder $query): Builder => $query
            ->where(fn (Builder $query): Builder => $query->reagents()->whereDate('reagent_expiry_date', $operator, $date)
                ->when($operator === '<=', fn (Builder $query): Builder => $query->whereDate('reagent_expiry_date', '>=', $today)))
            ->orWhereHas('inventory', fn (Builder $stock): Builder => $positions($stock)->whereHas('batches', fn (Builder $batch): Builder => $batch
                ->where('qty_remaining', '>', 0)->whereRaw("LEAST(expiry_date, i_items.reagent_expiry_date) $operator ?", [$date])
                ->when($operator === '<=', fn (Builder $batch): Builder => $batch->whereRaw('LEAST(expiry_date, i_items.reagent_expiry_date) >= ?', [$today])))));

        return match ($attention) {
            'reorder' => $materials($query)->whereHas('inventory', fn (Builder $stock): Builder => $positions($stock)
                ->where('reorder_point', '>', 0)->whereRaw(InventoryAvailability::usableSql().' <= inventory.reorder_point')),
            'out' => $materials($query)->whereDoesntHave('inventory', fn (Builder $stock): Builder => $positions($stock)->where('qty_available', '>', 0)),
            'expiring' => $expires($query, '<=', today()->addDays(self::EXPIRY_NOTICE_DAYS)->toDateString()),
            'expired' => $expires($query, '<', $today),
            'verification' => $query->equipment()->whereHas('equipmentControl', fn (Builder $q) => $q
                ->whereIn('state', ['commissioning', 'verification'])
                ->orWhere(fn (Builder $due) => $due->whereIn('state', ['available', 'review'])
                    ->where('verification_due_on', '<=', today()->addDays(30)))),
            'review' => $query->equipment()->whereHas('equipmentControl', fn (Builder $q) => $q->where('state', 'review')),
            'maintenance' => $query->equipment()->whereDoesntHave('equipmentControl', fn (Builder $q) => $q->where('state', 'retired'))
                ->whereHas('maintenance_tasks', fn (Builder $task) => $task->where('is_executed', false)->where('due_date', '<=', today()->addDays(30))),
            'service' => $query->equipment()->whereHas('equipmentControl', fn (Builder $q) => $q->whereIn('state', ['held', 'maintenance', 'calibrating'])),
            'retired' => $query->equipment()->whereHas('equipmentControl', fn (Builder $q) => $q->where('state', 'retired')),
            'calibration' => $query->whereDoesntHave('equipmentControl', fn (Builder $q) => $q->where('state', 'retired'))->where(fn (Builder $query): Builder => $query
                ->whereDate('next_calibration_date', '<=', today()->addDays(self::CALIBRATION_NOTICE_DAYS)->toDateString())
                ->orWhereDate('metrology_review_due_at', '<=', today()->addDays(self::CALIBRATION_NOTICE_DAYS)->toDateString())
                ->orWhereHas('equipmentControl', EquipmentStatus::awaitingCalibration(...))),
        };
    }

    /** @return Builder<Inventory> */
    public function stock(int $labId, ?User $user, string $ability = 'view'): Builder
    {
        return $this->positions(Inventory::forLaboratory($labId), $labId, $user, $ability);
    }

    /** @return Builder<InventoryTransaction> */
    public function transactions(int $labId, ?User $user, string $ability = 'view'): Builder
    {
        return $this->positions(InventoryTransaction::forLaboratory($labId), $labId, $user, $ability);
    }

    /** @return Builder<ReagentConsumption> */
    public function consumptions(int $labId, ?User $user, string $ability = 'view'): Builder
    {
        return $this->positions(ReagentConsumption::forLaboratory($labId), $labId, $user, $ability, true);
    }

    /** @template T of \Illuminate\Database\Eloquent\Model @param Builder<T> $query @param array<string,mixed> $filters @return Builder<T> */
    public function filter(Builder $query, array $filters, string $kind): Builder
    {
        $materials = $kind === 'consumption' && request()->user() && ReagentRegister::readable(request()->user());
        $canReadLots = $kind !== 'stock' && request()->user()?->can('view_inventory');
        if ($kind !== 'stock') {
            $query->when($filters['batch_id'] ?? null, fn (Builder $q, int $id) => $q->where($q->qualifyColumn('batch_id'), $id))
                ->when($filters['origin_id'] ?? null, fn (Builder $q, int $id) => $q->whereHas('batch',
                    fn (Builder $lots) => $lots->where(fn (Builder $related) => $related->whereKey($id)->orWhere('root_batch_id', $id))));
            $date = $query->qualifyColumn($kind === 'consumption' ? 'date' : 'created_at');
            $query->when($filters['date_from'] ?? null, fn (Builder $query, string $value): Builder => $query->whereDate($date, '>=', $value))
                ->when($filters['date_to'] ?? null, fn (Builder $query, string $value): Builder => $query->whereDate($date, '<=', $value));
        }
        foreach (['item_id' => $kind === 'consumption' ? 'reagent_id' : 'item_id', 'warehouse_id' => 'warehouse_id'] as $filter => $column) {
            $query->when($filters[$filter] ?? null, fn (Builder $query, $value): Builder => $query->where($query->qualifyColumn($column), $value));
        }
        if ($kind === 'transaction') {
            $query->when($filters['type_id'] ?? null, fn (Builder $query, $value): Builder => $query->where($query->qualifyColumn('type_id'), $value));
        }
        if ($kind === 'consumption') {
            $query->when($filters['equipment_id'] ?? null, fn (Builder $q, int $id) => $q->where($q->qualifyColumn('equipment_id'), $id));
            $query->when($filters['user_id'] ?? null, fn (Builder $query, $value): Builder => $query->where($query->qualifyColumn('user_id'), $value));
        }
        $query->when($filters['category_id'] ?? null, fn (Builder $query, $value): Builder => $query->whereHas('item',
            fn (Builder $items): Builder => $items->withTrashed()->where('category_id', $value)));

        return $query->when($filters['search'] ?? null, function (Builder $query, string $search) use ($kind, $canReadLots, $materials): void {
            if ($materials && preg_match('/^MR-([1-9]\d{0,17})-V([1-9]\d{0,8})$/i', trim($search), $version)) {
                $query->whereHas('materialCertificate', fn (Builder $q) => $q->where('batch_id', $version[1])->where('version', $version[2]));

                return;
            }
            if ($canReadLots && preg_match('/^BATCH:(\d{1,18})$/i', trim($search), $match)) {
                $query->where($query->qualifyColumn('batch_id'), $match[1]);

                return;
            }
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search)).'%';
            $query->where(function (Builder $query) use ($kind, $pattern, $canReadLots, $materials): void {
                if ($kind === 'consumption') {
                    $query->whereLike('reagent_name', $pattern)->orWhereLike('used_by', $pattern)->orWhereLike('remarks', $pattern);
                    if ($materials) {
                        $query->orWhereHas('materialCertificate', fn (Builder $q) => $q->whereLike('number', $pattern)->orWhereLike('producer', $pattern));
                    }
                } else {
                    $query->whereHas('item', fn (Builder $items): Builder => $items->withTrashed()
                        ->where(fn (Builder $items): Builder => $items->whereLike('name', $pattern)->orWhereLike('code', $pattern)));
                    if ($kind === 'transaction') {
                        $query->orWhereHas('user', fn (Builder $users): Builder => $users->withTrashed()->whereLike('name', $pattern));
                    }
                }
                if ($canReadLots) {
                    $query->orWhereHas('batch', fn (Builder $lots) => $lots->whereLike('batch_number', $pattern));
                }
            });
        });
    }

    /**
     * The register retains reversed rows for traceability. Its summaries and the
     * analytical report both use only standing issues in the same scope.
     *
     * @param  Builder<ReagentConsumption>  $query
     * @param  array<string,mixed>  $filters
     * @return array{summaryByItem: Collection,summaryByDate: Collection,summaryByUser: Collection,stats:array<string,mixed>}
     */
    public function consumptionSummary(Builder $query, array $filters): array
    {
        $net = (clone $query)->unreversed();
        $summaryByItem = (clone $net)->select('reagent_id', 'reagent_name')
            ->selectRaw('SUM(quantity_used) as total_consumption, COUNT(*) as usage_count, AVG(quantity_used) as avg_per_use')
            ->groupBy('reagent_id', 'reagent_name')->orderByDesc('usage_count')->orderBy('reagent_name')
            ->with(['item' => fn ($q) => $q->withTrashed()->select('id', 'unit_id')
                ->with(['unit' => fn ($unit) => $unit->withTrashed()->select('id', 'code')])])
            ->get()->map(fn (ReagentConsumption $row): array => [
                ...$row->only('reagent_id', 'reagent_name', 'usage_count', 'total_consumption', 'avg_per_use'),
                'unit' => $row->item?->unit?->code,
            ]);
        $units = $summaryByItem->pluck('unit')->uniqueStrict();
        $summaryByDate = (clone $net)->selectRaw('DATE(date) as date, SUM(quantity_used) as total_consumption, COUNT(*) as usage_count')
            ->groupByRaw('DATE(date)')->orderByDesc('date')->get();
        $summaryByUser = (clone $net)->select('used_by')
            ->selectRaw('SUM(quantity_used) as total_consumption, COUNT(*) as usage_count')
            ->whereNotNull('used_by')->groupBy('used_by')->orderByDesc('usage_count')->orderBy('used_by')->get();

        return [
            'summaryByItem' => $summaryByItem,
            'summaryByDate' => $summaryByDate,
            'summaryByUser' => $summaryByUser,
            'stats' => [
                'total_consumption' => $summaryByItem->sum('total_consumption'),
                'total_uses' => $summaryByItem->sum('usage_count'),
                'avg_daily_consumption' => $this->dailyAverage($net, $filters, 'date', 'quantity_used'),
                'single_unit' => $units->count() === 1 ? $units->first() : null,
                'most_frequent_item' => $summaryByItem->first(),
                'busiest_day' => $summaryByDate->sortByDesc('usage_count')->first(),
                'most_consumed_item' => $summaryByItem->sortByDesc('total_consumption')->first(),
                'most_active_user' => $summaryByUser->first(),
                'peak_consumption_day' => $summaryByDate->sortByDesc('total_consumption')->first(),
            ],
        ];
    }

    /** @template T of \Illuminate\Database\Eloquent\Model @param Builder<T> $query @param array<string,mixed> $filters */
    public function dailyAverage(Builder $query, array $filters, string $dateColumn, ?string $quantityColumn = null, int $precision = 4): float
    {
        $column = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn($dateColumn));
        $window = (clone $query)->toBase()->selectRaw('MIN('.$column.') as first_date, MAX('.$column.') as last_date')->first();
        if ($window->first_date === null) {
            return 0.0;
        }
        $from = Carbon::parse($filters['date_from'] ?? $window->first_date)->startOfDay();
        $to = Carbon::parse($filters['date_to'] ?? $window->last_date)->startOfDay();
        $total = $quantityColumn === null ? (clone $query)->count() : (float) (clone $query)->sum($quantityColumn);

        return round($total / ((int) $from->diffInDays($to, true) + 1), $precision);
    }

    /** @template T of \Illuminate\Database\Eloquent\Model @param Builder<T> $query @return Builder<T> */
    private function positions(Builder $query, int $labId, ?User $user, string $ability, bool $nullableWarehouse = false): Builder
    {
        return $query->whereHas('item', fn (Builder $items): Builder => $this->constrainItems($items->withTrashed(), $labId, $user, $ability))
            ->where(function (Builder $positions) use ($labId, $nullableWarehouse): void {
                $positions->whereHas('warehouse', fn (Builder $warehouses): Builder => $warehouses->withTrashed()->where('lab_id', $labId));
                if ($nullableWarehouse) {
                    $positions->orWhereNull($positions->qualifyColumn('warehouse_id'));
                }
            });
    }
}
