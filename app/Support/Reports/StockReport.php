<?php

namespace App\Support\Reports;

use App\Models\InventoryItem;
use App\Models\ReagentConsumption;
use App\Models\User;
use App\Services\InventoryCatalogueRead;
use Illuminate\Support\Collection;

final class StockReport extends LaboratoryReport
{
    private const NEEDS = ['out' => 'Esgotado', 'expired' => 'Fora de validade', 'reorder' => 'No limite de encomenda', 'expiring' => 'Validade a terminar'];

    public function __construct(private readonly InventoryCatalogueRead $inventory) {}

    public function key(): string
    {
        return 'stock';
    }

    public function title(): string
    {
        return 'Consumos e existências';
    }

    public function question(): string
    {
        return 'Que reagentes se gastaram e o que falta repor.';
    }

    public function group(): string
    {
        return 'Recursos';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_inventory') && $this->inventory->allowedTypes($reader) !== [];
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $now = $this->consumed($scope);
        $then = $this->consumed($scope->before());
        $needing = collect(self::NEEDS)->map(fn (string $label, string $need): Collection => $this->inventory->needing($this->inventory->items($scope->labId, $scope->reader), $scope->labId, $need)->orderBy('name')->get(['id', 'name', 'internal_code']));

        $sheet->figure('Registos de consumo', $now->count(), 'count', $then->count());
        $sheet->figure('Reagentes usados', $now->pluck('reagent_id')->unique()->count(), 'count', $then->pluck('reagent_id')->unique()->count());
        $sheet->figure('Esgotados', $needing['out']->count(), 'count', null, 'less', 'Hoje', $needing['out']->isNotEmpty());
        $sheet->figure('No limite de encomenda', $needing['reorder']->count(), 'count', null, 'less', 'Hoje');
        $sheet->figure('Fora de validade', $needing['expired']->count(), 'count', null, 'less', 'Hoje, com existências', $needing['expired']->isNotEmpty());

        if ($needing['expired']->isNotEmpty()) {
            $sheet->finding($this->counted($needing['expired']->count(), 'artigo está', 'artigos estão').' fora de validade e ainda '.($needing['expired']->count() === 1 ? 'tem' : 'têm').' existências.', 'bad');
        }
        $rows = $now->groupBy('reagent_id')->map(function (Collection $own, int|string $reagent) use ($then): array {
            $before = $then->where('reagent_id', $reagent);

            return ['name' => $own->first()->reagent_name, 'uses' => $own->count(), 'quantity' => (float) $own->sum('quantity_used'), 'unit' => $own->first()->reagent?->unit?->code, 'before' => $before->isEmpty() ? null : (float) $before->sum('quantity_used')];
        })->sortByDesc('uses');
        $jump = $rows->first(fn (array $row): bool => $row['uses'] >= 3 && $row['before'] > 0 && $row['quantity'] >= 2 * $row['before']);
        if ($jump) {
            $sheet->finding("O consumo de {$jump['name']} mais que duplicou: ".ReportValue::text($jump['quantity'], 'decimal').' contra '.ReportValue::text($jump['before'], 'decimal')." {$jump['unit']}.");
        }

        $sheet->chart('Registos de consumo', 'column', array_values($period->steps()), [['name' => 'Consumos', 'data' => $this->perStep($period, $now, 'date')]]);
        $sheet->table('Consumo por reagente', ['name' => ['Reagente'], 'uses' => ['Registos', 'count'], 'quantity' => ['Quantidade', 'decimal'], 'unit' => ['Unidade'], 'before' => ['Período anterior', 'decimal']], $rows);
        $sheet->table('A repor ou a retirar', ['name' => ['Artigo'], 'code' => ['Código'], 'need' => ['Situação']], $needing->flatMap(fn (Collection $items, string $need): Collection => $items->toBase()->map(fn (InventoryItem $item): array => [
            'name' => $item->name, 'code' => $item->internal_code, 'need' => self::NEEDS[$need], 'url' => route('vap-inventory.items.show', $item->id),
        ]))->values());
    }

    /** @return Collection<int, ReagentConsumption> */
    private function consumed(ReportScope $scope): Collection
    {
        return $this->inventory->consumptions($scope->labId, $scope->reader)->unreversed()->whereBetween('date', $scope->period->dates())->with('reagent.unit:id,code')->get();
    }
}
