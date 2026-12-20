<?php

namespace App\Http\Controllers;

use App\Enums\Orders\InventoryOrderItemStatus;
use App\Enums\Orders\InventoryOrderTrackingStatus;
use App\Events\InventoryOrderUpdatedEvent;
use App\Http\Requests\InventoryOrderRequest;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\InventoryTransaction;
use App\Models\InventoryTransactionType;
use App\Models\VAPNonConformity;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SampleLaboratoryAccess;
use App\Support\InventoryQuantity;
use App\Support\PdfResponse;
use App\Support\ReplenishmentPrefill;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

class VAPInventoryOrderController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly LaboratoryWorkflowMutationAccess $mutationAccess,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_iorders'), 403);
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(InventoryOrderTrackingStatus::class)],
            'supplier_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $filters['sort_by'] = in_array($request->input('sort_by'), ['created_at', 'date', 'reference'], true)
            ? $request->input('sort_by') : 'created_at';
        $filters['sort_direction'] = $request->input('sort_direction') === 'asc' ? 'asc' : 'desc';
        $archived = $request->boolean('archived') || $request->input('filter') === 'trashed';
        $register = InventoryOrder::forLaboratory($labId)->when($archived, fn ($query) => $query->onlyTrashed());

        $query = (clone $register)->select('i_orders.*')
            ->with(['supplier.assessments' => fn ($query) => $query->where('lab_id', $labId)->latest('assessment_date')->latest('id')->limit(1)])
            ->withCount('items')
            ->withMin('items as earliest_expected_date', 'expected_date');
        if ($request->filled('search')) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($query) use ($term): void {
                $query->where('seq', 'ilike', $term)
                    ->orWhere('reference', 'ilike', $term)
                    ->orWhere('obs', 'ilike', $term)
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'ilike', $term))
                    ->orWhereHas('items.item', fn ($item) => $item->where('name', 'ilike', $term)->orWhere('code', 'ilike', $term));
            });
        }
        foreach (['status', 'supplier_id'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $filters[$field]);
            }
        }
        if ($request->filled('date_from')) {
            $query->where('date', '>=', $filters['date_from']);
        }
        if ($request->filled('date_to')) {
            $query->where('date', '<=', $filters['date_to']);
        }
        $counts = (clone $register)->toBase()->selectRaw('upper(status) as status_key, count(*) as aggregate')
            ->groupByRaw('upper(status)')->pluck('aggregate', 'status_key');
        $totals = (clone $register)->where('status', '<>', InventoryOrderTrackingStatus::CANCELLED)
            ->toBase()->selectRaw("coalesce(nullif(currency, ''), 'AOA') as unit, sum(total_amount) as amount")
            ->groupBy('unit')->orderBy('unit')->pluck('amount', 'unit');
        $stats = [
            'total_orders' => $counts->sum(),
            'pending_orders' => $counts->get('PENDING', 0),
            'orders_today' => (clone $register)->where('date', today())->count(),
            'total_value' => $totals->count() > 1 ? null : ($totals->first() ?? 0),
            'by_currency' => $totals,
            'open_items' => InventoryOrderDetail::whereIn('order_id', (clone $register)->select('id'))
                ->whereIn('status', ['PENDING', 'ORDERED', 'PARTIALLY_RECEIVED'])->count(),
            'by_status' => $counts,
        ];

        $orders = $query->orderBy($filters['sort_by'], $filters['sort_direction'])
            ->orderByDesc('id')->paginate(15)->withQueryString();
        $nonConformitiesAvailable = $this->nonConformitiesAvailable();
        $receptionNonConformityLookup = $this->receptionNonConformityLookup($orders->getCollection()->pluck('id'), $nonConformitiesAvailable);

        $orders->setCollection(
            $orders->getCollection()->map(function (InventoryOrder $order) use ($receptionNonConformityLookup) {
                $order->setRelation('supplier', $this->decorateSupplierWithAssessment($order->supplier));
                $order->supplier?->unsetRelation('assessments');
                $order->setAttribute(
                    'reception_non_conformity_summary',
                    $receptionNonConformityLookup[$order->id] ?? [
                        'count' => 0,
                        'open_count' => 0,
                        'latest_severity' => null,
                        'latest_status' => null,
                    ]
                );

                return $order;
            })
        );

        $suppliers = InventoryItemSupplier::select('id', 'name', 'address')->get();

        return Inertia::render('VAPInventory/Orders/Index', [
            'orders' => $orders,
            'suppliers' => $suppliers,
            'filters' => $filters,
            'archived' => $archived,
            'stats' => $stats,
            'nonConformitiesAvailable' => $nonConformitiesAvailable,
            'receivingAbilities' => $this->receivingAbilities(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, ReplenishmentPrefill $prefill): Response
    {
        abort_unless(auth()->user()->can('add_iorders'), 403);

        return Inertia::render('VAPInventory/Orders/Create', [
            ...$this->formOptions(),
            'prefill' => $prefill->lines($request, $this->laboratoryAccess->activeLabId()),
        ]);
    }

    public function store(InventoryOrderRequest $request): RedirectResponse
    {
        return $this->saveOrder($request, new InventoryOrder);
    }

    public function show(InventoryOrder $order): Response
    {
        $this->ensureOwnedOrder($order);
        abort_unless(auth()->user()->can('view_iorders'), 403);
        $order->load([
            'supplier',
            'user',
            'items' => function ($query) {
                $query->with(['item.unit', 'warehouse']);
            },
        ]);

        // Calculate received quantity for each item from both field and transactions
        $order->items->each(function ($item) {
            $item->received_qty = $this->getReceivedQuantity($item);

            // Update item status based on received quantity
            if (InventoryQuantity::compare($item->received_qty, $item->qty) >= 0) {
                $item->status = InventoryOrderItemStatus::RECEIVED;
            } elseif (InventoryQuantity::compare($item->received_qty, '0') > 0) {
                $item->status = InventoryOrderItemStatus::PARTIALLY_RECEIVED;
            }
        });

        // Calculate order summary
        $order->item_count = $order->items->count();
        $order->total_amount = $order->items->sum('total_price');
        $order->received_amount = $order->items->sum(function ($item) {
            if ($item->unit_price && $item->received_qty) {
                return $item->unit_price * $item->received_qty;
            }

            return 0;
        });

        $nonConformitiesAvailable = $this->nonConformitiesAvailable();
        $receptionNonConformitySummary = $this->receptionNonConformityLookup(collect([$order->id]), $nonConformitiesAvailable)[$order->id] ?? [
            'count' => 0,
            'open_count' => 0,
            'latest_severity' => null,
            'latest_status' => null,
        ];

        $order->setRelation('supplier', $this->decorateSupplierWithAssessment($order->supplier));
        $order->setAttribute('reception_non_conformity_summary', $receptionNonConformitySummary);

        $supplierScore = (int) data_get($order->supplier, 'latest_assessment.total_score', 0);
        $daysSinceCreation = max((int) $order->created_at?->startOfDay()->diffInDays(now()->startOfDay()), 0);
        $pendingItemCount = $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', $item->qty) < 0)->count();
        $receivedItemCount = $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', '0') > 0)->count();
        $unreceivedItemCount = $order->item_count - $receivedItemCount;

        return Inertia::render('VAPInventory/Orders/Show', [
            'order' => $order,
            'nonConformitiesAvailable' => $nonConformitiesAvailable,
            'receivingAbilities' => $this->receivingAbilities(),
            'charts' => [
                'reception_progress' => [
                    'labels' => ['Linhas pedidas', 'Com entrada', 'Sem entrada'],
                    'series' => [$order->item_count, $receivedItemCount, $unreceivedItemCount],
                ],
                'item_status_mix' => [
                    'labels' => ['Itens pendentes', 'Itens parciais', 'Itens completos'],
                    'series' => [
                        $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', '0') === 0)->count(),
                        $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', '0') > 0 && InventoryQuantity::compare($item->received_qty, $item->qty) < 0)->count(),
                        $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', $item->qty) >= 0)->count(),
                    ],
                ],
                'governance_summary' => [
                    'labels' => ['Score fornecedor', $nonConformitiesAvailable ? 'NC abertas' : 'NC indisponíveis', 'Dias em curso', 'Linhas pendentes'],
                    'series' => [
                        $supplierScore,
                        (int) data_get($receptionNonConformitySummary, 'open_count', 0),
                        $daysSinceCreation,
                        $pendingItemCount,
                    ],
                ],
            ],
        ]);
    }

    public function edit(InventoryOrder $order): Response|RedirectResponse
    {
        $this->ensureOwnedOrder($order);
        abort_unless(auth()->user()->can('edit_iorders'), 403);
        // Only allow editing of pending or approved orders
        if (! in_array($order->status, [InventoryOrderTrackingStatus::PENDING, InventoryOrderTrackingStatus::APPROVED])) {
            return redirect()->route('vap-inventory.orders.show', $order->id)
                ->with('error', 'Apenas os pedidos pendentes ou aprovados podem ser editados.');
        }

        $order->load([
            'items.item',
            'items.warehouse' => fn ($query) => $query
                ->where('lab_id', $order->lab_id)
                ->select('id', 'name'),
        ]);

        return Inertia::render('VAPInventory/Orders/Edit', [
            'order' => $order,
            ...$this->formOptions(),
        ]);
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        $labId = $this->laboratoryAccess->activeLabId();

        return [
            'items' => InventoryItem::forLaboratory($labId)->active()
                ->whereNotNull('unit_id')->with([
                    'category', 'unit',
                    'inventory' => fn ($query) => $query->where('lab_id', $labId)
                        ->select('item_id', 'warehouse_id', 'qty_available'),
                ])
                ->orderBy('name')->get(['id', 'name', 'code', 'category_id', 'unit_id', 'last_purchase_price', 'standard_cost']),
            'suppliers' => $this->supplierOptions(),
            'warehouses' => InventoryItemWarehouse::where('lab_id', $labId)->active()
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function update(InventoryOrderRequest $request, InventoryOrder $order): RedirectResponse
    {
        return $this->saveOrder($request, $order);
    }

    private function saveOrder(InventoryOrderRequest $request, InventoryOrder $order): RedirectResponse
    {
        $data = $request->validated();
        $labId = $this->laboratoryAccess->activeLabId();
        $permission = $order->exists ? 'edit_iorders' : 'add_iorders';
        $userId = $request->user()->id;

        return DB::transaction(function () use ($order, $labId, $permission, $userId, $data): RedirectResponse {
            $this->mutationAccess->operator($userId, $labId, $permission);
            $editing = $order->exists;
            if ($editing) {
                $order = InventoryOrder::forLaboratory($labId)->lockForUpdate()->findOrFail($order->id);
                if (! in_array($order->status, [InventoryOrderTrackingStatus::PENDING, InventoryOrderTrackingStatus::APPROVED], true)) {
                    return to_route('vap-inventory.orders.show', $order)->with('error', 'O estado actual do pedido já não permite alterações.');
                }
            } else {
                $order->fill(['lab_id' => $labId, 'user_id' => $userId, 'order_year' => now()->year]);
            }

            $supplier = InventoryItemSupplier::query()->lockForUpdate()->findOrFail($data['supplier_id']);
            $assessment = $supplier->assessments()->where('lab_id', $labId)
                ->latest('assessment_date')->latest('id')->lockForUpdate()->first();
            if ($assessment && (in_array($assessment->status, ['rejected', 'suspended'], true)
                || ($assessment->risk_level === 'critical' && ! $assessment->approved_supplier))) {
                $message = 'O fornecedor está bloqueado ou tem risco crítico sem aprovação. Reveja a avaliação antes de emitir o pedido.';

                return back()->withInput()->withErrors(['supplier_id' => $message])->with('error', $message);
            }

            $lines = $editing ? $order->items()->lockForUpdate()->get()->keyBy('id') : collect();
            if ($lines->contains(fn (InventoryOrderDetail $line): bool => InventoryQuantity::compare($line->received_qty, 0) > 0)) {
                throw ValidationException::withMessages(['order_items' => 'O pedido tem recepções registadas. Não é possível alterar as linhas.']);
            }
            $currency = $data['currency'] ?? $order->currency ?? $supplier->currency ?? 'AOA';
            $previousStatus = $order->status;
            $order->fill([
                'date' => $data['date'],
                'supplier_id' => $supplier->id,
                'status' => $data['status'],
                'obs' => $data['obs'] ?? null,
                'currency' => $currency,
            ]);
            if (! $order->save()) {
                throw ValidationException::withMessages(['order_items' => 'Não foi possível guardar o pedido.']);
            }

            $items = InventoryItem::forLaboratory($labId)->active()->whereNotNull('unit_id')
                ->whereIn('id', array_column($data['order_items'], 'item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $warehouses = InventoryItemWarehouse::where('lab_id', $labId)->active()
                ->whereIn('id', array_column($data['order_items'], 'warehouse_id'))->orderBy('id')->lockForUpdate()->pluck('id')->flip();

            foreach ($data['order_items'] as $index => $values) {
                $item = $items->get($values['item_id']);
                if (! $item || ! $warehouses->has($values['warehouse_id'])) {
                    throw ValidationException::withMessages(["order_items.$index.item_id" => 'O artigo ou armazém já não está disponível.']);
                }
                $line = isset($values['id']) ? $lines->pull($values['id']) : $order->items()->make();
                if (! $line) {
                    throw ValidationException::withMessages(["order_items.$index.id" => 'A linha já foi alterada. Reabra o pedido.']);
                }

                $line->fill([
                    'item_id' => $item->id,
                    'qty' => $values['qty'],
                    'unit_price' => $values['unit_price'],
                    'warehouse_id' => $values['warehouse_id'],
                    'expected_date' => $values['expected_date'] ?? null,
                    'actual_date' => $values['actual_date'] ?? $line->actual_date,
                    'status' => $order->status === InventoryOrderTrackingStatus::CANCELLED
                        ? InventoryOrderItemStatus::CANCELLED
                        : ($line->status ?? $values['status'] ?? InventoryOrderItemStatus::PENDING),
                    'currency' => $currency,
                ]);
                $priceChanged = ! $line->exists || $line->isDirty(['item_id', 'unit_price']);
                if (! $line->save() || ($priceChanged && ! $item->update(['last_purchase_price' => $line->unit_price]))) {
                    throw ValidationException::withMessages(["order_items.$index.item_id" => 'Não foi possível guardar o artigo. O pedido não foi alterado.']);
                }
            }
            foreach ($lines as $line) {
                if (! $line->delete()) {
                    throw ValidationException::withMessages(['order_items' => 'Não foi possível retirar o artigo.']);
                }
            }

            $order->total_amount = $order->items()->sum('total_price');
            if (! $order->save()) {
                throw ValidationException::withMessages(['order_items' => 'Não foi possível confirmar o total do pedido.']);
            }
            $this->mutationAccess->operator($userId, $labId, $permission);

            if ($editing && $previousStatus !== $order->status) {
                InventoryOrderUpdatedEvent::dispatch($order);
            }
            $response = to_route('vap-inventory.orders.show', $order)
                ->with('success', $editing ? 'Pedido de compra actualizado.' : 'Pedido de compra criado.');
            $warning = match (true) {
                ! $assessment => 'O fornecedor não tem avaliação formal. Registe uma avaliação.',
                $assessment->next_review_at?->isBefore(today()) => 'A avaliação do fornecedor está vencida e deve ser revista.',
                $assessment->status === 'conditional', $assessment->risk_level === 'high' => 'O fornecedor requer acompanhamento reforçado.',
                default => null,
            };

            return $warning ? $response->with('warning', $warning) : $response;
        });
    }

    private function ensureOwnedOrder(InventoryOrder $order): void
    {
        abort_unless($order->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }

    private function supplierOptions()
    {
        return InventoryItemSupplier::query()
            ->active()
            ->with(['assessments' => function ($query) {
                $query->where('lab_id', $this->laboratoryAccess->activeLabId())->latest('assessment_date')->latest('id');
            }])
            ->get(['id', 'name', 'address', 'currency'])
            ->map(function (InventoryItemSupplier $supplier) {
                $latestAssessment = $supplier->assessments->first();

                return [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                    'address' => $supplier->address,
                    'currency' => $supplier->currency,
                    'latest_assessment' => $latestAssessment ? [
                        'id' => $latestAssessment->id,
                        'status' => $latestAssessment->status,
                        'risk_level' => $latestAssessment->risk_level,
                        'total_score' => $latestAssessment->total_score,
                        'approved_supplier' => $latestAssessment->approved_supplier,
                        'next_review_at' => $latestAssessment->next_review_at?->toDateString(),
                    ] : null,
                ];
            })
            ->values();
    }

    private function decorateSupplierWithAssessment(?InventoryItemSupplier $supplier): ?InventoryItemSupplier
    {
        if ($supplier === null) {
            return null;
        }

        $latestAssessment = $supplier->relationLoaded('assessments')
            ? $supplier->assessments->where('lab_id', $this->laboratoryAccess->activeLabId())->sortByDesc('assessment_date')->first()
            : $supplier->assessments()->where('lab_id', $this->laboratoryAccess->activeLabId())->latest('assessment_date')->latest('id')->first();

        $supplier->setAttribute('latest_assessment', $latestAssessment ? [
            'id' => $latestAssessment->id,
            'status' => $latestAssessment->status,
            'risk_level' => $latestAssessment->risk_level,
            'total_score' => $latestAssessment->total_score,
            'approved_supplier' => (bool) $latestAssessment->approved_supplier,
            'next_review_at' => $latestAssessment->next_review_at?->toDateString(),
        ] : null);

        return $supplier;
    }

    public function lookup(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('view_iorders'), 403);
        $query = $request->validate(['q' => ['nullable', 'string', 'max:255']])['q'] ?? '';
        if ($query === '') {
            return response()->json([]);
        }

        return response()->json(InventoryOrder::forLaboratory($this->laboratoryAccess->activeLabId())
            ->where(fn ($orders) => $orders->whereRaw('CAST(date AS TEXT) ILIKE ?', ['%'.$query.'%'])
                ->orWhere('reference', 'ilike', '%'.$query.'%'))
            ->orderByDesc('date')->get(['id', 'date', 'reference', 'supplier_id', 'status', 'seq']));
    }

    public function archive(Request $request): RedirectResponse
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $restore = $request->routeIs('*.restore');
        $permission = $restore ? 'restore_iorders' : 'delete_iorders';
        abort_if($request->session()->has('impersonate') || ! $request->user()->can($permission), 403);
        $ids = $request->route('order') !== null
            ? [$request->route('order')]
            : $request->validate(['recordIds' => ['required', 'array', 'min:1'], 'recordIds.*' => ['integer', 'distinct']])['recordIds'];

        if ($request->isMethod('get')) {
            InventoryOrder::forLaboratory($labId)->withTrashed()->findOrFail($ids);

            return to_route('vap-inventory.orders.index', ['archived' => (int) $restore]);
        }

        return DB::transaction(function () use ($request, $labId, $permission, $restore, $ids): RedirectResponse {
            $this->mutationAccess->operator($request->user()->id, $labId, $permission);
            $orders = InventoryOrder::forLaboratory($labId)->when($restore, fn ($query) => $query->onlyTrashed())
                ->orderBy('id')->lockForUpdate()->findOrFail($ids);
            foreach ($orders as $order) {
                if (! $restore && (! in_array($order->status, [InventoryOrderTrackingStatus::PENDING, InventoryOrderTrackingStatus::CANCELLED], true)
                    || $order->items()->where('received_qty', '>', 0)->exists())) {
                    throw ValidationException::withMessages(['order' => 'Só pode arquivar pedidos pendentes ou cancelados sem recepções.']);
                }
                if (! ($restore ? $order->restore() : $order->delete())) {
                    throw ValidationException::withMessages(['order' => 'Não foi possível actualizar o arquivo.']);
                }
            }

            return to_route('vap-inventory.orders.index', ['archived' => (int) $restore])
                ->with('success', $restore ? 'Pedido restaurado.' : 'Pedido arquivado.');
        });
    }

    public function receive(Request $request, InventoryOrder $order)
    {
        $this->ensureOwnedOrder($order);
        abort_if($request->hasSession() && $request->session()->has('impersonate'), 403);
        $receipt = $request->validate([
            'request_id' => ['required', 'uuid'],
            'items' => 'required|array|min:1',
            'items.*.id' => ['required', 'integer', 'distinct', Rule::exists('i_order_details', 'id')->where('order_id', $order->id)->whereNull('deleted_at')],
            'items.*.received_qty' => 'required|numeric|decimal:0,4|min:0.0001',
            'items.*.unit_price' => 'nullable|numeric|min:0|decimal:0,4',
            'receive_date' => 'required|date',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:500',
            'register_non_conformity' => 'nullable|boolean',
            'non_conformity_title' => 'nullable|string|max:255|required_if:register_non_conformity,true',
            'non_conformity_description' => 'nullable|string|required_if:register_non_conformity,true',
            'non_conformity_severity' => 'nullable|in:low,medium,high,critical',
        ]);

        if ($request->boolean('register_non_conformity') && ! $this->nonConformitiesAvailable()) {
            throw ValidationException::withMessages([
                'register_non_conformity' => 'O registo de não conformidades está indisponível. A recepção não foi alterada.',
            ]);
        }

        DB::beginTransaction();

        try {
            $this->authorizeReceiving($request, (int) $order->lab_id);
            $order = InventoryOrder::query()->where('lab_id', $order->lab_id)->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode($receipt, JSON_THROW_ON_ERROR));
            $history = $order->receipt_history ?? [];
            $previous = collect($history)->firstWhere('request_id', $receipt['request_id']);
            if ($previous !== null) {
                if ($previous['actor_id'] !== $request->user()->id || ! hash_equals($previous['fingerprint'], $fingerprint)) {
                    throw ValidationException::withMessages(['request_id' => 'Esta referência de recepção já foi usada com outros dados. Confirme o estado do pedido.']);
                }
                $this->authorizeReceiving($request, (int) $order->lab_id);
                DB::commit();

                return redirect()->route('vap-inventory.orders.show', $order->id)
                    ->with('success', 'Esta recepção já foi registada. As quantidades não foram repetidas.');
            }
            if (! in_array($order->status, [InventoryOrderTrackingStatus::ORDERED, InventoryOrderTrackingStatus::PARTIALLY_RECEIVED], true)) {
                throw ValidationException::withMessages(['items' => 'Este pedido já não pode ser recepcionado.']);
            }
            $orderItems = $order->items()->whereKey(array_column($request->items, 'id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($orderItems->count() !== count($request->items)) {
                throw ValidationException::withMessages(['items' => 'Um item do pedido já não está disponível. Actualize a página.']);
            }
            $materials = InventoryItem::forLaboratory($order->lab_id)
                ->whereKey($orderItems->pluck('item_id'))->whereNotNull('unit_id')
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $warehouses = InventoryItemWarehouse::query()->where('lab_id', $order->lab_id)
                ->whereKey($orderItems->pluck('warehouse_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($orderItems as $orderItem) {
                if (! $materials->has($orderItem->item_id) || ! $warehouses->has($orderItem->warehouse_id)) {
                    throw ValidationException::withMessages(['items' => 'Um material ou armazém já não está disponível neste laboratório. A recepção não foi alterada.']);
                }
                $orderItem->setRelation('item', $materials->get($orderItem->item_id));
                $orderItem->setRelation('warehouse', $warehouses->get($orderItem->warehouse_id));
            }
            $receivedItems = [];

            foreach ($request->items as $itemData) {
                $orderItem = $orderItems->get($itemData['id']);

                // Use provided unit price or fallback to order price
                $unitPrice = $itemData['unit_price'] ?? $orderItem->unit_price;

                // Check if quantity is valid
                $alreadyReceived = $this->getReceivedQuantity($orderItem);
                $newReceivedQty = InventoryQuantity::fromScaled(InventoryQuantity::toScaled($itemData['received_qty']));
                $totalReceived = InventoryQuantity::add($alreadyReceived, $newReceivedQty);

                if (InventoryQuantity::compare($totalReceived, $orderItem->qty) > 0) {
                    throw ValidationException::withMessages(['items' => "A quantidade excede a encomendada para {$orderItem->item->name}."]);
                }

                // Update inventory stock with cost
                $this->updateInventoryStock($orderItem, $newReceivedQty, $unitPrice, $request->receive_date, $request->reason, $request->notes);

                // Calculate new total received quantity
                $newTotalReceived = $totalReceived;

                // Update item's received_qty field
                $orderItem->received_qty = $newTotalReceived;

                // Update item status based on received quantity
                if (InventoryQuantity::compare($newTotalReceived, $orderItem->qty) >= 0) {
                    $orderItem->status = InventoryOrderItemStatus::RECEIVED;
                    $orderItem->actual_date = $request->receive_date;
                } elseif (InventoryQuantity::compare($newTotalReceived, '0') > 0) {
                    $orderItem->status = InventoryOrderItemStatus::PARTIALLY_RECEIVED;
                    $orderItem->actual_date = $request->receive_date;
                }

                if (! $orderItem->save()) {
                    throw new \RuntimeException('Receipt line persistence was rejected.');
                }

                // Update item's last purchase price if different
                if ($unitPrice != $orderItem->unit_price) {
                    $this->updateItemPurchasePrice($orderItem->item_id, $unitPrice);
                }

                $receivedItems[] = [
                    'order_item' => $orderItem->fresh(['item', 'warehouse']),
                    'received_qty' => $newReceivedQty,
                    'unit_price' => $unitPrice,
                    'already_received' => $alreadyReceived,
                ];
            }

            // Update overall order status
            $this->updateOrderStatus($order);

            $createdNonConformity = null;

            if ($request->boolean('register_non_conformity')) {
                $createdNonConformity = $this->createReceivingNonConformity(
                    $order->fresh(['supplier']),
                    $receivedItems,
                    $request
                );
            }

            $history[] = [
                'request_id' => $receipt['request_id'],
                'fingerprint' => $fingerprint,
                'actor_id' => $request->user()->id,
                'recorded_at' => now()->toIso8601String(),
                'non_conformity_id' => $createdNonConformity?->id,
            ];
            $order->receipt_history = $history;
            if (! $order->save()) {
                throw new \RuntimeException('Receipt replay evidence persistence was rejected.');
            }

            $this->authorizeReceiving($request, (int) $order->lab_id);
            DB::commit();

            $response = redirect()->route('vap-inventory.orders.show', $order->id)
                ->with('success', 'Artigos do pedido recepcionados com sucesso.');

            if ($createdNonConformity !== null) {
                $response->with('warning', 'Foi registada uma não conformidade de recepção: '.$createdNonConformity->nc_number.'.');
            }

            return $response;
        } catch (ValidationException|AuthorizationException $e) {
            DB::rollBack();

            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            throw ValidationException::withMessages([
                'items' => 'Não foi possível registar a recepção dos itens do pedido.',
            ]);
        }
    }

    private function authorizeReceiving(Request $request, int $labId): void
    {
        $this->mutationAccess->operator($request->user()->id, $labId, 'edit_iorders');
        if ($request->boolean('register_non_conformity')) {
            $this->mutationAccess->operator($request->user()->id, $labId, 'add_occurrences');
        }
    }

    /** @return array{create: bool, archive: bool, restore: bool, receive: bool, register_non_conformity: bool} */
    private function receivingAbilities(): array
    {
        $user = request()->user();

        $writable = ! request()->session()->has('impersonate');

        return [
            'create' => $writable && $user->can('add_iorders'),
            'archive' => $writable && $user->can('delete_iorders'),
            'restore' => $writable && $user->can('restore_iorders'),
            'receive' => $writable && $user->can('edit_iorders'),
            'register_non_conformity' => $writable && $user->can('edit_iorders') && $user->can('add_occurrences')];
    }

    public function cancel(InventoryOrder $order): RedirectResponse
    {
        $this->ensureOwnedOrder($order);
        abort_if(request()->session()->has('impersonate'), 403);

        return DB::transaction(function () use ($order): RedirectResponse {
            $this->mutationAccess->operator(auth()->id(), $order->lab_id, 'edit_iorders');
            $order = InventoryOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, [
                InventoryOrderTrackingStatus::PENDING,
                InventoryOrderTrackingStatus::APPROVED,
                InventoryOrderTrackingStatus::ORDERED,
            ], true)) {
                return redirect()->route('vap-inventory.orders.show', $order->id)
                    ->with('error', 'Apenas os pedidos pendentes, aprovados ou encomendados podem ser cancelados.');
            }

            $items = $order->items()->lockForUpdate()->get();

            if ($items->contains(fn (InventoryOrderDetail $item): bool => InventoryQuantity::compare($this->getReceivedQuantity($item), '0') > 0)) {
                return redirect()->route('vap-inventory.orders.show', $order->id)
                    ->with('error', 'Não é possível cancelar um pedido com artigos já recebidos.');
            }

            if (! $order->update(['status' => InventoryOrderTrackingStatus::CANCELLED])) {
                throw ValidationException::withMessages(['order' => 'Não foi possível cancelar o pedido.']);
            }
            $order->items()->update(['status' => InventoryOrderItemStatus::CANCELLED]);
            InventoryOrderUpdatedEvent::dispatch($order);

            return redirect()->route('vap-inventory.orders.show', $order->id)
                ->with('success', 'Pedido cancelado com sucesso.');
        });
    }

    /** Get the quantity recorded by the canonical receiving action. */
    private function getReceivedQuantity(InventoryOrderDetail $orderItem): string
    {
        return InventoryQuantity::fromScaled(max(0, InventoryQuantity::toScaled($orderItem->received_qty ?? '0')));
    }

    /**
     * Update inventory stock for received items.
     */
    private function updateInventoryStock(InventoryOrderDetail $orderItem, $receivedQty, $unitPrice, $receiveDate, $reason = null, $notes = null)
    {
        // Get or create inventory record
        $inventory = Inventory::where('item_id', $orderItem->item_id)
            ->where('warehouse_id', $orderItem->warehouse_id)
            ->first();

        if (! $inventory) {
            $inventory = Inventory::create([
                'item_id' => $orderItem->item_id,
                'warehouse_id' => $orderItem->warehouse_id,
                'qty_available' => 0,
                'min_stock_level' => 0,
                'reorder_point' => 0,
                'status' => 'AVAILABLE',
            ]);
            if (! $inventory->exists) {
                throw new \RuntimeException('Receipt stock creation was rejected.');
            }
        }

        // Get receipt transaction type
        $receiptType = InventoryTransactionType::where('code', 'RECEIPT')->first();

        if (! $receiptType) {
            $receiptType = InventoryTransactionType::create([
                'name' => 'Recepção',
                'code' => 'RECEIPT',
                'description' => 'Recepção de existências provenientes de pedidos de compra',
            ]);
            if (! $receiptType->exists) {
                throw new \RuntimeException('Receipt transaction type creation was rejected.');
            }
        }

        // Calculate total cost
        $totalCost = $unitPrice * $receivedQty;

        // Create transaction record with cost
        $movement = InventoryTransaction::create([
            'inventory_id' => $inventory->id,
            'user_id' => auth()->id(),
            'warehouse_id' => $orderItem->warehouse_id,
            'item_id' => $orderItem->item_id,
            'type_id' => $receiptType->id,
            'qty' => $receivedQty,
            'reason' => $reason ?: 'Recepção do pedido',
            'notes' => $notes ?: "Recebidas {$receivedQty} unidades do pedido #{$orderItem->order->reference}, ao preço unitário de {$unitPrice} {$orderItem->currency} (total: {$totalCost})",
            'created_at' => $receiveDate,
            'updated_at' => $receiveDate,
        ]);
        if (! $movement->exists) {
            throw new \RuntimeException('Receipt ledger persistence was rejected.');
        }

        // Update inventory quantity
        if ($inventory->increment('qty_available', $receivedQty) !== 1) {
            throw new \RuntimeException('Receipt stock increment was rejected.');
        }
    }

    /**
     * @param  array<int, array{order_item: InventoryOrderDetail, received_qty: int|float|string, unit_price: int|float|string|null, already_received: string}>  $receivedItems
     */
    private function createReceivingNonConformity(InventoryOrder $order, array $receivedItems, Request $request): VAPNonConformity
    {
        $user = $request->user();
        $departmentId = collect($receivedItems)
            ->map(fn (array $entry) => $entry['order_item']->item?->department_id)
            ->filter()
            ->first();

        if ($departmentId === null && method_exists($user, 'departments')) {
            $departmentId = $user->departments()->value('departments.id');
        }

        $lines = collect($receivedItems)->map(function (array $entry): string {
            $item = $entry['order_item']->item;
            $warehouse = $entry['order_item']->warehouse;

            return sprintf(
                '- %s | recepcionado: %s | total pedido: %s | já recebido antes: %s | armazém: %s',
                $item?->name ?? 'Item desconhecido',
                $entry['received_qty'],
                $entry['order_item']->qty,
                $entry['already_received'],
                $warehouse?->name ?? 'N/D'
            );
        })->implode("\n");

        $description = trim((string) $request->string('non_conformity_description'));
        $notes = trim((string) $request->string('notes'));
        $reason = trim((string) $request->string('reason'));
        $severity = $request->input('non_conformity_severity', 'medium');

        $nonConformity = VAPNonConformity::query()->create([
            'lab_id' => $order->lab_id,
            'department_id' => $departmentId,
            'nc_number' => (new VAPNonConformity)->generateNcNumber((int) $order->lab_id),
            'title' => trim((string) $request->string('non_conformity_title')),
            'description' => trim($description."\n\nContexto da recepção:\n".$lines),
            'status' => 'opened',
            'severity' => $severity,
            'category' => 'quality',
            'batch_number' => $order->reference ?: (string) $order->seq,
            'reported_by' => $user?->name ?? 'Sistema',
            'reported_by_id' => $user?->id,
            'reported_at' => $request->input('receive_date', now()->toDateString()),
            'due_date' => now()->addDays(in_array($severity, ['high', 'critical'], true) ? 7 : 14),
            'occurrence_area' => 'procurement_receipt',
            'comments' => trim(collect([$reason !== '' ? 'Motivo: '.$reason : null, $notes !== '' ? 'Observações: '.$notes : null])->filter()->implode("\n")),
            'evidence' => json_encode([
                'order_id' => $order->id,
                'order_reference' => $order->reference,
                'supplier_id' => $order->supplier_id,
                'supplier_name' => $order->supplier?->name,
                'receive_date' => $request->input('receive_date'),
                'items' => collect($receivedItems)->map(fn (array $entry) => [
                    'order_item_id' => $entry['order_item']->id,
                    'inventory_item_id' => $entry['order_item']->item_id,
                    'warehouse_id' => $entry['order_item']->warehouse_id,
                    'received_qty' => (float) $entry['received_qty'],
                    'ordered_qty' => (float) $entry['order_item']->qty,
                    'unit_price' => $entry['unit_price'] !== null ? (float) $entry['unit_price'] : null,
                ])->values()->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (! $nonConformity->exists) {
            throw new \RuntimeException('Receipt nonconformity persistence was rejected.');
        }

        return $nonConformity;
    }

    /**
     * @return array<int, array{count:int,open_count:int,latest_severity:?string,latest_status:?string}>
     */
    private function receptionNonConformityLookup(Collection $orderIds, bool $nonConformitiesAvailable): array
    {
        $orderIds = $orderIds->filter()->unique()->values();

        if ($orderIds->isEmpty() || ! $nonConformitiesAvailable) {
            return [];
        }

        $records = VAPNonConformity::query()
            ->where('lab_id', $this->laboratoryAccess->activeLabId())
            ->where('occurrence_area', 'procurement_receipt')
            ->where(function ($query) use ($orderIds) {
                foreach ($orderIds as $orderId) {
                    $query->orWhere('evidence', 'like', '%"order_id":'.$orderId.'%');
                }
            })
            ->orderByDesc('reported_at')
            ->get(['id', 'status', 'severity', 'evidence', 'reported_at']);

        $grouped = [];

        foreach ($records as $record) {
            $evidence = json_decode((string) $record->evidence, true);
            $orderId = (int) data_get($evidence, 'order_id');

            if ($orderId === 0) {
                continue;
            }

            if (! isset($grouped[$orderId])) {
                $grouped[$orderId] = [
                    'count' => 0,
                    'open_count' => 0,
                    'latest_severity' => $record->severity,
                    'latest_status' => $record->status,
                ];
            }

            $grouped[$orderId]['count']++;

            if (! in_array($record->status, ['closed', 'resolved'], true)) {
                $grouped[$orderId]['open_count']++;
            }
        }

        return $grouped;
    }

    private function nonConformitiesAvailable(): bool
    {
        return Schema::hasTable('v_non_conformities');
    }

    /**
     * Update item's last purchase price.
     */
    private function updateItemPurchasePrice($itemId, $unitPrice)
    {
        $item = InventoryItem::forLaboratory($this->laboratoryAccess->activeLabId())->find($itemId);
        if ($item) {
            if (! $item->update([
                'last_purchase_price' => $unitPrice,
            ])) {
                throw new \RuntimeException('Purchase price persistence was rejected.');
            }
        }
    }

    /**
     * Update overall order status based on items.
     */
    private function updateOrderStatus(InventoryOrder $order)
    {
        $items = $order->items()->with('item')->get();

        if ($items->count() === 0) {
            if (! $order->update(['status' => InventoryOrderTrackingStatus::CANCELLED])) {
                throw new \RuntimeException('Order status persistence was rejected.');
            }

            return;
        }

        $allReceived = true;
        $allCancelled = true;
        $anyPartiallyReceived = false;
        $anyReceived = false;

        foreach ($items as $item) {
            $receivedQty = $item->received_qty ?? $this->getReceivedQuantity($item);

            // Update item status based on received quantity
            if (InventoryQuantity::compare($receivedQty, $item->qty) >= 0) {
                $item->status = InventoryOrderItemStatus::RECEIVED;
                $anyReceived = true;
                $allCancelled = false;
            } elseif (InventoryQuantity::compare($receivedQty, '0') > 0) {
                $item->status = InventoryOrderItemStatus::PARTIALLY_RECEIVED;
                $anyPartiallyReceived = true;
                $anyReceived = true;
                $allReceived = false;
                $allCancelled = false;
            } elseif ($item->status === InventoryOrderItemStatus::CANCELLED) {
                $allReceived = false;
            } else {
                $allReceived = false;
                $allCancelled = false;
            }

            if (! $item->save()) {
                throw new \RuntimeException('Order line status persistence was rejected.');
            }
        }

        // Determine order status
        if ($allReceived) {
            $order->status = InventoryOrderTrackingStatus::RECEIVED;
        } elseif ($allCancelled) {
            $order->status = InventoryOrderTrackingStatus::CANCELLED;
        } elseif ($anyPartiallyReceived || $anyReceived) {
            $order->status = InventoryOrderTrackingStatus::PARTIALLY_RECEIVED;
        }
        // If no items have been received, status remains as set by user

        if (! $order->save()) {
            throw new \RuntimeException('Order status persistence was rejected.');
        }
    }

    public function exportPdf(InventoryOrder $order)
    {
        $this->ensureOwnedOrder($order);
        abort_unless(auth()->user()->can('view_iorders'), 403);
        // Load the order with all necessary relationships
        $order->load([
            'supplier',
            'user',
            'items' => function ($query) {
                $query->with(['item.unit', 'warehouse']);
            },
        ]);

        // Calculate received quantity for each item
        $order->items->each(function ($item) {
            $item->received_qty = $this->getReceivedQuantity($item);
            $item->pending_qty = InventoryQuantity::subtract($item->qty, $item->received_qty);
        });

        // Count lines; adding quantities with different units has no meaning.
        $totalItems = $order->items->count();
        $receivedLineCount = $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', '0') > 0)->count();
        $pendingLineCount = $order->items->filter(fn ($item): bool => InventoryQuantity::compare($item->received_qty ?? '0', $item->qty) < 0)->count();
        $totalAmount = $order->items->sum('total_price');

        // Format dates
        $orderDate = $order->date ? Carbon::parse($order->date)->format('d/m/Y') : 'N/A';
        $createdDate = $order->created_at ? Carbon::parse($order->created_at)->format('d/m/Y H:i') : 'N/A';

        // Status mapping for display
        $statusMap = [
            'PENDING' => 'Pendente',
            'APPROVED' => 'Aprovado',
            'ORDERED' => 'Pedido',
            'PARTIALLY_RECEIVED' => 'Recebido Parcialmente',
            'RECEIVED' => 'Recebido',
            'CANCELLED' => 'Cancelado',
        ];
        $orderStatusValue = $order->status instanceof \BackedEnum ? $order->status->value : (string) $order->status;
        $orderStatus = $statusMap[$orderStatusValue] ?? ($orderStatusValue ?: 'N/A');

        // Prepare data for PDF
        $data = [
            'order' => $order,
            'orderDate' => $orderDate,
            'createdDate' => $createdDate,
            'orderStatus' => $orderStatus,
            'totalItems' => $totalItems,
            'receivedLineCount' => $receivedLineCount,
            'pendingLineCount' => $pendingLineCount,
            'totalAmount' => $totalAmount,
            'companyName' => config('app.name', 'LIMS System'),
            'companyAddress' => config('app.address', ''),
            'companyPhone' => config('app.phone', ''),
            'companyEmail' => config('app.email', ''),
            'printedDate' => now()->format('d/m/Y H:i'),
            'printedBy' => auth()->user()->name ?? 'System',
        ];

        // Generate PDF
        $pdf = PDF::loadView('exports.order', $data);

        // Set PDF options
        // $pdf->setOption('default_font', 'dejavusans'); // Supports UTF-8
        // $pdf->setOption('margin_top', 20);
        // $pdf->setOption('margin_bottom', 20);
        // $pdf->setOption('margin_left', 15);
        // $pdf->setOption('margin_right', 15);

        // Download PDF with a filename
        $filename = 'Pedido_'.($order->seq ?? $order->id).'_'.now()->format('Ymd_His').'.pdf';

        return PdfResponse::inline($pdf, $filename);
    }
}
