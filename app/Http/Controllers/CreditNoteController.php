<?php

namespace App\Http\Controllers;

use App\Actions\IssueCreditNote;
use App\Actions\SetBillingDocumentsArchived;
use App\Actions\UpdateFinancialDocumentObservation;
use App\Http\Requests\CreditNoteRequest;
use App\Http\Requests\FinancialDocumentObservationRequest;
use App\Http\Requests\SetBillingDocumentsArchivedRequest;
use App\Http\Resources\CreditNoteResource;
use App\Http\Resources\FinancialObservationResource;
use App\Http\Resources\OpenInvoiceOptions;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Settings\GeneralSettings;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ReportStudioPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CreditNoteController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_credit_notes'), 403, '');

        return Inertia::render('CreditNotes/Index', [
            'record' => CreditNoteResource::collection(
                CreditNote::query()
                    ->with('warehouse', 'customer')
                    ->withCount('activitiesAsSubject as revision_count')
                    ->withMax('activitiesAsSubject as last_revision_at', 'created_at')
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('note_no', 'ilike', "%{$search}%");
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
                    'name' => trans('gestlab.general.labels.credit_notes.date'),
                    'value' => 'date',
                ],
                [
                    'name' => trans('gestlab.general.labels.credit_notes.note_no'),
                    'value' => 'note_no',
                ],
                [
                    'name' => trans('gestlab.general.labels.credit_notes.customer_id'),
                    'value' => 'customer',
                ],
                [
                    'name' => trans('gestlab.general.labels.credit_notes.warehouse_id'),
                    'value' => 'warehouse',
                ],
                [
                    'name' => trans('gestlab.general.labels.credit_notes.total'),
                    'value' => 'total',
                ],
            ],
            'model' => CreditNote::MENU_NAME,
            'abilities' => method_exists(CreditNote::class, 'getAbilities') ? collect(CreditNote::ABILITIES)->map(function ($item) {
                return $item.'_'.CreditNote::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.CreditNote::MENU_NAME;
            }),
            'query' => request()->only(['search', 'trashed']),
        ]);
    }

    public function create(Request $request, IssueCreditNote $writer): Response|JsonResponse
    {
        abort_unless($request->user()->can('add_credit_notes'), 403);
        $labId = (int) $request->attributes->get('proposal_laboratory_id');
        if ($request->wantsJson()) {
            if (! $request->has('invoice_id')) {
                return OpenInvoiceOptions::forSite($request);
            }

            $filter = $request->validate(['invoice_id' => ['required', 'integer', 'min:1']]);
            $invoice = Invoice::where('lab_id', $labId)->findOrFail($filter['invoice_id']);

            return response()->json($writer->preview($invoice));
        }

        return Inertia::render('CreditNotes/Create', [
            'contextLabId' => $labId,
            'reasons' => [
                ['value' => CreditNote::REASON_RECTIFICATION, 'label' => 'Rectificação'],
                ['value' => CreditNote::REASON_CANCELATION, 'label' => 'Anulação'],
            ],
        ]);
    }

    public function store(CreditNoteRequest $request, IssueCreditNote $writer): RedirectResponse
    {
        $note = $writer->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), $request->validated());

        return to_route($request->user()->can('view_credit_notes') ? 'creditnotes.index' : 'creditnotes.create')
            ->with('success', "Nota de crédito {$note->note_no} emitida.");
    }

    public function edit(int $id): Response
    {
        abort_unless(auth()->user()->can('edit_credit_notes'), 403);

        return Inertia::render('CreditNotes/Edit', [
            'record' => FinancialObservationResource::make(CreditNote::query()->findOrFail($id)),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(FinancialDocumentObservationRequest $request, int $id, UpdateFinancialDocumentObservation $correctObservation): RedirectResponse
    {
        $correctObservation->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), CreditNote::class, $id, $request->validated('obs'));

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
            CreditNote::class, $request->validated('recordIds'), true);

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
            CreditNote::class, $request->validated('recordIds'), false);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getCreditNote(): JsonResponse
    {
        $search = request()->string('q')->trim()->toString();

        $data = CreditNote::query()
            ->select(['id', 'note_no', 'date', 'total'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where('note_no', 'ilike', "%{$search}%");
            })
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (CreditNote $creditNote): array => [
                'id' => $creditNote->id,
                'value' => $creditNote->id,
                'label' => $creditNote->note_no,
                'note_no' => $creditNote->note_no,
                'date' => $creditNote->date,
                'total' => $creditNote->total,
            ]);

        return response()->json($data);
    }

    public function getInvoiceData(Request $request, IssueCreditNote $writer): JsonResponse
    {
        $filter = $request->validate(['id' => ['nullable', 'integer', 'min:1']]);
        $invoice = Invoice::where('lab_id', $request->attributes->get('proposal_laboratory_id'))->find($filter['id'] ?? null);

        return response()->json($invoice ? [$writer->preview($invoice)] : []);
    }

    public function getPDF()
    {
        abort_if(! auth()->user()->can('view_credit_notes'), 403, '');

        $model = CreditNote::with('items', 'user', 'customer', 'warehouse', 'invoice')->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildCreditNotePayload(
            $model,
            app(GeneralSettings::class)
        );

        $filename = $model->note_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('credit_note', $payload, $filename);

        if (request()->q) {
            activity()->performedOn($model)->log('baixou o Nota de Crédito Nº '.$model->note_no);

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
                ->log('visualizou o Nota de Crédito Nº '.$model->note_no);

            return response($renderedPdf['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
                'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
            ]);
        }
    }
}
