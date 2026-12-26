<?php

namespace App\Http\Controllers;

use App\Actions\CreateReceipt;
use App\Actions\SetBillingDocumentsArchived;
use App\Actions\UpdateFinancialDocumentObservation;
use App\Http\Requests\FinancialDocumentObservationRequest;
use App\Http\Requests\SetBillingDocumentsArchivedRequest;
use App\Http\Resources\FinancialObservationResource;
use App\Http\Resources\OpenInvoiceOptions;
use App\Http\Resources\ReceiptResource;
use App\Models\PaymentCategory;
use App\Models\Receipt;
use App\Settings\GeneralSettings;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ReportStudioPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReceiptController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_receipts'), 403, '');

        return Inertia::render('Receipts/Index', [
            'record' => ReceiptResource::collection(
                Receipt::query()
                    ->with('warehouse', 'customer')
                    ->withCount('activitiesAsSubject as revision_count')
                    ->withMax('activitiesAsSubject as last_revision_at', 'created_at')
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('rec_no', 'ilike', "%{$search}%");
                    })
                    ->when(request()->input('filter'), function ($query, $filter) {
                        if ($filter === 'trashed') {
                            $query->withTrashed();
                        }
                    })
                    ->latest()
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.receipts.date'),
                    'value' => 'date',
                ],
                [
                    'name' => trans('gestlab.general.labels.receipts.rec_no'),
                    'value' => 'rec_no',
                ],
                [
                    'name' => trans('gestlab.general.labels.receipts.customer_id'),
                    'value' => 'customer',
                ],
                [
                    'name' => trans('gestlab.general.labels.receipts.warehouse_id'),
                    'value' => 'warehouse',
                ],
                [
                    'name' => trans('gestlab.general.labels.receipts.total'),
                    'value' => 'total',
                ],
            ],
            'model' => Receipt::MENU_NAME,
            'abilities' => method_exists(Receipt::class, 'getAbilities') ? collect(Receipt::ABILITIES)->map(function ($item) {
                return $item.'_'.Receipt::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.Receipt::MENU_NAME;
            }),
            'query' => request()->only(['search', 'trashed']),
        ]);
    }

    public function create(Request $request): Response|JsonResponse
    {
        abort_unless($request->user()->can('add_receipts'), 403);
        $labId = (int) $request->attributes->get('proposal_laboratory_id');
        if ($request->wantsJson()) {
            return OpenInvoiceOptions::forSite($request);
        }

        return Inertia::render('Receipts/Create', [
            'payment_categories' => PaymentCategory::orderBy('name')->get(['id as value', 'name as label']),
            'contextLabId' => $labId,
        ]);
    }

    public function store(Request $request, CreateReceipt $createReceipt): RedirectResponse
    {
        abort_unless($request->user()->can('add_receipts') && ! $request->session()->has('impersonate'), 403);
        $labId = (int) $request->attributes->get('proposal_laboratory_id');
        $request->validate([
            'context_lab_id' => [Rule::requiredIf($request->hasHeader('X-Inertia')), 'integer', Rule::in([$labId])],
        ], ['context_lab_id.*' => 'O laboratório activo mudou. Reabra o formulário no laboratório correcto.']);

        $receipt = $createReceipt->execute($request->user()->id, $labId, [
            'customer_id' => $request->input('customer_id.value', $request->input('customer_id')),
            'warehouse_id' => $request->input('warehouse_id.value', $request->input('warehouse_id')),
            'obs' => $request->input('obs'),
        ], $request->array('formatted_items'));

        return to_route($request->user()->can('view_receipts') ? 'receipts.index' : 'receipts.create')
            ->with('success', 'Recibo '.$receipt->rec_no.' emitido.');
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
    public function edit(int $id): Response
    {
        abort_unless(auth()->user()->can('edit_receipts'), 403);

        return Inertia::render('Receipts/Edit', [
            'record' => FinancialObservationResource::make(Receipt::query()->findOrFail($id)),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(FinancialDocumentObservationRequest $request, int $id, UpdateFinancialDocumentObservation $correctObservation): RedirectResponse
    {
        $correctObservation->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), Receipt::class, $id, $request->validated('obs'));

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
    public function destroy(SetBillingDocumentsArchivedRequest $request, SetBillingDocumentsArchived $action): RedirectResponse
    {
        $action->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'),
            Receipt::class, $request->validated('recordIds'), true);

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
    public function restore(SetBillingDocumentsArchivedRequest $request, SetBillingDocumentsArchived $action): RedirectResponse
    {
        $action->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'),
            Receipt::class, $request->validated('recordIds'), false);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getReceipt(): JsonResponse
    {
        $search = request()->string('q')->trim()->toString();

        $data = Receipt::query()
            ->select(['id', 'rec_no', 'date'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where('rec_no', 'ilike', "%{$search}%");
            })
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (Receipt $receipt): array => [
                'id' => $receipt->id,
                'value' => $receipt->id,
                'label' => $receipt->rec_no,
                'rec_no' => $receipt->rec_no,
                'date' => $receipt->date,
            ]);

        return response()->json($data);
    }

    public function getPDF()
    {
        abort_if(! auth()->user()->can('view_receipts'), 403, '');

        $model = Receipt::with('items.invoice', 'user', 'customer', 'warehouse')->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildReceiptPayload(
            $model,
            app(GeneralSettings::class)
        );
        $filename = $model->rec_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('receipt', $payload, $filename);

        if (request()->q) {
            activity()->performedOn($model)->log('baixou o Recibo Nº '.$model->rec_no);

            return response($renderedPdf['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
            ]);
        }

        if (! request()->q) {
            activity()
                ->performedOn($model)
                ->causedBy(auth()->user()->id)
                ->log('visualizou o Recibo Nº '.$model->rec_no);

            return response($renderedPdf['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
                'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
            ]);
        }
    }
}
