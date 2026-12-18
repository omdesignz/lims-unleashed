<?php

namespace App\Http\Controllers;

use App\Http\Requests\WarehouseLookupRequest;
use App\Http\Requests\WarehousePasswordRequest;
use App\Http\Requests\WarehouseRequest;
use App\Http\Resources\WarehouseLookupResource;
use App\Http\Resources\WarehouseResource;
use App\Models\Customer;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WarehouseController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): Response
    {
        abort_unless(auth()->user()->can('view_warehouses'), 403);
        $search = request()->string('search')->trim()->toString();
        $archived = request()->input('filter') === 'trashed';
        $sites = Warehouse::with('customer.category')
            ->when($archived, fn (Builder $query) => $query->onlyTrashed())
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $fields) => $fields
                ->whereLike('name', "%{$search}%")->orWhereLike('code', "%{$search}%")
                ->orWhereLike('email', "%{$search}%")->orWhereLike('address', "%{$search}%")
                ->orWhereHas('customer', fn (Builder $customer) => $customer->whereLike('name', "%{$search}%"))))
            ->latest()->orderByDesc('id')->paginate(10)->withQueryString();

        return Inertia::render('Warehouses/Index', [
            'record' => WarehouseResource::collection($sites),
            'model' => Warehouse::MENU_NAME,
            'query' => ['search' => $search, 'filter' => $archived ? 'trashed' : null],
        ]);
    }

    public function create(): Response
    {
        abort_unless(auth()->user()->can('add_warehouses'), 403);

        return $this->index()->with('openCreate', true);
    }

    public function save(WarehouseRequest $request, ?int $id = null): RedirectResponse
    {
        DB::transaction(function () use ($request, $id): void {
            $customer = Customer::query()->lockForUpdate()->findOrFail($request->validated('customer_id'));
            $site = $id ? Warehouse::query()->lockForUpdate()->findOrFail($id) : new Warehouse;
            if ($site->exists && (int) $site->customer_id !== $customer->id) {
                throw ValidationException::withMessages(['customer_id' => 'Este local já pertence a outra conta. Crie um local para o novo cliente.']);
            }

            $site->fill($request->validated());
            if ($site->exists && $site->isDirty('email')) {
                $site->email_verified_at = null;
                $site->setRememberToken(null);
            }
            abort_unless($site->save(), 409);
        });

        return back()->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans($id ? 'gestlab.toasts.record_successfully_updated' : 'gestlab.toasts.record_successfully_created'),
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id, SampleLaboratoryAccess $laboratory): Response
    {
        abort_if(! auth()->user()->can('view_warehouses'), 403, '');

        $warehouseId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($warehouseId === false, 404);

        $labId = $laboratory->activeLabId();
        $warehouse = Warehouse::query()
            ->with('customer.category')
            ->findOrFail($warehouseId);
        $samples = VAPSampleEntry::query()
            ->where('lab_id', $labId)
            ->where('warehouse_id', $warehouse->id)
            ->where('customer_id', $warehouse->customer_id);

        return Inertia::render('Warehouses/Show', [
            'record' => WarehouseResource::make($warehouse),
            'siteState' => [
                'summary' => [
                    'total_samples' => (clone $samples)->count(),
                    'samples_in_progress' => (clone $samples)
                        ->whereIn('status', ['POR_INICIAR', 'EN_PROGRESO', 'EN_PAUSA'])
                        ->count(),
                    'completed_samples' => (clone $samples)->where('status', 'COMPLETADO')->count(),
                ],
                'recent_samples' => (clone $samples)
                    ->orderByDesc('received_at')
                    ->orderByDesc('id')
                    ->limit(5)
                    ->get(['id', 'code', 'name', 'status', 'received_at', 'analysis_end_date'])
                    ->map(fn (VAPSampleEntry $sample): array => [
                        'id' => $sample->id,
                        'code' => $sample->code,
                        'name' => $sample->name,
                        'status' => $sample->status,
                        'received_at' => optional($sample->received_at)?->toIso8601String(),
                        'analysis_end_date' => optional($sample->analysis_end_date)?->toIso8601String(),
                    ]),
            ],
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        abort_if(! auth()->user()->can('edit_warehouses'), 403, '');

        // Find the record
        $record = Warehouse::with('customer.category')->findOrFail($id);

        return $this->index()->with('initialRecord', WarehouseResource::make($record));
    }

    /**
     * Update the specified resource in storage.
     */
    public function setPass(WarehousePasswordRequest $request, string $id, SampleLaboratoryAccess $laboratory)
    {
        abort_unless($request->user()?->can('edit_warehouses'), 403);
        $laboratory->activeLabId();
        $warehouseId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($warehouseId === false, 404);

        DB::transaction(function () use ($request, $warehouseId): void {

            Warehouse::findOrFail($warehouseId)->forceFill([
                'password' => Hash::make($request->password),
            ])->save();

        });

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_updated'),
            ],
        ]);
    }

    public function sendPasswordReset(Warehouse $warehouse, SampleLaboratoryAccess $laboratory)
    {
        abort_if(! auth()->user()->can('edit_warehouses'), 403, '');
        $laboratory->activeLabId();

        if (! $warehouse->email) {
            return redirect()->back()->withErrors([
                'email' => trans('gestlab.general.labels.warehouses.email_required_for_password_reset'),
            ]);
        }

        $status = Password::broker('warehouses')->sendResetLink([
            'email' => $warehouse->email,
        ]);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans($status),
            ],
        ]);
    }

    public function archive(): RedirectResponse
    {
        $restore = request()->isMethod('patch');
        $operator = request()->user();
        abort_unless($operator->can($restore ? 'restore_warehouses' : 'delete_warehouses'), 403);
        $ids = request()->validate([
            'recordIds' => ['required', 'array', 'list', 'min:1'],
            'recordIds.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])['recordIds'];

        DB::transaction(function () use ($ids, $restore, $operator): void {
            $customers = Customer::query()->whereIn('id', Warehouse::withTrashed()
                ->whereKey($ids)->select('customer_id'))->orderBy('id')->lockForUpdate()->get();
            $sites = Warehouse::query()->when($restore, fn (Builder $query) => $query->onlyTrashed())
                ->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            if ($sites->count() !== count($ids) || $sites->pluck('customer_id')->diff($customers->modelKeys())->isNotEmpty()) {
                throw ValidationException::withMessages(['recordIds' => 'A selecção mudou. Actualize a lista antes de continuar.']);
            }

            foreach ($sites as $site) {
                if ($restore) {
                    abort_unless($site->restore(), 409);

                    continue;
                }

                $customer = $customers->find($site->customer_id);
                if ((int) $customer->warehouse_id === $site->id) {
                    if (! $operator->can('edit_customers')) {
                        throw ValidationException::withMessages(['recordIds' => 'Peça a um gestor de clientes que altere o local principal antes de arquivar.']);
                    }
                    abort_unless($customer->update(['warehouse_id' => null]), 409);
                }
                abort_unless($site->delete(), 409);
            }
        });

        return back()->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans($restore ? 'gestlab.toasts.record_successfully_restored' : 'gestlab.toasts.record_successfully_deleted'),
        ]);
    }

    public function getWarehouse(WarehouseLookupRequest $request): JsonResponse
    {
        $customerId = $request->validated('customer_id');
        if ($customerId === null) {
            return response()->json([]);
        }
        $search = $request->validated('q');
        $sites = Warehouse::query()->where('customer_id', $customerId)->whereHas('customer')
            ->when($search !== null && $search !== '', fn (Builder $query): Builder => $query->where(function (Builder $query) use ($search): void {
                $query->where('address', 'ilike', '%'.$search.'%')
                    ->orWhere('name', 'ilike', '%'.$search.'%')->orWhere('code', 'ilike', '%'.$search.'%');
            }))->orderBy('name')->orderBy('id')->limit(5)->get(['id', 'customer_id', 'name', 'address', 'code']);

        return response()->json(WarehouseLookupResource::collection($sites)->resolve($request));
    }
}
