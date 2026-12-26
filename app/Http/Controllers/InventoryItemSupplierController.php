<?php

namespace App\Http\Controllers;

use App\Http\Requests\InventoryItemSupplierRequest;
use App\Http\Resources\InventoryItemSupplierResource;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryOrder;
use App\Models\InventorySupplierAssessment;
use App\Models\MaintenanceTask;
use App\Models\VAPNonConformity;
use App\Services\SampleLaboratoryAccess;
use App\Services\SupplierQualification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class InventoryItemSupplierController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_isuppliers'), 403, '');

        $records = InventoryItemSupplier::query()
            ->when(request()->input('search'), function ($query, $search) {
                $query->where('name', 'ilike', "%{$search}%");
            })
            ->when(request()->input('filter'), function ($query, $filter) {
                if ($filter === 'trashed') {
                    $query->withTrashed();
                }
            })
            ->latest('id')->paginate(10)->withQueryString();
        app(SupplierQualification::class)->decorate($records->getCollection(), app(SampleLaboratoryAccess::class)->activeLabId(), request()->user());

        return Inertia::render('InventoryItemSuppliers/Index', [
            'record' => InventoryItemSupplierResource::collection($records),
            'slideOverEdit' => true,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.isuppliers.name'),
                    'value' => 'name',
                ],
                [
                    'name' => trans('gestlab.general.labels.isuppliers.address'),
                    'value' => 'address',
                ],
            ],
            'model' => InventoryItemSupplier::MENU_NAME,
            'abilities' => method_exists(InventoryItemSupplier::class, 'getAbilities') ? collect(InventoryItemSupplier::ABILITIES)->map(function ($item) {
                return $item.'_'.InventoryItemSupplier::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.InventoryItemSupplier::MENU_NAME;
            }),
            'query' => request()->only(['search', 'trashed']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        abort_if(! auth()->user()->can('add_isuppliers'), 403, '');

        return $this->index()->with('openCreate', true);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(InventoryItemSupplierRequest $request)
    {
        abort_if(! auth()->user()->can('add_isuppliers'), 403, '');

        $supplier = new InventoryItemSupplier($request->safe()->only(['name', 'address']));
        $supplier->qualification_required = true;
        abort_unless($supplier->save(), 409);
        if ($request->boolean('qualify') && $request->user()->can('view_isuppliers')) {
            return to_route('supplier-assessments.show', ['supplier' => $supplier->id, 'prepare' => 1])
                ->with('success', 'Fornecedor registado. Prepare a qualificação neste laboratório.');
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_created'),
            ],
        ]);

    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        abort_if(! auth()->user()->can('edit_isuppliers'), 403, '');

        // Find the record
        $record = InventoryItemSupplier::findOrFail($id);

        return $this->index()->with('initialRecord', InventoryItemSupplierResource::make($record));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(InventoryItemSupplierRequest $request, $id)
    {
        abort_if(! auth()->user()->can('edit_isuppliers'), 403, '');

        // Find the record
        DB::transaction(function () use ($id, $request): void {
            $record = InventoryItemSupplier::lockForUpdate()->findOrFail($id);
            $record->fill($request->safe()->only(['name', 'address']));
            if ($record->isDirty('name')) {
                $record->qualification_required = true;
            }
            abort_unless($record->save(), 409);
        });

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_updated'),
            ],
        ]);
    }

    public function destroy(): RedirectResponse
    {
        return $this->archive(false);
    }

    public function restore(): RedirectResponse
    {
        return $this->archive(true);
    }

    private function archive(bool $restore): RedirectResponse
    {
        abort_if(session()->has('impersonate') || ! request()->user()->can($restore ? 'restore_isuppliers' : 'delete_isuppliers'), 403);
        if ($id = request()->route('supplier')) {
            request()->merge(['recordIds' => [$id]]);
        }
        $ids = request()->validate([
            'recordIds' => ['required', 'array', 'min:1', 'max:100'],
            'recordIds.*' => ['required', 'integer', 'distinct', 'min:1'],
        ])['recordIds'];

        DB::transaction(function () use ($ids, $restore): void {
            $suppliers = InventoryItemSupplier::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($suppliers->count() === count($ids), 404);
            if (! $restore && (InventorySupplierAssessment::whereIn('inventory_item_supplier_id', $ids)
                ->where(fn ($query) => $query->whereIn('phase', InventorySupplierAssessment::WORK)->orWhereIn('action_state', ['open', 'verification']))->exists()
                || MaintenanceTask::whereIn('supplier_id', $ids)->where('executed_by_supplier', true)->where('is_executed', false)->exists()
                || InventoryOrder::whereIn('supplier_id', $ids)->whereNotIn('status', ['RECEIVED', 'COMPLETED', 'CANCELLED', 'CANCELLED_BY_SUPPLIER', 'CANCELLED_BY_USER', 'REJECTED'])->exists()
                || VAPNonConformity::whereIn('qualification_supplier_id', $ids)->where('status', '!=', 'closed')->exists())) {
                throw ValidationException::withMessages(['recordIds' => 'Existem avaliações, medidas, fornecimentos ou não conformidades em curso. Conclua o seguimento antes de arquivar.']);
            }
            foreach ($suppliers as $supplier) {
                if ($restore === $supplier->trashed()) {
                    abort_unless($restore ? $supplier->restore() : $supplier->delete(), 409);
                }
            }
        }, 3);

        return back()->with('success', $restore ? 'Fornecedor restaurado.' : 'Fornecedor arquivado.');
    }

    public function getInventoryItemSupplier()
    {
        if (! request()->filled('q')) {
            return response()->json([]);
        }

        $search = request()->string('q')->toString();

        abort_unless(request()->user()->canAny(['view_isuppliers', 'view_iorders', 'add_iorders', 'edit_iorders', 'add_maintenance_tasks', 'edit_maintenance_tasks']), 403);
        $data = InventoryItemSupplier::query()
            ->select('i_suppliers.*')
            ->where(function ($query) use ($search) {
                $query->where('name', 'ilike', "%{$search}%")
                    ->orWhere('address', 'ilike', "%{$search}%");
            })
            ->orderBy('name')
            ->limit(25)
            ->get();

        return response()->json($data);
    }
}
