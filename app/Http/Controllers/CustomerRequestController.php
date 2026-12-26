<?php

namespace App\Http\Controllers;

use App\Http\Requests\CustomerRequestRequest;
use App\Http\Resources\CustomerRequestResource;
use App\Models\CustomerRequest;
use App\Services\AnalysisCatalogue;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CustomerRequestController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access, private readonly LaboratoryWorkflowMutationAccess $mutationAccess) {}

    /**
     * Display a listing of the resource.
     */
    public function index(): Response
    {
        abort_if(! auth()->user()->can('view_customer_requests'), 403, '');
        $filters = request()->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'filter' => ['nullable', 'string', 'in:trashed,unread,review,correction,receipt,complaints'],
        ]);

        return Inertia::render('CustomerRequests/Index', [
            'record' => CustomerRequestResource::collection(
                CustomerRequest::query()->forLaboratory($this->access->activeLabId())
                    ->with('category', 'customer', 'warehouse')->withInbox(false)
                    ->matchingRequest($filters['search'] ?? null)
                    ->when(in_array($filters['filter'] ?? null, ['review', 'correction', 'receipt'], true),
                        fn (Builder $query): Builder => $query->contactable()->awaitingIntake($filters['filter']))
                    ->when(($filters['filter'] ?? null) === 'complaints', fn (Builder $query): Builder => $query->where('request_type', 'complaint'))
                    ->when(($filters['filter'] ?? null) === 'trashed', fn (Builder $query): Builder => $query->withTrashed())
                    ->when(($filters['filter'] ?? null) === 'unread', fn (Builder $query): Builder => $query->withUnreadMessages(false))
                    ->orderByDesc('unread_messages')->latest('updated_at')->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'invitationCatalogue' => Inertia::optional(function (): array {
                abort_unless(auth()->user()->can('add_customer_requests') && ! session()->has('impersonate'), 403);

                return app(AnalysisCatalogue::class)->options();
            }),
            'slideOverEdit' => true,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.customer_requests.description'),
                    'value' => 'description',
                ],
                [
                    'name' => trans('gestlab.general.labels.customer_requests.category_id'),
                    'value' => 'category',
                ],
                [
                    'name' => trans('gestlab.general.labels.customer_requests.customer_id'),
                    'value' => 'customer',
                ],
                [
                    'name' => trans('gestlab.general.labels.customer_requests.warehouse_id'),
                    'value' => 'warehouse',
                ],
            ],
            'model' => CustomerRequest::MENU_NAME,
            'abilities' => collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.CustomerRequest::MENU_NAME;
            }),
            'query' => $filters,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        abort_if(! auth()->user()->can('add_customer_requests'), 403, '');

        // Get any required data

        // Load form

        return Inertia::render('CustomerRequests/Create', []);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(CustomerRequestRequest $request)
    {
        abort_if(! auth()->user()->can('add_customer_requests'), 403, '');

        DB::transaction(function () use ($request): void {
            $labId = $this->access->activeLabId();
            $this->mutationAccess->operator($request->user()->id, $labId, 'add_customer_requests');
            $record = new CustomerRequest([...$request->validated(), 'lab_id' => $labId]);
            abort_unless($record->save(), 409);
        }, 3);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => 'Registo guardado com êxito',
            ],
        ]);

    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        abort_if(! auth()->user()->can('edit_customer_requests'), 403, '');

        // Find the record
        $record = CustomerRequest::query()->forLaboratory($this->access->activeLabId())->findOrFail($id);

        abort_if($record->isComplaint(), 409, 'Consulte a reclamação no dossier da qualidade.');

        // Return Inertia View with record data
        return Inertia::render('CustomerRequests/Edit', [
            'record' => CustomerRequestResource::make($record),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(CustomerRequestRequest $request, $id)
    {
        abort_if(! auth()->user()->can('edit_customer_requests'), 403, '');

        DB::transaction(function () use ($request, $id): void {
            $labId = $this->access->activeLabId();
            $this->mutationAccess->operator($request->user()->id, $labId, 'edit_customer_requests');
            $record = CustomerRequest::query()->forLaboratory($labId)->lockForUpdate()->findOrFail($id);
            abort_if($record->isComplaint(), 409, 'Trate a reclamação no dossier da qualidade.');
            abort_unless($record->update($request->validated()), 409);
        }, 3);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_updated'),
            ],
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy()
    {
        abort_if(! auth()->user()->can('delete_customer_requests'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array', 'min:1', 'max:100'],
            'recordIds.*' => ['required', 'integer', 'distinct'],
        ]);
        // Find and delete the record
        abort_if(request()->session()->has('impersonate'), 403);
        DB::transaction(function (): void {
            $labId = $this->access->activeLabId();
            $this->mutationAccess->operator(auth()->id(), $labId, 'delete_customer_requests');
            $records = CustomerRequest::query()->forLaboratory($labId)->withTrashed()->lockForUpdate()->findOrFail(request('recordIds'));
            foreach ($records as $record) {
                abort_if($record->isComplaint(), 409, 'As reclamações são conservadas no dossier da qualidade.');
                abort_unless($record->delete(), 409);
            }
        }, 3);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_deleted'),
            ],
        ]);
    }

    /**
     * restore the specified resource from storage.
     */
    public function restore()
    {
        abort_if(! auth()->user()->can('restore_customer_requests'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array', 'min:1', 'max:100'],
            'recordIds.*' => ['required', 'integer', 'distinct'],
        ]);
        // Find and restore the record
        abort_if(request()->session()->has('impersonate'), 403);
        DB::transaction(function (): void {
            $labId = $this->access->activeLabId();
            $this->mutationAccess->operator(auth()->id(), $labId, 'restore_customer_requests');
            $records = CustomerRequest::query()->forLaboratory($labId)->withTrashed()->lockForUpdate()->findOrFail(request('recordIds'));
            foreach ($records as $record) {
                abort_unless($record->restore(), 409);
            }
        }, 3);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getCustomerRequest()
    {
        abort_unless(auth()->user()->can('view_customer_requests'), 403);
        $data = [];

        if (request()->has('q')) {
            $search = request()->q;

            $data = CustomerRequest::query()->forLaboratory($this->access->activeLabId())
                ->select(['id', 'description'])
                ->where('description', 'ilike', "%$search%")
                ->get();
        }

        return response()->json($data);
    }
}
