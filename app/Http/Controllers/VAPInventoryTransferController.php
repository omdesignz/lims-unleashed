<?php

namespace App\Http\Controllers;

use App\Actions\ManageInventoryTransfers;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryItemWarehouse;
use App\Services\InventoryAvailability;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class VAPInventoryTransferController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly ManageInventoryTransfers $transfers,
    ) {}

    public function index(Request $request): Response
    {
        $labId = $this->authorizeLab($request, 'view_itransfers');
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['pending', 'sent', 'received'])],
            'source_id' => ['nullable', 'integer', Rule::exists('i_warehouses', 'id')->where('lab_id', $labId)],
            'destination_id' => ['nullable', 'integer', Rule::exists('i_warehouses', 'id')->where('lab_id', $labId)],
            'sort_by' => ['nullable', Rule::in(['created_at', 'sent_date', 'received_date', 'qty'])],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = InventoryItemTransfer::query()->where('lab_id', $labId)
            ->with(['item.category', 'item.unit', 'source', 'destination', 'batch:id,batch_number'])
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($matches) => $matches
                ->whereHas('item', fn ($itemQuery) => $itemQuery->where('name', 'ILIKE', '%'.$search.'%')->orWhere('code', 'ILIKE', '%'.$search.'%'))
                ->orWhereHas('batch', fn ($batch) => $batch->where('batch_number', 'ILIKE', '%'.$search.'%'))))
            ->when($filters['status'] ?? null, function ($query, $status): void {
                if ($status === 'received') {
                    $query->whereNotNull('received_date');
                } elseif ($status === 'sent') {
                    $query->whereNotNull('sent_date')->whereNull('received_date');
                } else {
                    $query->whereNull('received_date');
                }
            })
            ->when($filters['source_id'] ?? null, fn ($query, $id) => $query->where('source_id', $id))
            ->when($filters['destination_id'] ?? null, fn ($query, $id) => $query->where('destination_id', $id))
            ->orderBy($filters['sort_by'] ?? 'created_at', $filters['sort_direction'] ?? 'desc');

        $counts = InventoryItemTransfer::query()->where('lab_id', $labId);

        return Inertia::render('VAPInventory/Transfers/Index', [
            'transfers' => $query->paginate($filters['per_page'] ?? 20)->withQueryString(),
            'filters' => $request->only(['search', 'status', 'source_id', 'destination_id', 'sort_by', 'sort_direction']),
            'warehouses' => InventoryItemWarehouse::query()->where('lab_id', $labId)->with('location')->orderBy('name')->get(),
            'stats' => [
                'pending_transfers' => (clone $counts)->whereNull('received_date')->count(),
                'in_transit' => (clone $counts)->whereNotNull('sent_date')->whereNull('received_date')->count(),
                'received' => (clone $counts)->whereNotNull('received_date')->count(),
                'sent_today' => (clone $counts)->whereDate('sent_date', today())->count(),
                'received_today' => (clone $counts)->whereDate('received_date', today())->count(),
                'total_transfers' => $counts->count(),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $labId = $this->authorizeLab($request, 'add_itransfers');
        $warehouses = InventoryItemWarehouse::query()->where('lab_id', $labId)->with('location')->orderBy('name')->get();
        $items = InventoryItem::forLaboratory($labId)->active()->with('unit:id,code')->orderBy('name')->get();
        $products = $items->keyBy('id');
        $positions = Inventory::forLaboratory($labId)->whereIn('warehouse_id', $warehouses->modelKeys())
            ->whereIn('item_id', $products->keys())->with(['batches' => fn ($lots) => $lots->where('qty_remaining', '>', 0)])
            ->get()->map(fn (Inventory $stock) => InventoryAvailability::describe($stock, $products[$stock->item_id]))
            ->keyBy(fn (Inventory $stock): string => $stock->item_id.'_'.$stock->warehouse_id);
        $stockInfo = $positions->map(fn (Inventory $stock): string => $stock->usable_quantity);

        return Inertia::render('VAPInventory/Transfers/Create', [
            'items' => $items,
            'warehouses' => $warehouses,
            'defaultSource' => $request->query('source_id'),
            'defaultItem' => $request->query('item_id'),
            'initialStockInfo' => $stockInfo,
            'defaultBatch' => $request->integer('batch_id') ?: null,
            'stockLots' => $positions->map(fn (Inventory $stock): array => [
                ...$stock->only('loose_quantity', 'usable_quantity', 'blocked_quantity', 'issue_block', 'loose_issue_block'),
                'batches' => $stock->batches,
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $labId = $this->authorizeLab($request, 'add_itransfers');
        $data = $request->validate($this->transferRules($labId));
        $transfer = $this->transfers->create($labId, $request->user(), $data);

        return redirect()->route('vap-inventory.transfers.show', $transfer)
            ->with('success', 'Transferência criada. As existências ficaram reservadas na origem.');
    }

    public function show(Request $request, InventoryItemTransfer $transfer): Response
    {
        $labId = $this->authorizeLab($request, 'view_itransfers');
        abort_unless($transfer->lab_id === $labId, 404);
        $transfer->load(['batch:id,batch_number,root_batch_id,release_state,expiry_date', 'destinationBatch:id,batch_number,release_state,expiry_date', 'item.category', 'item.unit', 'source.location', 'destination.location']);
        $balances = Inventory::forLaboratory($labId)->where('item_id', $transfer->item_id)
            ->whereIn('warehouse_id', [$transfer->source_id, $transfer->destination_id])
            ->select('inventory.*')->selectRaw(InventoryAvailability::usableSql().' as usable_quantity')
            ->get()->keyBy('warehouse_id');
        $canReceive = $transfer->received_date === null && $transfer->sent_date !== null;
        $canCancel = $transfer->received_date === null;

        return Inertia::render('VAPInventory/Transfers/Show', [
            'transfer' => $transfer->append(['is_overdue', 'days_overdue']),
            'sourceStock' => $balances->get($transfer->source_id),
            'destinationStock' => $balances->get($transfer->destination_id),
            'canReceive' => $canReceive && $request->user()->can('edit_itransfers'),
            'canCancel' => $canCancel && $request->user()->can('delete_itransfers'),
        ]);
    }

    public function receive(Request $request, InventoryItemTransfer $transfer): RedirectResponse
    {
        $labId = $this->authorizeLab($request, 'edit_itransfers');
        abort_unless($transfer->lab_id === $labId, 404);
        $data = $request->validate([
            'actual_qty' => ['required', 'numeric', 'decimal:0,4', 'min:0.0001', 'max:'.$transfer->qty],
            'received_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.$transfer->sent_date?->toDateString()],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->transfers->receive($labId, $request->user(), $transfer, $data['actual_qty'], $data['received_date'], $data['notes'] ?? null);

        return redirect()->route('vap-inventory.transfers.show', $transfer)
            ->with('success', 'Transferência recepcionada. As existências foram actualizadas.');
    }

    public function cancel(Request $request, InventoryItemTransfer $transfer): RedirectResponse
    {
        $labId = $this->authorizeLab($request, 'delete_itransfers');
        abort_unless($transfer->lab_id === $labId, 404);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:1000']]);
        $this->transfers->cancel($labId, $request->user(), $transfer, $data['notes'] ?? null);

        return redirect()->route('vap-inventory.transfers.index')
            ->with('success', 'Transferência cancelada. As existências regressaram à origem.');
    }

    public function bulkTransfer(Request $request): JsonResponse
    {
        $labId = $this->authorizeLab($request, 'add_itransfers');
        $rules = $this->transferRules($labId);
        $data = $request->validate([
            'transfers' => ['required', 'array', 'min:1', 'max:100'],
            'transfers.*.item_id' => $rules['item_id'],
            'transfers.*.source_id' => $rules['source_id'],
            'transfers.*.destination_id' => $rules['destination_id'],
            'transfers.*.batch_id' => $rules['batch_id'],
            'transfers.*.qty' => $rules['qty'],
            'sent_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:sent_date'],
        ]);

        $created = $this->transfers->createMany($labId, $request->user(), $data['transfers'],
            $data['sent_date'] ?? null, $data['expected_date'] ?? null);

        return response()->json(['success' => true, 'message' => count($created).' transferências criadas.', 'transfers' => $created]);
    }

    public function getItemStock(Request $request): JsonResponse
    {
        $labId = $this->authorizeLab($request, 'view_itransfers');
        $data = $request->validate([
            'item_id' => ['required', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'warehouse_id' => ['required', 'integer', Rule::exists('i_warehouses', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
        ]);
        $stock = Inventory::forLaboratory($labId)->select('inventory.*')->selectRaw(InventoryAvailability::usableSql().' as usable_quantity')
            ->where('item_id', $data['item_id'])->where('warehouse_id', $data['warehouse_id'])->first();

        return response()->json([
            'available' => $stock?->usable_quantity ?? 0,
            'item' => InventoryItem::forLaboratory($labId)->findOrFail($data['item_id']),
            'warehouse' => InventoryItemWarehouse::findOrFail($data['warehouse_id']),
        ]);
    }

    public function getAllStockInfo(Request $request): JsonResponse
    {
        $labId = $this->authorizeLab($request, 'view_itransfers');
        $items = InventoryItem::forLaboratory($labId)->active()->get(['id', 'name', 'code']);
        $warehouses = InventoryItemWarehouse::query()->where('lab_id', $labId)->get(['id', 'name']);
        $stockInfo = Inventory::query()->whereIn('warehouse_id', $warehouses->modelKeys())
            ->select('item_id', 'warehouse_id')->selectRaw(InventoryAvailability::usableSql().' as usable_quantity')->get()
            ->mapWithKeys(fn (Inventory $stock): array => [$stock->item_id.'_'.$stock->warehouse_id => $stock->usable_quantity]);

        return response()->json(['stock_info' => $stockInfo, 'items' => $items, 'warehouses' => $warehouses]);
    }

    public function getItemStockAllWarehouses(Request $request): JsonResponse
    {
        $labId = $this->authorizeLab($request, 'view_itransfers');
        $data = $request->validate(['item_id' => ['required', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->whereNull('deleted_at')]]);
        $warehouses = InventoryItemWarehouse::query()->where('lab_id', $labId)->with('location')->get();
        $item = InventoryItem::forLaboratory($labId)->findOrFail($data['item_id']);
        $positions = Inventory::forLaboratory($labId)->where('item_id', $item->id)
            ->whereIn('warehouse_id', $warehouses->modelKeys())->with(['batches' => fn ($q) => $q->where('qty_remaining', '>', 0)])
            ->get()->map(fn (Inventory $stock) => InventoryAvailability::describe($stock, $item))->keyBy('warehouse_id');
        $stock = $positions->pluck('usable_quantity', 'warehouse_id');

        return response()->json([
            'item_id' => $data['item_id'],
            'lots' => $positions->map(fn (Inventory $stock): array => [
                ...$stock->only('loose_quantity', 'usable_quantity', 'blocked_quantity', 'issue_block', 'loose_issue_block'), 'batches' => $stock->batches,
            ]),
            'stocks' => $warehouses->mapWithKeys(fn (InventoryItemWarehouse $warehouse): array => [$warehouse->id => $stock[$warehouse->id] ?? 0]),
            'warehouses' => $warehouses,
        ]);
    }

    private function authorizeLab(Request $request, string $permission): int
    {
        abort_unless($request->user()?->can($permission), 403);

        return $this->laboratoryAccess->activeLabId();
    }

    /** @return array<string, mixed> */
    private function transferRules(int $labId): array
    {
        return [
            'item_id' => ['required', 'integer', Rule::exists('i_items', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'source_id' => ['required', 'integer', Rule::exists('i_warehouses', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'destination_id' => ['required', 'integer', 'different:source_id', Rule::exists('i_warehouses', 'id')->where('lab_id', $labId)->whereNull('deleted_at')],
            'batch_id' => ['nullable', 'integer', 'min:1'],
            'qty' => ['required', 'numeric', 'decimal:0,4', 'min:0.0001'],
            'sent_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:sent_date'],
            'obs' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
