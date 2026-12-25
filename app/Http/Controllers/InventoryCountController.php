<?php

namespace App\Http\Controllers;

use App\Actions\RecordInventoryCount;
use App\Http\Requests\RecordInventoryCountRequest;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryTransaction;
use App\Services\InventoryAvailability;
use App\Services\InventoryCatalogueRead;
use App\Services\SampleLaboratoryAccess;
use App\Support\InventoryQuantity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InventoryCountController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly InventoryCatalogueRead $catalogueRead,
    ) {}

    public function create(Request $request): Response
    {
        abort_unless(! $request->session()->has('impersonate') && $request->user()->can('edit_inventory')
            && $this->catalogueRead->allowedTypes($request->user()) !== [], 403);
        $request->validate(['warehouse' => ['nullable', 'integer', 'min:1']]);
        $labId = $this->laboratoryAccess->activeLabId();
        $stock = fn () => $this->catalogueRead->stock($labId, $request->user())->whereHas('item');
        $positions = $stock()->toBase()->groupBy('warehouse_id')->selectRaw('warehouse_id, count(*) as total')->pluck('total', 'warehouse_id');
        $lastCounts = InventoryTransaction::query()->where('lab_id', $labId)->where('reason', 'physical_count')
            ->toBase()->groupBy('warehouse_id')->selectRaw('warehouse_id, max(created_at) as last_at')->pluck('last_at', 'warehouse_id');
        $warehouses = InventoryItemWarehouse::query()->where('lab_id', $labId)->active()->with('location:id,name')->orderBy('name')->get();
        $selected = $request->filled('warehouse') ? $warehouses->firstWhere('id', $request->integer('warehouse')) : null;
        abort_if($request->filled('warehouse') && ! $selected, 404);

        return Inertia::render('VAPInventory/Count', [
            'warehouses' => $warehouses->map(fn (InventoryItemWarehouse $warehouse): array => [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'location' => $warehouse->location?->name,
                'positions' => (int) ($positions[$warehouse->id] ?? 0),
                'last_counted_at' => $lastCounts[$warehouse->id] ?? null,
            ]),
            'warehouse' => $selected ? ['id' => $selected->id, 'name' => $selected->name] : null,
            'lines' => $selected ? $stock()->where('warehouse_id', $selected->id)
                ->with(['item.unit:id,code', 'item.category' => fn ($category) => $category->withTrashed()->select('id', 'name'),
                    'batches' => fn ($batches) => $batches->orderByRaw('expiry_date ASC NULLS LAST')->orderBy('id')])
                ->get()->sortBy(fn (Inventory $position): string => mb_strtolower($position->item->name))->flatMap(fn (Inventory $position): array => $this->lines($position))->values() : [],
        ]);
    }

    public function store(RecordInventoryCountRequest $request, RecordInventoryCount $recordCount): RedirectResponse
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $warehouse = InventoryItemWarehouse::query()->where('lab_id', $labId)->findOrFail($request->validated('warehouse_id'));
        $result = $recordCount->execute($labId, $request->user(), $warehouse, $request->validated('lines'));
        $message = $result['corrected'] === 0
            ? "Contagem de {$warehouse->name} sem diferenças."
            : "Contagem de {$warehouse->name} registada: ".$result['corrected'].' '.($result['corrected'] === 1 ? 'saldo corrigido.' : 'saldos corrigidos.');

        return redirect()->route('vap-inventory.count.create')->with('success', $message);
    }

    /**
     * One line for each lot still in stock, and one for what is held outside them.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(Inventory $position): array
    {
        $item = $position->item;
        $common = [
            'inventory_id' => $position->id,
            'item' => ['id' => $item->id, 'name' => $item->name, 'code' => $item->code, 'internal_code' => $item->internal_code, 'barcode' => $item->barcode, 'category' => $item->category?->name],
            'unit' => $item->unit?->code,
        ];
        $batches = $position->batches->filter(fn (InventoryBatch $batch): bool => InventoryQuantity::compare($batch->qty_remaining, '0') > 0);
        $loose = RecordInventoryCount::loose($position);
        $lines = $batches->map(fn (InventoryBatch $batch): array => [...$common,
            'key' => "{$position->id}-{$batch->id}", 'batch_id' => $batch->id, 'batch' => $batch->batch_number,
            'expiry_date' => InventoryAvailability::expiry($item, $batch), 'state' => $batch->release_state,
            'issue_block' => InventoryAvailability::block($item, $position, $batch), 'expected' => $batch->qty_remaining]);
        if ($batches->isEmpty() || InventoryQuantity::compare($loose, '0') !== 0) {
            $lines->push([...$common, 'key' => (string) $position->id, 'batch_id' => null, 'batch' => null,
                'expiry_date' => $batches->isEmpty() ? $item->reagent_expiry_date?->toDateString() : null, 'expected' => $loose]);
        }

        return $lines->values()->all();
    }
}
