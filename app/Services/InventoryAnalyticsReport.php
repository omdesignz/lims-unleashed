<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\ReagentConsumption;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class InventoryAnalyticsReport
{
    public function __construct(private readonly InventoryCatalogueRead $catalogue) {}

    /**
     * @param  array{start:CarbonInterface,end:CarbonInterface}  $period
     * @param  array<string,mixed>  $input
     * @return array{title:string,columns:list<string>,rows:list<list<string|int|float|null>>}
     */
    public function table(int $lab, User $reader, array $input, array $period): array
    {
        abort_unless($reader->can('view_inventory') && $this->catalogue->allowedTypes($reader), 403);
        $type = $input['reportType'];
        $filters = ['category_id' => $input['categoryId'] ?? null, 'warehouse_id' => $input['warehouseId'] ?? null];
        $dates = $period['start']->format('d/m/Y').' a '.$period['end']->format('d/m/Y');
        $usage = $this->catalogue->filter($this->catalogue->consumptions($lab, $reader), $filters, 'consumption')
            ->unreversed()->whereBetween('date', [$period['start']->toDateString(), $period['end']->toDateString()]);

        if ($type === 'consumption') {
            $includeEquipment = $reader->can('view_iequipments');
            $rows = $usage->with([
                'item' => fn ($q) => $q->withTrashed()->with('unit:id,code'),
                'warehouse' => fn ($q) => $q->withTrashed()->select('id', 'name'),
                'batch:id,batch_number',
            ])->when($includeEquipment, fn (Builder $q) => $q->with('equipment:id,name,internal_code'))
                ->orderByDesc('date')->orderByDesc('id')->get()->map(fn (ReagentConsumption $event): array => [
                    $event->date->toDateString(), $event->reagent_name, $event->warehouse?->name,
                    $event->batch ? $event->batch->batch_number.' #'.$event->batch_id : null,
                    (float) $event->quantity_used, $event->item?->unit?->code, $event->used_by,
                    ...($includeEquipment ? [$event->equipment?->name] : []),
                ])->all();

            return [
                'title' => 'Consumos líquidos · '.$dates,
                'columns' => ['Data', 'Item', 'Armazém', 'Lote', 'Quantidade', 'Unidade', 'Utilizador', ...($includeEquipment ? ['Equipamento'] : [])],
                'rows' => $rows,
            ];
        }

        $items = $this->catalogue->items($lab, $reader)
            ->when($filters['category_id'], fn (Builder $q, int $id) => $q->where('category_id', $id))
            ->when($filters['warehouse_id'], fn (Builder $q, int $id) => $q->whereHas('inventory', fn (Builder $p) => $p->where('warehouse_id', $id)));
        if ($type === 'calibration') {
            $rows = $items->equipment()->whereNotNull('next_calibration_date')->orderBy('next_calibration_date')
                ->get()->map(fn (InventoryItem $item): array => [
                    $item->internal_code ?? $item->code, $item->name, $item->next_calibration_date->toDateString(),
                    $item->next_calibration_date->lt(today()) ? 'Vencida' : 'Programada',
                ])->all();

            return ['title' => 'Calibração de equipamentos', 'columns' => ['Código', 'Equipamento', 'Próxima calibração', 'Prazo'], 'rows' => $rows];
        }

        $positions = $this->catalogue->filter($this->catalogue->stock($lab, $reader), $filters, 'stock')
            ->whereHas('item')->whereHas('warehouse')->with(['item.unit:id,code', 'warehouse:id,name',
                'batches' => fn ($q) => $q->where('qty_remaining', '>', 0)->orderBy('id')
                    ->when($type === 'expiry', fn ($batches) => $batches->withPreparationOrigin())])
            ->orderBy('warehouse_id')->orderBy('item_id')->get()
            ->map(fn (Inventory $stock): Inventory => InventoryAvailability::describe($stock, $stock->item));

        if ($type === 'expiry') {
            $reagents = $items->reagents()->with('unit:id,code')->orderBy('name')->get();

            return [
                'title' => 'Validade de reagentes · saldos físicos e lotes',
                'columns' => ['Item', 'Armazém', 'Lote', 'Validade', 'Saldo', 'Unidade', 'Estado', 'Controlo'],
                'rows' => $this->expiryRows($positions, $reagents, trim($input['search'] ?? '')),
            ];
        }

        $overview = $type === 'comprehensive';
        $used = $overview ? $usage->select('reagent_id', 'warehouse_id')->selectRaw('SUM(quantity_used) AS total')
            ->groupBy('reagent_id', 'warehouse_id')->get()->keyBy(fn ($row): string => $row->reagent_id.'_'.$row->warehouse_id) : collect();
        $rows = $positions->map(function (Inventory $stock) use ($used, $overview): array {
            $expiry = $stock->batches->min('effective_expiry') ?? $stock->item->reagent_expiry_date?->toDateString();
            $consumed = $used->get($stock->item_id.'_'.$stock->warehouse_id)?->total ?? 0;

            return [
                $stock->item->name, $stock->warehouse->name, $stock->item->unit?->code, (float) $stock->qty_available,
                (float) $stock->usable_quantity, (float) $stock->blocked_quantity, (float) $stock->min_stock_level,
                (float) $stock->reorder_point, $expiry, ...($overview ? [(float) $consumed] : []),
            ];
        })->all();

        return [
            'title' => $overview ? 'Existências actuais e consumos de '.$dates : 'Controlo de existências',
            'columns' => ['Item', 'Armazém', 'Unidade', 'Físico', 'Disponível', 'Bloqueado', 'Mínimo', 'Reposição', '1.ª validade', ...($overview ? ['Consumo'] : [])],
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int,Inventory>  $positions
     * @param  Collection<int,InventoryItem>  $reagents
     * @return list<list<string|float|null>>
     */
    private function expiryRows(Collection $positions, Collection $reagents, string $search): array
    {
        $byProduct = $positions->groupBy('item_id');
        $rows = [];
        $code = preg_match('/^BATCH:(\d{1,18})$/i', $search, $match) ? (int) $match[1] : null;
        foreach ($reagents as $item) {
            $byItem = $search === '' || ($code === null && collect($item->only('name', 'code', 'internal_code', 'barcode', 'lot'))
                ->contains(fn (?string $value): bool => mb_stripos($value ?? '', $search) !== false));
            $before = count($rows);
            foreach ($byProduct->get($item->id, []) as $stock) {
                foreach ($stock->batches as $batch) {
                    if ($byItem || ($code !== null ? $batch->id === $code : mb_stripos($batch->batch_number, $search) !== false)) {
                        $rows[] = $this->expiryRow($item, $stock, $batch);
                    }
                }
                if ($byItem && (float) $stock->loose_quantity > 0) {
                    $rows[] = $this->expiryRow($item, $stock, null);
                }
            }
            if ($byItem && $before === count($rows) && $item->reagent_expiry_date) {
                $rows[] = $this->expiryRow($item, null, null);
            }
        }

        return collect($rows)->sortBy(fn (array $row): string => $row[3] ?? '9999-12-31')->values()->all();
    }

    /** @return list<string|float|null> */
    private function expiryRow(InventoryItem $item, ?Inventory $position, ?InventoryBatch $lot): array
    {
        $expiry = InventoryAvailability::expiry($item, $lot);
        $state = match (true) {
            ! $position => 'Sem saldo',
            $expiry && $expiry < today()->toDateString() => 'Vencido',
            $lot?->release_state === 'held' => 'Quarentena',
            $lot?->issue_block || $position->issue_block => 'Indisponível',
            ! $expiry => 'Sem prazo',
            $expiry === today()->toDateString() => 'Vence hoje',
            $expiry <= today()->addDays(30)->toDateString() => 'Até 30 dias',
            $expiry <= today()->addDays(60)->toDateString() => '31 a 60 dias',
            $expiry <= today()->addDays(90)->toDateString() => '61 a 90 dias',
            default => 'Mais de 90 dias',
        };

        return [
            $item->name, $position?->warehouse?->name, $lot ? $lot->batch_number.' #'.$lot->id : ($item->lot ?: 'Sem lote'),
            $expiry, (float) ($lot?->qty_remaining ?? $position?->loose_quantity ?? 0), $item->unit?->code, $state,
            implode(' · ', array_filter([
                $lot?->release_state === 'held' ? 'Quarentena' : null,
                $lot ? ($lot->prepared_on ? 'Preparação interna' : 'Lote') : 'Ficha do item',
                $lot?->opened_on ? 'Aberto em '.$lot->opened_on->format('d/m/Y') : null,
                $lot?->sealed_expiry_date ? 'Validade original '.$lot->sealed_expiry_date->format('d/m/Y') : null,
            ])),
        ];
    }
}
