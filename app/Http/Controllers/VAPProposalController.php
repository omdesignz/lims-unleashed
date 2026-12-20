<?php

namespace App\Http\Controllers;

use App\Actions\CreateProposal;
use App\Actions\DownloadStaffProposalPdf;
use App\Actions\RemindProposalCustomer;
use App\Actions\ReviseProposal;
use App\Actions\SendProposal;
use App\Actions\SetProposalArchived;
use App\Http\Requests\ProposalAuthoringRequest;
use App\Http\Resources\ProposalRevisionResource;
use App\Http\Resources\VAPProposalResource;
use App\Http\Resources\VAPProposalTemplateResource;
use App\Models\Customer;
use App\Models\Department;
use App\Models\LabCode;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\Standard;
use App\Models\Unit;
use App\Models\VAPProposal;
use App\Models\VAPProposalTemplate;
use App\Models\Warehouse;
use App\Services\ProposalPdfDocument;
use App\Settings\GeneralSettings;
use App\Support\LaboratoryDossierService;
use App\Support\ProposalAuthoringPayload;
use App\Support\ProposalPipeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class VAPProposalController extends Controller
{
    public function index(Request $request, ProposalPipeline $pipeline): InertiaResponse
    {
        $status = $request->string('status')->value() ?: 'all';
        $search = $request->string('search')->value();
        $templateId = $request->integer('template_id') ?: null;
        $period = in_array($request->integer('period'), [7, 30, 90], true)
            ? $request->integer('period')
            : 30;

        $query = VAPProposal::query();
        if ($templateId) {
            $query->where('template_id', $templateId);
        }

        if (filled($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('proposal_no', 'ilike', "%{$search}%")
                    ->orWhere('proposal_year', 'ilike', "%{$search}%")
                    ->orWhereHas('customer', function ($customer) use ($search) {
                        $customer->where('name', 'ilike', "%{$search}%")
                            ->orWhere('code', 'ilike', "%{$search}%");
                    });
            });
        }

        $today = today()->toDateString();
        $groups = ['READY' => ProposalPipeline::READY, 'WAITING' => ProposalPipeline::WAITING];
        $matching = clone $query;
        $counts = (clone $query)->selectRaw(
            "case when expiry_date < ? and status not in ('ACCEPTED', 'REJECTED') then 'EXPIRED' else status end as queue_status,
             count(*) as records, sum(total) as amount", [$today]
        )->groupBy('queue_status')->toBase()->get()->keyBy('queue_status');

        $stats = [
            'total' => $counts->sum('records'),
            'pending' => $counts['PENDING']->records ?? 0,
            'ready' => $counts->only($groups['READY'])->sum('records'),
            'waiting' => $counts->only($groups['WAITING'])->sum('records'),
            'accepted' => $counts['ACCEPTED']->records ?? 0,
            'rejected' => $counts['REJECTED']->records ?? 0,
            'expired' => $counts['EXPIRED']->records ?? 0,
            'total_value' => $counts['ACCEPTED']->amount ?? 0,
            'open_value' => $counts->only([...ProposalPipeline::READY, ...ProposalPipeline::WAITING])->sum('amount'),
            'follow_up' => $pipeline->followUp(clone $matching)->count(),
        ];

        if (isset($groups[$status])) {
            $pipeline->valid($query)->whereIn('status', $groups[$status]);
        } elseif ($status === 'FOLLOW_UP') {
            $pipeline->followUp($query);
        } elseif (in_array($status, ['SENT', 'VIEWED', 'LOST'], true)) {
            $pipeline->inStage($query, strtolower($status));
        } elseif ($status === 'EXPIRED') {
            $query->expired();
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        $proposals = $pipeline->withStage($query)->with([
            'customer:id,name,code', 'department:id,name', 'user:id,name', 'template:id,name,category',
        ])->withCount('items')->withSum('items', 'tax_amount')->withSum('items', 'discount_amount')
            ->latest()->orderByDesc('id')->paginate(20)->withQueryString()
            ->through(fn (VAPProposal $proposal): array => VAPProposalResource::make($proposal)->resolve($request));

        return Inertia::render('VAPProposals/Index', [
            'proposals' => $proposals,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'template_id' => $templateId,
                'period' => $period,
            ],
            'stats' => $stats,
            'board' => $pipeline->lanes(clone $matching, $request),
            'performance' => $pipeline->performance(clone $matching),
            'selectedTemplate' => $templateId
                ? VAPProposalTemplate::query()->select(['id', 'name', 'category'])->find($templateId)
                : null,
        ]);
    }

    public function create(Request $request): InertiaResponse
    {
        $options = $this->editorOptions($request);
        $source = $request->user()->can('view_proposals') ? $this->sourceProposal($request) : null;
        $templateId = $request->integer('template_id') ?: $source['template_id'] ?? null;

        return Inertia::render('VAPProposals/Create', [
            ...$options,
            'source' => $source,
            'selectedTemplateId' => $options['templates']->containsStrict('id', $templateId) ? $templateId : null,
            'customers' => Customer::active()->orderBy('name')->get(['id', 'name', 'code']),
            'departments' => Department::active()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * An earlier proposal whose customer and services start a new one. The laboratory scope
     * on the model keeps proposals of other laboratories out of reach.
     *
     * @return array<string, mixed>|null
     */
    private function sourceProposal(Request $request): ?array
    {
        $proposal = $request->integer('from')
            ? VAPProposal::query()->with(['customer', 'warehouse', 'department', 'items.standard', 'items.unit'])->find($request->integer('from'))
            : null;
        if (! $proposal) {
            return null;
        }

        return [
            ...collect(VAPProposalResource::make($proposal)->resolve($request))->only([
                'id', 'proposal_number', 'template_id', 'service_location', 'tolerance_days', 'use_matrix_price',
                'withhold_tax', 'customer', 'warehouse', 'department', 'items',
            ])->all(),
            // A rejection is written into the notes of the proposal it ended; it says nothing about the next one.
            'obs' => trim(Str::before((string) $proposal->obs, 'Motivo da rejeição: ')),
        ];
    }

    public function store(ProposalAuthoringRequest $request, CreateProposal $create): RedirectResponse
    {
        $proposal = $create->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $request->safe());

        return redirect()->route('vap-proposals.show', $proposal)
            ->with('success', 'Proposta criada com sucesso. Já pode enviá-la ao cliente.');
    }

    public function show(
        Request $request,
        VAPProposal $proposal,
        GeneralSettings $settings,
        ProposalPdfDocument $document,
        LaboratoryDossierService $laboratoryDossierService
    ) {
        $proposal->load(ProposalPdfDocument::RELATIONS);
        $canSend = $request->user()->can('edit_proposals') && in_array($proposal->status, ['PENDING', 'REVISED'], true) && ! $proposal->isExpired();
        $revision = $canSend ? $document->fingerprint($proposal) : null;
        $proposal->template?->load('user:id,name');

        $history = $proposal->activitiesAsSubject()
            ->where(fn ($query) => $query->whereIn('description', ProposalPipeline::movements())->orWhere('event', 'revised'))
            ->with('causer')->latest()->orderByDesc('id')->get();
        $waiting = in_array($proposal->status, ProposalPipeline::WAITING, true) && ! $proposal->isExpired();
        $contactedAt = $history->whereIn('description', ['sent', 'reminded'])->max('created_at');

        return Inertia::render('VAPProposals/Show', [
            'proposal' => VAPProposalResource::make($proposal)->resolve($request),
            'history' => $history->map(fn ($movement): array => ProposalRevisionResource::make($movement)->resolve($request)),
            'parsedTemplateContent' => $proposal->template?->content
                ? VAPProposalTemplate::parseContent($proposal->template->content, $proposal, $settings)
                : null,
            'canSend' => $canSend,
            'revision' => $revision,
            'canDuplicate' => $request->user()->can('add_proposals'),
            'canRemind' => $waiting && $proposal->warehouse_id && $request->user()->can('edit_proposals'),
            'contactedToday' => (bool) $contactedAt?->isToday(),
            'canRevise' => $request->user()->can('edit_proposals') && in_array($proposal->status, ['PENDING', 'SENT', 'VIEWED', 'REJECTED'], true),
            'laboratoryDossier' => $proposal->status === 'ACCEPTED'
                ? $laboratoryDossierService->summarize($proposal, auth()->user())
                : null,
        ]);
    }

    public function edit(Request $request, VAPProposal $proposal): InertiaResponse|RedirectResponse
    {
        if (! in_array($proposal->status, ['PENDING', 'SENT', 'VIEWED', 'REJECTED'])) {
            return redirect()->route('vap-proposals.show', $proposal)
                ->with('error', 'A proposta não pode ser editada no estado actual.');
        }

        $proposal->load(['customer', 'warehouse', 'department', 'user', 'items.standard', 'items.unit']);

        return Inertia::render('VAPProposals/Edit', [
            ...$this->editorOptions($request, $proposal),
            'revision' => ProposalAuthoringPayload::revision($proposal),
            'proposal' => VAPProposalResource::make($proposal)->resolve($request),
        ]);
    }

    /** @return array<string, mixed> */
    private function editorOptions(Request $request, ?VAPProposal $proposal = null): array
    {
        $templates = VAPProposalTemplate::query()->with('user:id,name');
        if ($proposal) {
            $templates->whereKey($proposal->template_id);
        } else {
            $templates->where('is_active', true);
        }

        return [
            'proposalDate' => ($proposal?->created_at ?? today())->toDateString(),
            'templates' => $templates->orderBy('name')->get()->map(
                fn (VAPProposalTemplate $template): array => VAPProposalTemplateResource::make($template)->forAuthoring()->resolve($request)
            ),
            'units' => Unit::query()->orderBy('code')->get(['id', 'code', 'description']),
            'standards' => Standard::query()->orderBy('code')->get(['id', 'code', 'description']),
        ];
    }

    public function update(ProposalAuthoringRequest $request, VAPProposal $proposal, ReviseProposal $revise): RedirectResponse
    {
        $revised = $revise->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $proposal, $request->safe());

        return redirect()->route('vap-proposals.show', $revised)->with('success', 'Proposta revista com sucesso.');
    }

    public function send(Request $request, VAPProposal $proposal, SendProposal $send): RedirectResponse
    {
        $data = $request->validate([
            'revision' => [$request->hasHeader('X-Inertia') ? 'required' : 'sometimes', 'string', 'size:64'],
        ]);
        $send->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $proposal, $data['revision'] ?? null);

        return back()->with('success', 'Proposta marcada como enviada e pronta para acompanhamento.');
    }

    public function remind(Request $request, VAPProposal $proposal, RemindProposalCustomer $remind): RedirectResponse
    {
        $remind->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $proposal);

        return back()->with('success', 'Lembrete enviado ao cliente.');
    }

    public function generatePdf(Request $request, VAPProposal $proposal, DownloadStaffProposalPdf $download): Response
    {
        $rendered = $download->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, $proposal);

        return response($rendered['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$rendered['filename'].'"',
            'X-Report-Studio-Renderer' => $rendered['renderer'],
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, VAPProposal $proposal, SetProposalArchived $archive): RedirectResponse
    {
        $archive->execute((int) $request->attributes->get('proposal_laboratory_id'), $request->user()->id, [$proposal->id], true);

        return redirect()->route('vap-proposals.index')
            ->with('success', 'Proposta eliminada com sucesso.');
    }

    public function getWarehouse(Request $request)
    {
        $query = $request->string('q')->value();
        $customerId = $request->integer('customer_id') ?: null;

        $warehouses = Warehouse::query()
            ->when($customerId, function ($builder) use ($customerId): void {
                $builder->where('customer_id', $customerId);
            })
            ->when($query !== '', function ($builder) use ($query): void {
                $builder->where(function ($nested) use ($query): void {
                    $nested->where('address', 'ilike', "%{$query}%")
                        ->orWhere('name', 'ilike', "%{$query}%");
                });
            })
            ->orderBy('address')
            ->limit(20)
            ->get(['id', 'name', 'address'])
            ->map(function (Warehouse $warehouse): array {
                $label = $warehouse->address ?: ($warehouse->name ?: "Armazém #{$warehouse->id}");

                return [
                    'id' => $warehouse->id,
                    'value' => $warehouse->id,
                    'label' => $label,
                    'name' => $warehouse->name,
                    'address' => $warehouse->address,
                ];
            })
            ->values();

        return response()->json($warehouses);
    }

    public function getProposal(Request $request)
    {
        $legacy = $request->routeIs('proposals.getProposal');
        if ($legacy && ! $request->has('q')) {
            return response()->json([]);
        }
        $query = $request->string('q')->value();

        return response()->json(
            VAPProposal::query()
                ->when($query !== '', function ($builder) use ($query): void {
                    $builder->where(function ($nested) use ($query): void {
                        $nested->where('proposal_no', 'ilike', "%{$query}%")
                            ->orWhere('service_location', 'ilike', "%{$query}%")
                            ->orWhere('status', 'ilike', "%{$query}%");
                    });
                })
                ->latest('id')
                ->limit($legacy ? 50 : 20)
                ->get(['id', 'proposal_no', 'proposal_year', 'service_location', 'status', 'created_at'])
                ->map(function (VAPProposal $proposal): array {
                    $label = trim(implode(' · ', array_filter([
                        $proposal->proposal_number,
                        $proposal->service_location,
                    ])));

                    return [
                        'id' => $proposal->id,
                        'value' => $proposal->id,
                        'label' => $label !== '' ? $label : "Proposta #{$proposal->id}",
                        'proposal_no' => $proposal->proposal_no,
                        'proposal_number' => $proposal->proposal_number,
                        'proposal_year' => $proposal->proposal_year,
                        'service_location' => $proposal->service_location,
                        'status' => $proposal->status,
                        'created_at' => optional($proposal->created_at)->format('d/m/Y'),
                    ];
                })
                ->values()
        );
    }

    public function getLabCode(Request $request)
    {
        $query = $request->string('q')->value();

        return response()->json(
            LabCode::query()
                ->forLaboratory((int) $request->attributes->get('proposal_laboratory_id', 0))
                ->when($query !== '', function ($builder) use ($query): void {
                    $builder->where('code', 'ilike', "%{$query}%");
                })
                ->orderByDesc('id')
                ->limit(20)
                ->get(['id', 'code'])
                ->map(fn (LabCode $labCode): array => [
                    'id' => $labCode->id,
                    'value' => $labCode->id,
                    'label' => $labCode->code ?: "Código #{$labCode->id}",
                    'code' => $labCode->code,
                ])
                ->values()
        );
    }

    public function getService(Request $request): JsonResponse
    {
        $matrix = $request->routeIs('vap-proposals.options.matrixes');
        $catalogue = $matrix ? Matrix::query() : Parameter::query()->where('active', true);
        $name = $matrix ? 'description' : 'name';
        $query = $request->string('q')->trim()->value();
        if ($query !== '') {
            $catalogue->where(fn ($items) => $items->whereLike($name, "%{$query}%")->orWhereLike('code', "%{$query}%"));
        }

        return response()->json($catalogue->orderBy($name)->orderBy('id')->limit(20)
            ->get(['id', 'code', $name, $matrix ? 'fixed_price' : 'price', 'tax_id', 'charge_tax', 'tax_percentage', 'exemption_id', 'exemption_code', 'withhold_tax'])
            ->map($this->serviceOption(...)));
    }

    public function getLabCodeParameters(Request $request): JsonResponse
    {
        $codeId = $request->integer('code_id');
        $useMatrixPrice = $request->boolean('use_matrix_price', true);

        if (! $codeId) {
            return response()->json([]);
        }

        $labCode = LabCode::query()
            ->forLaboratory((int) $request->attributes->get('proposal_laboratory_id', 0))
            ->with('collection.product.matrix')
            ->find($codeId);

        if (! $labCode) {
            return response()->json([]);
        }

        $matrix = $labCode->collection?->product?->matrix;

        if (! $matrix) {
            return response()->json([]);
        }

        if ($useMatrixPrice) {
            return response()->json([$this->serviceOption($matrix)]);
        }

        $parameterIds = DB::table('parameter_profile')
            ->join('profiles', 'profiles.id', '=', 'parameter_profile.profile_id')
            ->join('matrix_profile', 'matrix_profile.profile_id', '=', 'profiles.id')
            ->where('matrix_profile.matrix_id', $matrix->id)
            ->whereNull('parameter_profile.deleted_at')
            ->whereNull('matrix_profile.deleted_at')
            ->whereNull('profiles.deleted_at')
            ->select('parameter_profile.parameter_id');

        return response()->json(
            Parameter::query()
                ->whereIn('id', $parameterIds)
                ->where('active', true)
                ->orderBy('name')
                ->get()
                ->map($this->serviceOption(...))
                ->values()
        );
    }

    /** @return array<string, mixed> */
    private function serviceOption(Matrix|Parameter $source): array
    {
        $matrix = $source instanceof Matrix;
        $label = ($matrix ? $source->description : $source->name) ?: ($source->code ?: ($matrix ? 'Matriz' : 'Parâmetro').' #'.$source->id);

        return [
            'id' => $source->id,
            'value' => $source->id,
            'label' => $label,
            'code' => $source->code,
            'item_id' => $source->id,
            'itemable_type' => $source::class,
            'itemable_id' => $source->id,
            'item_description' => $label,
            'name' => $label,
            'description' => $source->description ?? $label,
            'price' => (float) ($matrix ? $source->fixed_price : $source->price),
            'unit_id' => null,
            'qty' => 1,
            'tax_percentage' => (float) $source->tax_percentage,
            'charge_tax' => (bool) $source->charge_tax,
            'tax_id' => $source->tax_id,
            'exemption_id' => $source->exemption_id,
            'exemption_code' => $source->exemption_code,
            'withhold_tax' => (bool) $source->withhold_tax,
        ];
    }
}
