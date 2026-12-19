<?php

namespace App\Http\Controllers;

use App\Actions\DownloadStaffProposalPdf;
use App\Actions\SetProposalArchived;
use App\Http\Requests\SetProposalRecordsArchivedRequest;
use App\Http\Resources\ProposalResource;
use App\Models\Proposal;
use App\Models\VAPProposal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Spatie\QueryBuilder\QueryBuilder;

class ProposalController extends Controller
{
    /** @return Builder<Proposal> */
    private function records(): Builder
    {
        $revisions = static fn (Builder $query): Builder => $query->where(
            fn (Builder $changes): Builder => $changes->where('event', 'revised')->orWhere('description', 'revised')
        );

        return Proposal::query()->with(['customer:id,name', 'warehouse:id,address,name'])
            ->withCount(['activitiesAsSubject as revision_count' => $revisions])
            ->withMax(['activitiesAsSubject as last_revision_at' => $revisions], 'created_at');
    }

    public function index(Request $request): InertiaResponse
    {
        $sort = $request->string('sort')->value();
        $records = QueryBuilder::for($this->records())
            ->allowedFilters(...Proposal::getAllowedFilters())
            ->allowedSorts(...Proposal::getAllowedSorts())
            ->orderByDesc('id')
            ->paginate(max(1, min(100, $request->integer('per_page', 10))))
            ->withQueryString();

        return Inertia::render('Proposals/Index', [
            'record' => ProposalResource::collection($records),
            'initialFilters' => $request->array('filter'),
            'initialSortField' => ltrim($sort, '-'),
            'initialSortDirection' => str_starts_with($sort, '-') ? 'desc' : 'asc',
            'trashedFilter' => true,
            'trashedOptions' => Proposal::getTrashedOptions(),
            'fields' => Proposal::getColumns(),
            'model' => Proposal::MENU_NAME,
            'abilities' => collect(config('gestlab.default_abilities'))->map(fn (string $action): string => $action.'_'.Proposal::MENU_NAME),
        ]);
    }

    public function create(): RedirectResponse
    {
        return redirect()->route('vap-proposals.create');
    }

    public function show(int $id): InertiaResponse
    {
        $proposal = $this->records()->with(['template:id,name', 'items.unit:id,code,description', 'user:id,name', 'discount_category'])->findOrFail($id);
        $items = $proposal->items;
        $taxableItems = $items->filter(fn ($item) => (float) ($item->tax_amount ?? 0) > 0)->count();
        $discountedItems = $items->filter(fn ($item) => (float) ($item->discount_amount ?? 0) > 0)->count();
        $withholdingItems = $items->filter(fn ($item) => (bool) ($item->withhold_tax ?? false))->count();
        $plainItems = $items->filter(fn ($item) => (float) ($item->tax_amount ?? 0) <= 0
            && (float) ($item->discount_amount ?? 0) <= 0
            && ! (bool) ($item->withhold_tax ?? false))->count();
        $daysUntilExpiry = $proposal->expiry_date
            ? max((int) today()->diffInDays($proposal->expiry_date, false), 0)
            : 0;

        return Inertia::render('Proposals/Show', [
            'record' => ProposalResource::make($proposal),
            'charts' => [
                'financial_breakdown' => [
                    'labels' => ['Subtotal', 'Desconto global', 'Imposto', 'Retenção', 'Total'],
                    'series' => [
                        (float) ($proposal->sub_total ?? 0),
                        (float) ($proposal->global_discount_amount ?? 0),
                        (float) $items->sum(fn ($item) => (float) ($item->tax_amount ?? 0)),
                        (float) ($proposal->withholding_tax_amount ?? 0),
                        (float) ($proposal->total ?? 0),
                    ],
                ],
                'item_composition' => [
                    'labels' => ['Itens tributáveis', 'Itens com desconto', 'Itens com retenção', 'Itens sem ajuste'],
                    'series' => [
                        $taxableItems,
                        $discountedItems,
                        $withholdingItems,
                        $plainItems,
                    ],
                ],
                'workflow_summary' => [
                    'labels' => ['Revisões', 'Validade em dias', 'Itens', 'Dias até expirar'],
                    'series' => [
                        (int) ($proposal->revision_count ?? 0),
                        (int) ($proposal->tolerance_days ?? 0),
                        (int) $items->count(),
                        $daysUntilExpiry,
                    ],
                ],
            ],
        ]);
    }

    public function edit(int $id): RedirectResponse
    {
        $proposal = VAPProposal::query()->findOrFail($id);

        return redirect()->route('vap-proposals.edit', $proposal->id);
    }

    public function destroy(SetProposalRecordsArchivedRequest $request, SetProposalArchived $archive): RedirectResponse
    {
        $archive->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $request->validated('recordIds'), true);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_deleted'),
            ],
        ]);
    }

    public function restore(SetProposalRecordsArchivedRequest $request, SetProposalArchived $archive): RedirectResponse
    {
        $archive->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $request->validated('recordIds'), false);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getPDF(Request $request, DownloadStaffProposalPdf $download): Response
    {
        $proposal = VAPProposal::query()->findOrFail($request->integer('id'));
        $rendered = $download->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $proposal);
        $attachment = $request->boolean('q');
        activity()->causedBy($request->user())->performedOn($proposal)
            ->log(($attachment ? 'baixou' : 'visualizou').' a Proposta Nº '.$proposal->proposal_number);

        return response($rendered['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($attachment ? 'attachment' : 'inline').'; filename="'.$rendered['filename'].'"',
            'X-Report-Studio-Renderer' => $rendered['renderer'],
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
