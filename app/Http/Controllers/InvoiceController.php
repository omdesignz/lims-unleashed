<?php

namespace App\Http\Controllers;

use App\Actions\IssueBillingSourceInvoice;
use App\Actions\RecordInvoicePayment;
use App\Actions\SetBillingDocumentsArchived;
use App\Actions\UpdateFinancialDocumentObservation;
use App\Http\Requests\FinancialDocumentObservationRequest;
use App\Http\Requests\InvoiceRequest;
use App\Http\Requests\RecordInvoicePaymentRequest;
use App\Http\Requests\SetBillingDocumentsArchivedRequest;
use App\Http\Resources\FinancialObservationResource;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\QuoteAuthoringResource;
use App\Models\ExportCertificate;
use App\Models\ImportCertificate;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\PaidService;
use App\Models\Quote;
use App\Models\Unit;
use App\Settings\GeneralSettings;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ReportStudioPdfRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function fromSource(Request $request): Response
    {
        [$class, $permission, $party, $site, $prefix] = match ($request->route()->getName()) {
            'importcertificates.getIssueInvoiceModal' => [ImportCertificate::class, 'view_import_certificates', 'importer', 'importer_warehouse', 'importcertificates'],
            'exportcertificates.getIssueInvoiceModal' => [ExportCertificate::class, 'view_export_certificates', 'exporter', 'exporter_warehouse', 'exportcertificates'],
            'quotes.getConvertToInvoiceModal' => [Quote::class, 'view_quotes', 'customer', 'warehouse', 'quotes'],
        };
        abort_unless($request->user()->can($permission) && $request->user()->can('add_invoices'), 403);

        $source = $class::query()->with([$party, $site])->findOrFail($request->integer('id'));
        $quote = $source instanceof Quote;

        return Inertia::modal('Invoices/IssueFromSource', [
            'source' => [
                'id' => $source->id,
                'quote' => $quote,
                'number' => $quote ? $source->quote_no : $source->cert_no,
                'issued' => $source->invoice_id !== null || ($quote ? (bool) $source->converted_to_invoice : (bool) $source->invoiced),
                'customer_id' => $source->{$party.'_id'},
                'warehouse_id' => $source->{$site.'_id'},
                'customer' => $source->{$party}?->name,
                'site' => $source->{$site}?->name ?: $source->{$site}?->address,
                'total' => $quote ? $source->total : null,
            ],
            'categories' => InvoiceCategory::query()->orderBy('code')->get(['id', 'code', 'description']),
            'units' => $quote ? [] : Unit::query()->orderBy('code')->get(['id', 'code']),
            'services' => $quote ? [] : PaidService::query()->orderBy('name')->get(['id', 'name', 'fixed_price', 'charge_tax', 'tax_percentage'])
                ->map(fn (PaidService $service): array => [
                    'value' => $service->id, 'label' => $service->name, 'catalog_type' => 'paid_service',
                    'price' => $service->fixed_price, 'charge_tax' => $service->charge_tax, 'tax_percentage' => $service->tax_percentage,
                ]),
            'url' => route($prefix.($quote ? '.convertToInvoice' : '.issueInvoice')),
        ], route($prefix.'.show', $source->id));
    }

    public function issueForCertificate(InvoiceRequest $request, IssueBillingSourceInvoice $issueInvoice): RedirectResponse
    {
        $import = $request->routeIs('importcertificates.*');
        $certificateId = $request->integer('certificate_id');
        $issueInvoice->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'),
            $import ? 'import_certificate' : 'export_certificate', $certificateId,
            $request->safe()->except(['items']), $request->validated('items'));

        return to_route($import ? 'importcertificates.show' : 'exportcertificates.show', $certificateId)
            ->with('toast', ['title' => trans('gestlab.toasts.notification'), 'message' => trans('gestlab.toasts.record_successfully_created')]);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        abort_if(! auth()->user()->can('view_invoices'), 403, '');

        $filter = $request->string('filter')->toString();

        return Inertia::render('Invoices/Index', [
            'record' => InvoiceResource::collection(
                Invoice::query()
                    ->with('warehouse', 'customer')
                    ->withCount('activitiesAsSubject as revision_count')
                    ->withMax('activitiesAsSubject as last_revision_at', 'created_at')
                    ->when($request->input('search'), function ($query, $search) {
                        $query->where('inv_no', 'ilike', "%{$search}%");
                    })
                    ->when($filter === 'trashed', fn ($query) => $query->withTrashed())
                    ->paymentStatus($filter)
                    ->latest()
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.invoices.date'),
                    'value' => 'date',
                ],
                [
                    'name' => trans('gestlab.general.labels.invoices.inv_no'),
                    'value' => 'inv_no',
                ],
                [
                    'name' => trans('gestlab.general.labels.invoices.customer_id'),
                    'value' => 'customer',
                ],
                [
                    'name' => trans('gestlab.general.labels.invoices.warehouse_id'),
                    'value' => 'warehouse',
                ],
                [
                    'name' => trans('gestlab.general.labels.invoices.total'),
                    'value' => 'total',
                ],
                [
                    'name' => trans('gestlab.general.labels.invoices.payment_status'),
                    'value' => 'payment_status_label',
                ],
            ],
            'model' => Invoice::MENU_NAME,
            'abilities' => method_exists(Invoice::class, 'getAbilities') ? collect(Invoice::ABILITIES)->map(function ($item) {
                return $item.'_'.Invoice::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.Invoice::MENU_NAME;
            }),
            'query' => $request->only(['search', 'filter']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('add_invoices'), 403);
        $copy = null;
        if ($request->has('copy')) {
            abort_unless($request->user()->can('view_invoices'), 403);
            $source = Invoice::with('customer', 'warehouse', 'items.unit')->findOrFail($request->integer('copy'));
            $copy = QuoteAuthoringResource::make($source)->draft($request);
        }

        return Inertia::render('Invoices/Create', [
            'categories' => InvoiceCategory::query()->orderBy('code')->get(['id', 'code', 'description']),
            'copy' => $copy,
        ]);
    }

    public function store(InvoiceRequest $request, IssueBillingSourceInvoice $issue): RedirectResponse
    {
        $invoice = $issue->direct($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), $request->validated());
        $response = $request->user()->can('view_invoices') ? to_route('invoices.show', $invoice->id) : to_route('invoices.create');

        return $response->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans('gestlab.toasts.record_successfully_created'),
        ]);
    }

    public function changeStatusToPaid(RecordInvoicePaymentRequest $request, RecordInvoicePayment $recordPayment)
    {
        $recordPayment->execute((int) $request->user()->id,
            (int) $request->attributes->get('proposal_laboratory_id'),
            (int) $request->validated('id'), (int) $request->validated('payment_method.value'));

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_updated'),
            ],
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(int $id): Response
    {
        abort_unless(auth()->user()->can('view_invoices'), 403);
        $record = Invoice::with('items.itemable.code', 'customer', 'warehouse', 'user', 'invoice_category')->findOrFail($id);

        return Inertia::render('Invoices/Show', [
            'record' => InvoiceResource::make($record),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): Response
    {
        abort_unless(auth()->user()->can('edit_invoices'), 403);

        return Inertia::render('Invoices/Edit', [
            'record' => FinancialObservationResource::make(Invoice::query()->findOrFail($id)),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(FinancialDocumentObservationRequest $request, int $id, UpdateFinancialDocumentObservation $correctObservation): RedirectResponse
    {
        $correctObservation->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), Invoice::class, $id, $request->validated('obs'));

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
            Invoice::class, $request->validated('recordIds'), true);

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
            Invoice::class, $request->validated('recordIds'), false);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getInvoice()
    {
        $data = [];

        if (request()->has('q')) {
            $search = request()->q;

            $data = Invoice::query()
                ->select(['id', 'inv_no', 'amount_due', 'customer_id', 'warehouse_id'])
                ->where('inv_no', 'ilike', "%$search%")
                ->orderBy('inv_no')->limit(50)
                ->get();
        }

        return response()->json($data);
    }

    public function getPDF()
    {
        abort_if(! auth()->user()->can('view_invoices'), 403, '');

        $model = Invoice::with('items.exemption', 'items.unit', 'items.itemable', 'customer', 'warehouse', 'invoice_category', 'user')->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildInvoicePayload(
            $model,
            app(GeneralSettings::class)
        );
        $filename = $model->inv_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('invoice', $payload, $filename);

        if (request()->q) {
            activity()->performedOn($model)->log('baixou o Factura Nº '.$model->inv_no);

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
                ->log('visualizou o Factura Nº '.$model->inv_no);

            return response($renderedPdf['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
                'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
            ]);
        }
    }
}
