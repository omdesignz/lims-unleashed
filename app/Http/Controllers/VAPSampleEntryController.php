<?php

// app/Http/Controllers/SampleEntryController.php

namespace App\Http\Controllers;

use App\Actions\PrepareSampleEntryPayload;
use App\Actions\UpdateSampleEntry;
use App\Exports\VAPSampleEntriesTemplateExport;
use App\Http\Requests\VAP\ReceivePortalSamplesRequest;
use App\Http\Requests\VAP\StoreSampleEntryRequest;
use App\Http\Requests\VAP\UpdateInternalQualityControlDecisionRequest;
use App\Http\Resources\SampleIntakeResource;
use App\Imports\VAPSampleEntriesImport;
use App\Models\ControlChart;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\Department;
use App\Models\Matrix;
use App\Models\PackagingCategory;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Proposal;
use App\Models\QualityCertificate;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleDiscard;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\CalibrationQualityLinks;
use App\Services\EnvironmentalImpacts;
use App\Services\ProficiencyImpacts;
use App\Services\InternalQualityControlQueue;
use App\Services\InternalQualityControlReview;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\PortalSampleIntake;
use App\Services\ReagentQualityControl;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\LaboratoryWorkflowNotifier;
use App\Support\NotificationTemplateService;
use App\Support\PdfResponse;
use App\Support\PersonnelQualificationGate;
use App\Support\SampleEntryCollectionFlowService;
use App\Support\SampleEntryValidation;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use PDF;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class VAPSampleEntryController extends Controller
{
    /** The discard picker lists the longest-retained eligible samples first. */
    private const DISCARD_PICKER_LIMIT = 200;

    public function __construct(
        private readonly NotificationTemplateService $notificationTemplates,
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly PrepareSampleEntryPayload $preparePayload,
        private readonly SampleEntryValidation $sampleEntryValidation,
        private readonly LaboratoryWorkflowMutationAccess $mutationAccess,
        private readonly InternalQualityControlReview $qualityReview,
        private readonly InternalQualityControlQueue $qualityQueue,
        private readonly SampleEntryCollectionFlowService $collectionFlow,
        private readonly LaboratoryWorkflowNotifier $workflowNotifier,
        private readonly PersonnelQualificationGate $qualificationGate,
    ) {}

    private function buildInternalQualityControlPath(): array
    {
        $microbiologyDepartment = $this->findDepartmentByKeywords(['microbiologia', 'microbiology', 'micro']);
        $chemistryDepartment = $this->findDepartmentByKeywords(['quimica', 'química', 'chemistry', 'físico', 'fisico']);

        return [
            'title' => 'Controlo interno de matéria-prima',
            'description' => 'Recepção interna de matéria-prima para microbiologia e química, com integração automática no fluxo normal de análise.',
            'requires_proposal' => false,
            'sample_type' => 'MATERIA_PRIMA',
            'request_origin' => 'internal',
            'retention_period_days' => VAPSampleEntry::defaultRetentionPeriodFor('MATERIA_PRIMA'),
            'presets' => [
                'microbiology' => [
                    'label' => 'Matéria-prima - Microbiologia',
                    'discipline' => 'microbiology',
                    'department_id' => $microbiologyDepartment?->id,
                    'requested_services' => 'Controlo microbiológico interno de matéria-prima',
                ],
                'chemistry' => [
                    'label' => 'Matéria-prima - Química',
                    'discipline' => 'chemistry',
                    'department_id' => $chemistryDepartment?->id,
                    'requested_services' => 'Controlo físico-químico interno de matéria-prima',
                ],
            ],
            'workflow' => [
                'Registar como origem interna e tipo MATERIA_PRIMA.',
                'Seleccionar produto, matriz e perfis analíticos de microbiologia/química.',
                'Validar recepção, condicionamento, lote, fornecedor e decisão de libertação.',
                'Gerar automaticamente o código laboratorial, as amostras internas e as análises no fluxo normal.',
                'Inserir resultados, verificar, aprovar e emitir certificado/relatório quando aplicável.',
            ],
        ];
    }

    private function findDepartmentByKeywords(array $keywords): ?Department
    {
        return Department::query()
            ->where(function ($query) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $query->orWhere('name', 'like', '%'.$keyword.'%')
                        ->orWhere('code', 'like', '%'.$keyword.'%');
                }
            })
            ->orderBy('name')
            ->first();
    }

    /**
     * Display the sample entry interface
     */
    public function index(Request $request): Response
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $portalQuery = $request->validate([
            'portal_search' => ['nullable', 'string', 'max:255'],
            'portal_stage' => ['nullable', 'in:review,correction,receipt'],
            'portal_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $departmentsForIntake = $request->user()->authorizedDepartmentsFor('sample_intake_validation', $labId);
        $qcPlan = null;
        if ($request->filled('repeat_qc') || $request->input('intake') === 'internal_qc') {
            abort_unless($request->user()->can('add_samples') && ! $request->session()->has('impersonate'), 403);
            $request->validate(['repeat_qc' => ['nullable', 'integer', 'min:1', 'prohibits:edit,proposal_id,discard']]);
            $qcPlan = $request->filled('repeat_qc')
                ? $this->repeatQualityPlan($this->laboratoryAccess->samples()->internalRawMaterialQualityControl()->findOrFail($request->integer('repeat_qc')), $departmentsForIntake)
                : ['source' => null];
        }

        $editingSample = $request->integer('edit')
            ? $this->laboratoryAccess->samples()->with(['customer', 'lab', 'department', 'warehouse'])->findOrFail($request->integer('edit'))
            : null;

        $accepted = Proposal::query()->where('lab_id', $labId)->accepted()->latest('updated_at')->latest('id');
        $proposals = (clone $accepted)->with(['customer:id,name'])
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $accepted->select('id')->limit(100))
                ->orWhereIn('id', array_filter([$request->integer('proposal_id'), $editingSample?->proposal_id])))
            ->get(['id', 'proposal_no', 'customer_id', 'warehouse_id', 'department_id', 'service_location'])
            ->map(fn (Proposal $proposal) => [
                'id' => $proposal->id,
                'proposal_no' => $proposal->proposal_no,
                'customer_id' => $proposal->customer_id,
                'customer' => $proposal->customer?->name,
                'warehouse_id' => $proposal->warehouse_id,
                'department_id' => $proposal->department_id,
                'service_location' => $proposal->service_location,
            ]);
        $proposalPrefill = $proposals->firstWhere('id', $request->integer('proposal_id'));

        $discardable = fn () => $this->laboratoryAccess->samples()->discardable()
            ->whereDoesntHave('discards')
            ->where(fn (Builder $query) => $query->whereNull('retention_status')->orWhere('retention_status', '!=', 'discarded'))
            ->with('customer:id,name');
        $discardableSamples = $discardable()->orderBy('received_at')->orderBy('id')->limit(self::DISCARD_PICKER_LIMIT)->get();
        if ($request->integer('discard') && ! $discardableSamples->contains('id', $request->integer('discard'))) {
            $discardableSamples->push(...$discardable()->whereKey($request->integer('discard'))->get());
        }
        $discardableSamples = $discardableSamples
            ->map(function ($sample) {
                return [
                    'id' => $sample->id,
                    'name' => $sample->name,
                    'code' => $sample->code,
                    'status' => $sample->status,
                    'sample_type' => $sample->sample_type,
                    'received_at' => $sample->received_at,
                    'customer' => $sample->customer ? $sample->customer->only(['id', 'name']) : null,
                    'lab_id' => $sample->lab_id,
                    'department_id' => $sample->department_id,
                ];
            });

        $recentDiscards = $this->laboratoryAccess->discards()->with(['sample' => fn (BelongsTo $query) => $query->withTrashed()->select('id', 'name', 'code'), 'discardedBy:id,name'])
            ->recent(7)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($discard) {
                return [
                    'id' => $discard->id,
                    'sample_id' => $discard->sample_id,
                    'sample' => $discard->sample ? $discard->sample->only(['id', 'name', 'code']) : null,
                    'discard_method' => $discard->discard_method,
                    'qty' => $discard->qty,
                    'discarded_at' => $discard->discarded_at,
                    'discarded_by' => $discard->discardedBy ? $discard->discardedBy->only(['id', 'name']) : null,
                ];
            });

        $profiles = Profile::query()
            ->with(['type:id,name,department_id', 'activeParameters:id,name,code'])
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'category_id'])
            ->map(function (Profile $profile): array {
                $parameters = $profile->activeParameters->unique('id')->sortBy('name')->values();

                return [
                    'id' => $profile->id,
                    'name' => $profile->name,
                    'category_id' => $profile->category_id,
                    'analysis_type' => $profile->type?->name,
                    'department_id' => $profile->type?->department_id,
                    'parameter_count' => $parameters->count(),
                    'parameters' => $parameters->map->only(['id', 'name', 'code']),
                ];
            });

        return Inertia::render('VAPSamples/Index', [
            'title' => 'Gestão de Amostras',
            'intakeDepartments' => $departmentsForIntake,
            'flash' => $request->session()->only(['message', 'type', 'sample_id', 'discard_id', 'internal_qc_id']),
            'stats' => $this->intakeCounts(),
            'internalQualityControlPath' => $this->buildInternalQualityControlPath(),
            'entryWorkflowDefaults' => [
                'internal_qc' => $qcPlan,
                'collection_type' => $request->string('collection_type')->value() === 'programmed' ? 'programmed' : 'direct',
                'open_form' => (bool) $proposalPrefill && $request->boolean('start', true),
                'proposal' => $proposalPrefill,
            ],
            'editingSample' => $editingSample ? SampleIntakeResource::make($editingSample)->resolve($request) : null,
            'discardPickerLimit' => self::DISCARD_PICKER_LIMIT,
            'discardableSamples' => $discardableSamples,
            'recentDiscards' => $recentDiscards,
            'customers' => Customer::select('id', 'name', 'code')->orderBy('name')->get(),
            'acceptedProposals' => $proposals,
            'portalQuery' => $portalQuery,
            'portalAnalysisRequests' => fn () => $request->user()->can('add_samples')
                ? $this->pendingPortalAnalysisRequests($profiles->pluck('name', 'id'), $portalQuery)
                : null,
            'products' => Product::query()
                ->with(['matrix:id,description', 'matrix.profiles:id'])
                ->orderBy('name')
                ->get(['id', 'name', 'matrix_id'])
                ->map(fn (Product $product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'matrix_id' => $product->matrix_id,
                    'matrix' => $product->matrix?->description,
                    'profile_ids' => $product->matrix?->profiles->modelKeys() ?? [],
                ]),
            'profiles' => $profiles,
            'labs' => VAPLab::whereKey($labId)->get(['id', 'name', 'code']),
            'departments' => Department::select('id', 'name', 'code')->orderBy('name')->get(),
            'warehouses' => Warehouse::select('id', 'name', 'address', 'code', 'customer_id')->orderBy('name')->get(),
            'packagingCategories' => PackagingCategory::select('id', 'name', 'description')->orderBy('name')->get(),
        ]);
    }

    /**
     * Only carry the previous plan forward if its matrix, profiles and issued parameter
     * definitions are still available to the operator. Never reuse lot-specific evidence.
     *
     * @param  list<int|null>  $departments
     * @return array<string, mixed>
     */
    private function repeatQualityPlan(VAPSampleEntry $source, array $departments): array
    {
        $info = $source->client_submitted_info ?? [];
        $department = (int) $source->department_id;
        $canUseDepartment = $department && (in_array(null, $departments, true) || in_array($department, $departments, true))
            && Department::query()->whereKey($department)->exists();
        $profiles = collect($info['resolved_profile_ids'] ?? [])->map(fn (mixed $id): int => (int) $id)->values()->all();
        $productId = (int) ($info['product_id'] ?? 0);
        $scope = $canUseDepartment && $productId && $profiles
            ? $this->preparePayload->analyticalScopeSnapshot($productId, $profiles, $department)
            : [];
        $sameScope = ! empty($scope['required_parameters']) && collect($scope['resolved_profiles'])->every(fn (array $profile): bool => $profile['parameter_count'] > 0)
            && (int) $scope['matrix_id'] === (int) ($info['matrix_id'] ?? 0)
            && $scope['resolved_profile_ids'] === $profiles && $scope['required_parameters'] == ($info['required_parameters'] ?? []);
        $customer = Customer::query()->whereKey($source->customer_id)->value('id');
        $site = $customer ? Warehouse::query()->where('customer_id', $customer)->whereKey($source->warehouse_id)->value('id') : null;

        return [
            'source' => $source->code ?: '#'.$source->id,
            'customer_id' => $customer,
            'warehouse_id' => $site,
            'department_id' => $canUseDepartment ? $department : null,
            'scope_changed' => ! $sameScope,
            'plan' => [
                ...Arr::only($info, ['analysis_discipline', 'material_category', 'quality_control_purpose', 'supplier_name', 'qc_decision']),
                'product_id' => $sameScope ? $productId : null,
                'matrix_id' => $sameScope ? $scope['matrix_id'] : null,
                'requested_profile_ids' => $sameScope ? $profiles : [],
            ],
        ];
    }

    public function show(VAPSampleEntry $sampleEntry)
    {
        $sampleEntry->load([
            'customer',
            'lab',
            'department',
            'warehouse',
            'packaging',
            'receivedBy',
            'proposal.customer',
            'collectionProduct.product',
            'collectionProduct.code',
            'collectionProduct.quality_certificate',
            'customerRequest',
            'discards.discardedBy',
        ]);

        ['linkedSampleIds' => $linkedSampleIds, 'analyses' => $analyses, 'gate' => $qualityControlRelease] = $this->qualityReview->inspect($sampleEntry, auth()->user());

        $qualityCertificate = $sampleEntry->collectionProduct?->quality_certificate;
        $analysisQueueCategory = $this->resolveSampleEntryAnalysisQueueCategory($analyses);
        $workflowLinks = [
            'collection_workflow_url' => $this->collectionProductWorkflowUrl($sampleEntry),
            'analysis_queue_url' => route('analysis.index', ['category' => $analysisQueueCategory]),
            'counter_analysis_url' => route('counteranalysis.index'),
            'quality_certificate_show_url' => $qualityCertificate ? route('qualitycertificates.show', $qualityCertificate) : null,
            'quality_certificate_pdf_url' => $qualityCertificate ? route('qualitycertificates.getPDF', ['id' => $qualityCertificate->id]) : null,
        ];

        $controlMaterial = $sampleEntry->collectionProduct?->product?->is_control_material ? $sampleEntry->collectionProduct->product : null;

        return Inertia::render('VAPSamples/Show', [
            // A sample of a control material is a quality control sample: its approved results feed these charts.
            'qualityControl' => $controlMaterial ? [
                'material' => $controlMaterial->name,
                'charts' => (auth()->user()->hasRole('admin') || auth()->user()->can('view_'.ControlChart::MENU_NAME)) ? ControlChart::query()
                    ->where('lab_id', $sampleEntry->lab_id)
                    ->where('control_product_id', $controlMaterial->id)
                    ->where('status', 'active')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn (ControlChart $chart): array => ['name' => $chart->name, 'url' => route('control-charts.show', $chart)])
                    ->all() : [],
            ] : null,
            'sample' => [
                'id' => $sampleEntry->id,
                'name' => $sampleEntry->name,
                'code' => $sampleEntry->code,
                'sample_type' => $sampleEntry->sample_type,
                'status' => $sampleEntry->status,
                'received_at' => optional($sampleEntry->received_at)?->toIso8601String(),
                'analysis_start_date' => optional($sampleEntry->analysis_start_date)?->toIso8601String(),
                'analysis_end_date' => optional($sampleEntry->analysis_end_date)?->toIso8601String(),
                'requested_services' => $sampleEntry->requested_services,
                'obs' => $sampleEntry->obs,
                'retention_period_days' => $sampleEntry->retention_period_days,
                'retention_due_at' => optional($sampleEntry->retention_due_at)?->toDateString(),
                'discard_scheduled_at' => optional($sampleEntry->discard_scheduled_at)?->toDateString(),
                'retention_status' => $sampleEntry->retention_status,
                'client_submitted_info' => $sampleEntry->client_submitted_info ?? [],
                'customer' => $sampleEntry->customer?->only(['id', 'name', 'code']),
                'lab' => $sampleEntry->lab?->only(['id', 'name', 'code']),
                'department' => $sampleEntry->department?->only(['id', 'name', 'code']),
                'warehouse' => $sampleEntry->warehouse?->only(['id', 'name', 'code', 'address']),
                'packaging' => $sampleEntry->packaging?->only(['id', 'name', 'description']),
                'received_by' => $sampleEntry->receivedBy?->only(['id', 'name']),
                'proposal' => $sampleEntry->proposal ? [
                    'id' => $sampleEntry->proposal->id,
                    'proposal_no' => $sampleEntry->proposal->proposal_no,
                    'status' => $sampleEntry->proposal->status,
                    'customer' => $sampleEntry->proposal->customer?->name,
                ] : null,
                'portal_request' => $sampleEntry->customerRequest ? [
                    'id' => $sampleEntry->customerRequest->id,
                    'reference' => $sampleEntry->customerRequest->reference,
                    'title' => $sampleEntry->customerRequest->title,
                    'status' => $sampleEntry->customerRequest->status,
                ] : null,
                'collection_product' => $sampleEntry->collectionProduct ? [
                    'id' => $sampleEntry->collectionProduct->id,
                    'code' => $sampleEntry->collectionProduct->code?->code,
                    'workflow_url' => $workflowLinks['collection_workflow_url'],
                    'product' => $sampleEntry->collectionProduct->product?->name,
                ] : null,
                'quality_certificate' => $qualityCertificate ? [
                    'id' => $qualityCertificate->id,
                    'code' => $qualityCertificate->code,
                    'show_url' => $workflowLinks['quality_certificate_show_url'],
                    'pdf_url' => $workflowLinks['quality_certificate_pdf_url'],
                ] : null,
                'workflow_links' => $workflowLinks,
                'discards' => $sampleEntry->discards->map(fn ($discard) => [
                    'id' => $discard->id,
                    'discard_method' => $discard->discard_method,
                    'qty' => $discard->qty,
                    'discarded_at' => optional($discard->discarded_at)?->toIso8601String(),
                    'discarded_by' => $discard->discardedBy?->name,
                ])->values(),
            ],
            'analyses' => $analyses,
            'linkedSampleIds' => $linkedSampleIds,
            'workflowSummary' => [
                'collection_product_id' => $sampleEntry->collection_product_id,
                'linked_lab_code_id' => data_get($sampleEntry->client_submitted_info, 'linked_lab_code_id'),
                'linked_lab_code' => $sampleEntry->collectionProduct?->code?->code,
                'linked_sample_count' => $linkedSampleIds->count(),
                'analysis_count' => $analyses->count(),
                'counter_analysis_count' => $analyses->filter(fn ($analysis) => (bool) $analysis['counter_analysis_id'])->count(),
                'quality_certificate_ready' => (bool) $qualityCertificate,
                'quality_control_release' => $qualityControlRelease,
                'can_decide' => auth()->user()->can('edit_samples') && ! session()->has('impersonate'),
                'analysis_queue_category' => $analysisQueueCategory,
                'next_action' => $this->buildSampleEntryNextAction($analysisQueueCategory, $qualityCertificate, $analyses),
                'links' => $workflowLinks,
            ],
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $analyses
     */
    private function resolveSampleEntryAnalysisQueueCategory(Collection $analyses): string
    {
        if ($analyses->isEmpty()) {
            return 'insert';
        }

        $stages = $analyses->pluck('workflow_stage');

        if ($stages->contains(fn ($stage) => in_array($stage, ['pending_results', 'insertion'], true))) {
            return 'insert';
        }

        if ($stages->contains('verification')) {
            return 'verify';
        }

        if ($stages->contains('approval')) {
            return 'approve';
        }

        return 'archived';
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $analyses
     * @return array<string, mixed>
     */
    private function buildSampleEntryNextAction(string $analysisQueueCategory, ?QualityCertificate $qualityCertificate, Collection $analyses): array
    {
        if (! $qualityCertificate && $analyses->isNotEmpty() && $analysisQueueCategory === 'archived') {
            return [
                'label' => 'Preparar certificado',
                'description' => 'Resultados aprovados. Verifique o boletim analítico e emita o certificado quando aplicável.',
                'url' => route('qualitycertificates.index'),
                'type' => 'certificate',
            ];
        }

        if ($qualityCertificate) {
            return [
                'label' => 'Abrir certificado emitido',
                'description' => 'O certificado já foi emitido para esta entrada.',
                'url' => route('qualitycertificates.show', $qualityCertificate),
                'type' => 'certificate_ready',
            ];
        }

        return [
            'label' => match ($analysisQueueCategory) {
                'verify' => 'Verificar resultados',
                'approve' => 'Validar resultados',
                'archived' => 'Rever análises concluídas',
                default => 'Inserir resultados',
            },
            'description' => 'Abrir a fila operacional correspondente ao estado actual desta entrada.',
            'url' => route('analysis.index', ['category' => $analysisQueueCategory]),
            'type' => 'analysis',
        ];
    }

    /**
     * Store a newly created sample entry
     */
    public function store(StoreSampleEntryRequest $request): RedirectResponse
    {
        $sample = $this->registerSamples(collect([$request->validated()]), 'sample')->sole();

        return back()->with([
            'message' => 'A amostra foi registada com sucesso.',
            'type' => 'success',
            'sample_id' => $sample->id,
            'internal_qc_id' => $this->qualityReview->appliesTo($sample) ? $sample->id : null,
        ]);
    }

    public function receive(ReceivePortalSamplesRequest $request, int $id, PortalSampleIntake $intake): RedirectResponse
    {
        [$samples, $ticket] = DB::transaction(function () use ($request, $id, $intake): array {
            $lab = $this->laboratoryAccess->activeLabId();
            $operator = $this->mutationAccess->operator($request->user()->id, $lab, 'add_samples');
            $ticket = $intake->find($lab, $id, true);
            $delivery = $intake->receipt($ticket, $operator, $request->validated());

            $samples = $this->registerSamples($delivery['payloads'], 'rows', $ticket, $delivery['snapshot']);
            if (! $intake->review($ticket, null)['approved']) {
                throw ValidationException::withMessages([
                    'revision' => 'O catálogo mudou durante o registo. Reveja o pedido antes de receber as amostras.',
                ]);
            }

            return [$samples, $ticket];
        });

        if ($request->has('codes')) {
            $rows = $request->validated('rows');
            Inertia::flash('delivery', [
                'id' => $ticket->id, 'reference' => $ticket->reference,
                'progress' => $ticket->intakeProgress(),
                'samples' => $samples->map(fn (VAPSampleEntry $entry, int $index): array => [
                    'code' => $entry->code, 'name' => $entry->name,
                    'position' => (int) $rows[$index] + 1,
                ])->values()->all(),
            ]);

            return to_route('vap_samples.scan');
        }

        Inertia::flash('intake', [
            'id' => $id,
            'title' => 'Recepção registada', 'message' => 'Amostras registadas neste pedido: '.$samples->count().'.',
        ]);

        return to_route('vap_samples.review', $id);
    }

    public function bulkStore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'samples' => ['required', 'array', 'min:1', 'max:50'],
            'samples.*' => ['required', 'array'],
        ]);

        $payloads = collect($validated['samples'])->values()->map(function (array $samplePayload, int $index): array {
            $payload = $this->validateEntryRow($this->normalizeManualBatchSamplePayload($samplePayload), $index + 1, 'samples');
            $payload['client_submitted_info'] = array_replace($payload['client_submitted_info'] ?? [], [
                'manual_batch' => true,
                'manual_batch_registered_at' => now()->toIso8601String(),
                'manual_batch_registered_by_id' => auth()->id(),
            ]);

            return $payload;
        });

        $samples = $this->registerSamples($payloads, 'samples');

        return back()->with([
            'message' => $samples->count() === 1
                ? 'A amostra da fila manual foi registada com sucesso.'
                : $samples->count().' amostras da fila manual foram registadas com sucesso.',
            'type' => 'success',
            'sample_id' => $samples->first()->id,
        ]);
    }

    public function update(
        StoreSampleEntryRequest $request,
        VAPSampleEntry $sampleEntry,
        UpdateSampleEntry $updateSampleEntry,
    ): RedirectResponse {
        $validated = $request->validated();
        $result = $updateSampleEntry->execute($this->laboratoryAccess->activeLabId(), $sampleEntry->id, $request->user()->id, $validated);
        $sampleEntry = $result['sample'];
        $previousStatus = $result['previous_status'];
        $this->sendSampleTrackingNotifications(
            $sampleEntry,
            $previousStatus !== $sampleEntry->status ? 'status_updated' : 'updated',
            ['previous_status' => $previousStatus]
        );
        $this->workflowNotifier->notifySampleCollectionLinked($sampleEntry, $request->user());

        return redirect()->back()->with([
            'message' => 'A amostra foi actualizada com sucesso.',
            'sample_id' => $sampleEntry->id,
            'internal_qc_id' => $this->qualityReview->appliesTo($sampleEntry) ? $sampleEntry->id : null,
            'type' => 'success',
        ]);
    }

    public function downloadImportTemplate()
    {
        return Excel::download(
            new VAPSampleEntriesTemplateExport($this->laboratoryAccess->activeLabId()),
            'sample-entry-import-template-'.now()->format('Ymd-His').'.xlsx'
        );
    }

    public function import(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'],
        ]);

        $import = new VAPSampleEntriesImport;
        Excel::import($import, $validated['file']);

        if ($import->rows()->isEmpty()) {
            throw ValidationException::withMessages([
                'file' => 'O ficheiro não contém linhas para importar.',
            ]);
        }

        $payloads = $import->rows()->map(function (array $row, int $index): array {
            $payload = $this->sampleEntryPayloadFromImportRow($row, $index + 2);
            $payload = $this->validateEntryRow($payload, $index + 2, 'file');

            $payload['client_submitted_info'] = array_replace($payload['client_submitted_info'] ?? [], [
                'imported_from_spreadsheet' => true,
                'imported_at' => now()->toIso8601String(),
                'imported_by_id' => auth()->id(),
            ]);

            return $payload;
        });

        $samples = $this->registerSamples($payloads, 'file');

        return back()->with([
            'message' => sprintf(
                'Amostras importadas: %d. Ligadas ao fluxo de colheita e análise: %d.',
                $samples->count(),
                $samples->whereNotNull('collection_product_id')->count()
            ),
            'type' => 'success',
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $payloads
     * @param  array<string, mixed>|null  $snapshot
     * @return Collection<int, VAPSampleEntry>
     */
    private function registerSamples(Collection $payloads, string $errorField, ?CustomerRequest $approved = null, ?array $snapshot = null): Collection
    {
        $this->ensureUniqueBatchCodes($payloads, $errorField);
        $lab = $this->laboratoryAccess->activeLabId();

        try {
            return DB::transaction(function () use ($payloads, $lab, $approved, $snapshot): Collection {
                $operator = $this->mutationAccess->operator((int) auth()->id(), $lab, 'add_samples');

                return $payloads->map(function (array $payload) use ($operator, $lab, $approved, $snapshot): VAPSampleEntry {
                    $this->qualificationGate->ensure($operator, 'sample_intake_validation', $payload['department_id'] ?? null, $lab);
                    $portalRequest = $approved ?? $this->resolvePortalRequest($payload);
                    $proposal = isset($payload['proposal_id'])
                        ? Proposal::query()->where('lab_id', $lab)->lockForUpdate()->findOrFail($payload['proposal_id'])
                        : null;
                    $payload = $this->preparePayload->execute($payload, $portalRequest, proposal: $proposal, approvedSnapshot: $snapshot);

                    $sample = VAPSampleEntry::query()->create([
                        ...$payload,
                        'received_by_id' => $operator->id,
                        'received_by_label' => $operator->name,
                        'sample_year' => now()->year,
                    ]);

                    $this->collectionFlow->sync($sample->fresh());
                    $this->markPortalRequestAsValidated($portalRequest, $sample);
                    $sample = $sample->fresh(['collectionProduct.code', 'warehouse', 'receivedBy']);
                    $this->sendSampleTrackingNotifications($sample, 'created');
                    $this->workflowNotifier->notifySampleCollectionLinked($sample, $operator);

                    return $sample;
                });
            });
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages([
                $errorField => 'Não foi possível concluir a recepção. Verifique a fila de amostras antes de repetir o registo.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeManualBatchSamplePayload(array $payload): array
    {
        $payload['code'] = filled($payload['code'] ?? null) ? $payload['code'] : null;
        $payload['collection_product_id'] = $payload['collection_product_id'] ?? null;
        $payload['status'] = $payload['status'] ?? 'POR_INICIAR';
        $payload['received_at'] = $payload['received_at'] ?? now()->toDateTimeString();

        return $payload;
    }

    public function destroy(VAPSampleEntry $sampleEntry): RedirectResponse
    {
        abort_if(request()->session()->has('impersonate') || ! auth()->user()->can('delete_samples'), 403);
        DB::transaction(function () use ($sampleEntry): void {
            $labId = $this->laboratoryAccess->activeLabId();
            $this->mutationAccess->operator(auth()->id(), $labId, 'delete_samples');
            $sample = $this->laboratoryAccess->samples()->lockForUpdate()->findOrFail($sampleEntry->id);
            if (ReagentQualityControl::forEntry($sample)->contains('pending', true)) {
                throw ValidationException::withMessages(['sample' => 'Conclua a avaliação dos reagentes antes de arquivar a amostra de CQ.']);
            }
            if (CalibrationQualityLinks::forLot($sample)->contains(CalibrationQualityLinks::pending(...))) {
                throw ValidationException::withMessages(['sample' => 'Conclua a avaliação de rastreabilidade antes de arquivar a amostra de CQ.']);
            }
            if (EnvironmentalImpacts::forLot($sample)->contains(EnvironmentalImpacts::pending(...))) {
                throw ValidationException::withMessages(['sample' => 'Avalie os desvios ambientais associados antes de arquivar a amostra de CQ.']);
            }
            if (ProficiencyImpacts::forLot($sample)->contains(ProficiencyImpacts::pending(...))) {
                throw ValidationException::withMessages(['sample' => 'Conclua o seguimento do ensaio de proficiência antes de arquivar a amostra de CQ.']);
            }
            if (VAPNonConformity::query()->where('lab_id', $labId)->where('qc_sample_entry_id', $sample->id)
                ->where('status', '<>', 'closed')->exists()) {
                throw ValidationException::withMessages(['sample' => 'Encerre as não conformidades associadas antes de arquivar a amostra de CQ.']);
            }

            $clientInfo = $sample->client_submitted_info ?? [];
            $clientInfo['archived_by'] = [
                'user_id' => auth()->id(),
                'user_name' => auth()->user()?->name,
                'archived_at' => now()->toIso8601String(),
                'reason' => request()->string('reason')->trim()->toString() ?: 'manual_archive',
            ];
            $sample->forceFill(['client_submitted_info' => $clientInfo])->saveOrFail();
            $sample->deleteOrFail();
        }, 3);

        return redirect()->route('vap_samples.index')->with([
            'message' => 'A entrada de amostra foi arquivada com rastreabilidade.',
            'type' => 'success',
        ]);
    }

    public function updateInternalQualityControlDecision(
        UpdateInternalQualityControlDecisionRequest $request,
        VAPSampleEntry $sampleEntry
    ) {
        [$sampleEntry, $decisionRecord] = DB::transaction(function () use ($request, $sampleEntry): array {
            $labId = $this->laboratoryAccess->activeLabId();
            $this->mutationAccess->operator((int) $request->user()->id, $labId, 'edit_samples');
            $sampleEntry = VAPSampleEntry::query()->where('lab_id', $labId)
                ->lockForUpdate()->findOrFail($sampleEntry->id);
            if (! $this->qualityReview->appliesTo($sampleEntry)) {
                throw ValidationException::withMessages([
                    'decision' => 'A decisão de CQ interno só pode ser registada em amostras internas de matéria-prima.',
                ]);
            }

            $validated = $request->validated();
            ['gate' => $releaseGate, 'snapshot' => $snapshot] = $this->qualityReview->inspect($sampleEntry);
            if (! hash_equals($releaseGate['revision'], $validated['revision'])) {
                throw ValidationException::withMessages([
                    'revision' => 'A amostra, os resultados ou a decisão mudaram. Actualize e reveja a evidência antes de confirmar.',
                ]);
            }

            $previous = data_get($releaseGate, 'current_decision.decision');
            $review = $validated['decision'] === 'review_completed';
            if (! in_array($validated['decision'], $releaseGate['allowed_decisions'], true)) {
                throw ValidationException::withMessages(['decision' => $releaseGate['message']]);
            }

            $decisionRecord = [
                'previous_decision' => $previous,
                'evidence' => $releaseGate['evidence'],
                'reference' => $review ? $validated['reference'] : null,
                'lot' => data_get($sampleEntry->client_submitted_info, 'lot'),
                'decision' => $validated['decision'],
                'label' => $this->finalQualityControlDecisionLabel($validated['decision']),
                'notes' => $validated['notes'] ?? null,
                'decided_at' => now()->toIso8601String(),
                'decided_by_id' => auth()->id(),
                'decided_by_name' => auth()->user()?->name,
                'gate_status_at_decision' => $releaseGate['status'] ?? null,
                'gate_totals_at_decision' => $releaseGate['totals'] ?? [],
            ];

            $clientInfo = $sampleEntry->client_submitted_info ?? [];
            $history = collect(data_get($clientInfo, 'qc_release_history', []))
                ->filter(fn ($item) => is_array($item))
                ->push($decisionRecord)
                ->values()
                ->all();

            if (! $review) {
                $clientInfo['qc_release'] = $decisionRecord;
                $sampleEntry->qc_recheck_required_at = null;
            }
            $clientInfo['qc_release_history'] = $history;

            if (! $sampleEntry->forceFill(['client_submitted_info' => $clientInfo])->save()) {
                throw new \LogicException('A decisão de CQ não foi guardada.');
            }

            $audit = activity('internal_quality_control')->by($request->user())->performedOn($sampleEntry)
                ->event($review ? 'review_completed' : 'decision_recorded')
                ->withProperties([...$decisionRecord, 'snapshot' => $snapshot])
                ->log($review ? 'Documentou a revisão técnica de controlo interno.' : 'Registou uma decisão de controlo interno.');
            if (! $audit?->exists) {
                throw new \LogicException('A auditoria da decisão de CQ não foi guardada.');
            }

            return [$sampleEntry, $decisionRecord];
        }, 3);

        if ($decisionRecord['decision'] === 'review_completed') {
            return back()->with(['message' => 'Revisão registada. A libertação continua a exigir uma decisão.', 'type' => 'success']);
        }

        $this->sendSampleTrackingNotifications(
            $sampleEntry->fresh(['collectionProduct.code', 'warehouse', 'receivedBy']),
            'quality_control_decision',
            ['decision_label' => $decisionRecord['label']]
        );

        return redirect()->back()->with([
            'message' => ($sampleEntry->code ?: $sampleEntry->name).' · '.$decisionRecord['label'].'. Decisão registada.',
            'type' => 'success',
        ]);
    }

    private function finalQualityControlDecisionLabel(string $decision): string
    {
        return match ($decision) {
            'review_completed' => 'Revisão técnica concluída',
            'review_due' => 'Reavaliação pendente',
            default => InternalQualityControlReview::DECISIONS[$decision] ?? 'Decisão registada',
        };
    }

    private function collectionProductWorkflowUrl(VAPSampleEntry $sampleEntry): ?string
    {
        if (! $sampleEntry->collection_product_id) {
            return null;
        }

        $collectionType = data_get($sampleEntry->client_submitted_info, 'linked_collection_type', 'direct');

        return $collectionType === 'programmed'
            ? route('programmedcollections.show', $sampleEntry->collection_product_id)
            : route('directcollections.show', $sampleEntry->collection_product_id);
    }

    /**
     * Generate sample entry PDF
     */
    public function generatePdf(VAPSampleEntry $sampleEntry)
    {
        $sampleEntry->load(['customer', 'lab', 'department', 'warehouse', 'packaging', 'receivedBy']);

        $pdf = PDF::loadView('PDFs.sample-entry', [
            'sample' => $sampleEntry,
            'settings' => app(GeneralSettings::class),
            'date' => now()->format('d/m/Y'),
            'time' => now()->format('H:i:s'),
        ]);

        $filename = "sample-entry-{$sampleEntry->code}-".now()->format('Ymd-His').'.pdf';

        return PdfResponse::download($pdf, $filename);
    }

    /**
     * @return array<string, int>
     */
    private function intakeCounts(): array
    {
        $today = today()->toImmutable();
        $samples = $this->laboratoryAccess->samples()->selectRaw(<<<'SQL'
            COUNT(*) AS total_samples,
            COUNT(*) FILTER (WHERE status = 'POR_INICIAR') AS pending_analysis,
            COUNT(*) FILTER (WHERE status = 'EN_PROGRESO') AS in_progress,
            COUNT(*) FILTER (WHERE status = 'COMPLETADO') AS completed_analysis,
            COUNT(*) FILTER (WHERE created_at >= ? AND created_at < ?) AS today_samples,
            COUNT(*) FILTER (WHERE created_at >= ? AND created_at < ?) AS week_samples,
            COUNT(*) FILTER (WHERE sample_type IN ('MATERIA_PRIMA', 'RAW_MATERIAL')) AS raw_material_samples,
            COUNT(*) FILTER (WHERE sample_type IN ('MATERIA_PRIMA', 'RAW_MATERIAL')
                AND client_submitted_info->>'request_origin' = 'internal') AS internal_qc_samples
            SQL, [$today, $today->addDay(), $today->startOfWeek(), $today->startOfWeek()->addWeek()])->toBase()->first();
        $month = $today->startOfMonth();
        $discards = $this->laboratoryAccess->discards()->selectRaw(<<<'SQL'
            COUNT(*) AS total_discarded,
            COUNT(*) FILTER (WHERE created_at >= ? AND created_at < ?) AS discarded_this_month
            SQL, [$month, $month->addMonth()])->toBase()->first();

        return (array) $samples + (array) $discards;
    }

    public function stats(): JsonResponse
    {
        $stats = [
            ...Arr::only($this->intakeCounts(), ['total_samples', 'pending_analysis', 'completed_analysis', 'total_discarded', 'discarded_this_month']),
            'by_sample_type' => $this->laboratoryAccess->samples()->select('sample_type', DB::raw('count(*) as total'))
                ->groupBy('sample_type')
                ->get(),
            'by_status' => $this->laboratoryAccess->samples()->select('status', DB::raw('count(*) as total'))
                ->groupBy('status')
                ->get(),
        ];

        return response()->json($stats);
    }

    /**
     * @return array<string, string>
     */
    private function sampleReportFilters(Request $request): array
    {
        return [
            'date_from' => $request->string('date_from')->value() ?: $request->string('start_date')->value(),
            'date_to' => $request->string('date_to')->value() ?: $request->string('end_date')->value(),
            'status' => $request->string('status')->value(),
            'sample_type' => $request->string('sample_type')->value(),
            'sample_scope' => $request->string('sample_scope')->value(),
            'qc_release' => $request->string('qc_release')->value(),
            'customer_id' => $request->string('customer_id')->value(),
            'lab_id' => $request->string('lab_id')->value(),
            'department_id' => $request->string('department_id')->value(),
            'discard_method' => $request->string('discard_method')->value(),
        ];
    }

    /**
     * @param  Builder<VAPSampleEntry>  $query
     * @return Builder<VAPSampleEntry>
     */
    private function applySampleReportFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['date_from'], function (Builder $query, string $dateFrom) {
                $query->whereDate('received_at', '>=', $dateFrom);
            })
            ->when($filters['date_to'], function (Builder $query, string $dateTo) {
                $query->whereDate('received_at', '<=', $dateTo);
            })
            ->when($filters['status'], function (Builder $query, string $status) {
                $query->where('status', $status);
            })
            ->when($filters['sample_type'], function (Builder $query, string $sampleType) {
                $query->where('sample_type', $sampleType);
            })
            ->when($filters['sample_scope'], function (Builder $query, string $sampleScope) {
                $this->applySampleScopeFilter($query, $sampleScope);
            })
            ->when($filters['qc_release'], function (Builder $query, string $qcRelease) {
                $this->applyQualityControlReleaseFilter($query, $qcRelease);
            })
            ->when($filters['customer_id'], function (Builder $query, string $customerId) {
                $query->where('customer_id', $customerId);
            })
            ->when($filters['lab_id'], function (Builder $query, string $labId) {
                $query->where('lab_id', $labId);
            })
            ->when($filters['department_id'], function (Builder $query, string $departmentId) {
                $query->where('department_id', $departmentId);
            });
    }

    /**
     * @param  Builder<VAPSampleDiscard>  $query
     * @return Builder<VAPSampleDiscard>
     */
    private function applyDiscardReportFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['date_from'], function (Builder $query, string $dateFrom) {
                $query->whereDate('discarded_at', '>=', $dateFrom);
            })
            ->when($filters['date_to'], function (Builder $query, string $dateTo) {
                $query->whereDate('discarded_at', '<=', $dateTo);
            })
            ->when($filters['discard_method'], function (Builder $query, string $discardMethod) {
                $query->where('discard_method', $discardMethod);
            })
            ->when($filters['lab_id'], function (Builder $query, string $labId) {
                $query->where(function (Builder $nested) use ($labId) {
                    $nested->where('lab_id', $labId)
                        ->orWhereHas('sample', function (Builder $sampleQuery) use ($labId) {
                            $sampleQuery->where('lab_id', $labId);
                        });
                });
            })
            ->when($filters['department_id'], function (Builder $query, string $departmentId) {
                $query->where(function (Builder $nested) use ($departmentId) {
                    $nested->where('department_id', $departmentId)
                        ->orWhereHas('sample', function (Builder $sampleQuery) use ($departmentId) {
                            $sampleQuery->where('department_id', $departmentId);
                        });
                });
            })
            ->when($filters['customer_id'], function (Builder $query, string $customerId) {
                $query->whereHas('sample', function (Builder $sampleQuery) use ($customerId) {
                    $sampleQuery->where('customer_id', $customerId);
                });
            })
            ->when($filters['sample_type'], function (Builder $query, string $sampleType) {
                $query->whereHas('sample', function (Builder $sampleQuery) use ($sampleType) {
                    $sampleQuery->where('sample_type', $sampleType);
                });
            })
            ->when($filters['status'], function (Builder $query, string $status) {
                $query->whereHas('sample', function (Builder $sampleQuery) use ($status) {
                    $sampleQuery->where('status', $status);
                });
            })
            ->when($filters['sample_scope'], function (Builder $query, string $sampleScope) {
                $query->whereHas('sample', function (Builder $sampleQuery) use ($sampleScope) {
                    $this->applySampleScopeFilter($sampleQuery, $sampleScope);
                });
            })
            ->when($filters['qc_release'], function (Builder $query, string $qcRelease) {
                $query->whereHas('sample', function (Builder $sampleQuery) use ($qcRelease) {
                    $this->applyQualityControlReleaseFilter($sampleQuery, $qcRelease);
                });
            });
    }

    /**
     * @param  Builder<VAPSampleEntry>  $query
     * @return Builder<VAPSampleEntry>
     */
    private function applySampleScopeFilter(Builder $query, string $sampleScope): Builder
    {
        return match ($sampleScope) {
            'internal_qc' => $query->internalRawMaterialQualityControl(),
            'internal' => $query->where('client_submitted_info->request_origin', 'internal'),
            'client' => $query->where(function (Builder $nested) {
                $nested->where('client_submitted_info->request_origin', 'client')
                    ->orWhereNull('client_submitted_info->request_origin');
            }),
            default => $query,
        };
    }

    /**
     * @param  Builder<VAPSampleEntry>  $query
     * @return Builder<VAPSampleEntry>
     */
    private function applyQualityControlReleaseFilter(Builder $query, string $qcRelease): Builder
    {
        return $this->qualityQueue->filter($query, $qcRelease);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleQualityControlPayload(VAPSampleEntry $sample): array
    {
        $clientInfo = $sample->client_submitted_info ?? [];
        $qualityControlPath = data_get($clientInfo, 'quality_control_path', []);
        $finalDecision = $sample->qualityControlDecision();
        $isInternalQualityControl = $this->qualityReview->appliesTo($sample);

        return [
            'is_internal_qc' => $isInternalQualityControl,
            'path_name' => data_get($qualityControlPath, 'name'),
            'discipline' => data_get($clientInfo, 'analysis_discipline'),
            'purpose' => data_get($clientInfo, 'quality_control_purpose'),
            'decision' => data_get($clientInfo, 'qc_decision'),
            'final_decision' => $finalDecision,
            'final_decision_label' => $finalDecision ? $this->finalQualityControlDecisionLabel((string) $finalDecision) : null,
            'final_decision_notes' => data_get($clientInfo, 'qc_release.notes'),
            'final_decision_at' => data_get($clientInfo, 'qc_release.decided_at'),
            'final_decision_by' => data_get($clientInfo, 'qc_release.decided_by_name'),
            'material_category' => data_get($clientInfo, 'material_category'),
            'lot' => data_get($clientInfo, 'lot'),
            'batch' => data_get($clientInfo, 'batch'),
            'supplier_name' => data_get($clientInfo, 'supplier_name'),
            'follows_normal_analysis_flow' => (bool) data_get($qualityControlPath, 'follows_normal_analysis_flow', false),
        ];
    }

    /**
     * @param  Builder<VAPSampleEntry>  $sampleQuery
     * @return array<string, mixed>
     */
    private function buildInternalQualityControlReport(Builder $sampleQuery): array
    {
        $baseQuery = (clone $sampleQuery)->internalRawMaterialQualityControl();

        return [
            ...$this->qualityQueue->totals($sampleQuery),
            'samples' => (clone $baseQuery)->with(['customer:id,name', 'department:id,name'])
                ->latest('received_at')
                ->limit(6)
                ->get()
                ->map(function (VAPSampleEntry $sample) {
                    return [
                        'id' => $sample->id,
                        'name' => $sample->name,
                        'code' => $sample->code,
                        'status' => $sample->status,
                        'sample_type' => $sample->sample_type,
                        'received_at' => optional($sample->received_at)?->toIso8601String(),
                        'customer' => $sample->customer?->only(['id', 'name']),
                        'department' => $sample->department?->only(['id', 'name']),
                        'collection_product_id' => $sample->collection_product_id,
                        'quality_control' => $this->sampleQualityControlPayload($sample),
                    ];
                })
                ->values(),
        ];
    }

    public function export(Request $request)
    {
        $filters = $this->sampleReportFilters($request);
        $samples = $this->applySampleReportFilters(
            $this->laboratoryAccess->samples()->with(['customer', 'lab', 'department', 'warehouse', 'packaging']),
            $filters
        )
            ->latest('received_at')
            ->get();

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="samples-'.now()->format('Ymd-His').'.csv"',
        ];

        $callback = function () use ($samples) {
            $file = fopen('php://output', 'w');

            // CSV headers
            fputcsv($file, [
                'ID',
                'Code',
                'Name',
                'Sample Type',
                'Customer',
                'Laboratory',
                'Department',
                'Warehouse',
                'Status',
                'Received Date',
                'Analysis Start',
                'Analysis End',
                'Request Origin',
                'QC Discipline',
                'QC Purpose',
                'QC Decision',
                'QC Final Decision',
                'QC Final Decision At',
                'QC Final Decision By',
                'QC Final Decision Notes',
                'Material Category',
                'Lot',
                'Batch',
                'Supplier',
                'Created At',
            ]);

            // CSV data
            foreach ($samples as $sample) {
                fputcsv($file, [
                    $sample->id,
                    $sample->code,
                    $sample->name,
                    $sample->sample_type,
                    $sample->customer->name ?? 'N/A',
                    $sample->lab->name ?? 'N/A',
                    $sample->department->name ?? 'N/A',
                    $sample->warehouse->name ?? 'N/A',
                    $sample->status,
                    $sample->received_at ? $sample->received_at->format('Y-m-d H:i:s') : 'N/A',
                    $sample->analysis_start_date ? $sample->analysis_start_date->format('Y-m-d H:i:s') : 'N/A',
                    $sample->analysis_end_date ? $sample->analysis_end_date->format('Y-m-d H:i:s') : 'N/A',
                    data_get($sample->client_submitted_info, 'request_origin', 'client'),
                    data_get($sample->client_submitted_info, 'analysis_discipline', 'N/A'),
                    data_get($sample->client_submitted_info, 'quality_control_purpose', 'N/A'),
                    data_get($sample->client_submitted_info, 'qc_decision', 'N/A'),
                    ($finalDecision = $sample->qualityControlDecision())
                        ? $this->finalQualityControlDecisionLabel((string) $finalDecision)
                        : 'N/A',
                    data_get($sample->client_submitted_info, 'qc_release.decided_at', 'N/A'),
                    data_get($sample->client_submitted_info, 'qc_release.decided_by_name', 'N/A'),
                    data_get($sample->client_submitted_info, 'qc_release.notes', 'N/A'),
                    data_get($sample->client_submitted_info, 'material_category', 'N/A'),
                    data_get($sample->client_submitted_info, 'lot', 'N/A'),
                    data_get($sample->client_submitted_info, 'batch', 'N/A'),
                    data_get($sample->client_submitted_info, 'supplier_name', 'N/A'),
                    $sample->created_at->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Display consolidated VAP sample reports.
     */
    public function reports(Request $request)
    {
        $filters = $this->sampleReportFilters($request);

        $sampleQuery = $this->applySampleReportFilters(
            $this->laboratoryAccess->samples()
                ->with(['customer:id,name', 'lab:id,name', 'department:id,name', 'warehouse:id,name']),
            $filters
        );

        $discardQuery = $this->applyDiscardReportFilters(
            $this->laboratoryAccess->discards()
                ->with([
                    'sample' => fn (BelongsTo $query) => $query->withTrashed()->select('id', 'name', 'code', 'status', 'sample_type', 'customer_id', 'lab_id', 'department_id', 'client_submitted_info'),
                    'sample.customer:id,name',
                    'sample.lab:id,name',
                    'sample.department:id,name',
                    'discardedBy:id,name',
                    'lab:id,name',
                    'department:id,name',
                ]),
            $filters
        );

        $totalSamples = (clone $sampleQuery)->count();
        $completedSamples = (clone $sampleQuery)->where('status', 'COMPLETADO')->count();
        $pendingSamples = (clone $sampleQuery)->where('status', 'POR_INICIAR')->count();
        $inProgressSamples = (clone $sampleQuery)->where('status', 'EN_PROGRESO')->count();
        $totalDiscards = (clone $discardQuery)->count();

        $averageTurnaroundHours = round(
            (float) ((clone $sampleQuery)
                ->whereNotNull('received_at')
                ->whereNotNull('analysis_end_date')
                ->selectRaw('AVG(EXTRACT(EPOCH FROM (analysis_end_date - received_at)) / 3600.0) as avg_hours')
                ->value('avg_hours') ?? 0),
            1
        );
        $internalQualityControl = $this->buildInternalQualityControlReport(clone $sampleQuery);

        $statusBreakdown = (clone $sampleQuery)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => $row->status,
                'total' => (int) $row->total,
            ]);

        $sampleTypeBreakdown = (clone $sampleQuery)
            ->select('sample_type', DB::raw('count(*) as total'))
            ->groupBy('sample_type')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => $row->sample_type ?: 'N/A',
                'total' => (int) $row->total,
            ]);

        $discardMethodBreakdown = (clone $discardQuery)
            ->select('discard_method', DB::raw('count(*) as total'))
            ->groupBy('discard_method')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => $row->discard_method ?: 'N/A',
                'total' => (int) $row->total,
            ]);

        $sampleTimeline = (clone $sampleQuery)
            ->selectRaw('DATE(received_at) as report_date, COUNT(*) as total')
            ->whereNotNull('received_at')
            ->groupBy('report_date')
            ->orderBy('report_date')
            ->get()
            ->map(fn ($row) => [
                'date' => $row->report_date,
                'total' => (int) $row->total,
            ]);

        $samples = (clone $sampleQuery)
            ->latest('received_at')
            ->paginate(10, ['*'], 'samples_page')
            ->withQueryString()
            ->through(function (VAPSampleEntry $sample) {
                return [
                    'id' => $sample->id,
                    'name' => $sample->name,
                    'code' => $sample->code,
                    'sample_type' => $sample->sample_type,
                    'status' => $sample->status,
                    'received_at' => optional($sample->received_at)?->toIso8601String(),
                    'analysis_start_date' => optional($sample->analysis_start_date)?->toIso8601String(),
                    'analysis_end_date' => optional($sample->analysis_end_date)?->toIso8601String(),
                    'customer' => $sample->customer?->only(['id', 'name']),
                    'lab' => $sample->lab?->only(['id', 'name']),
                    'department' => $sample->department?->only(['id', 'name']),
                    'warehouse' => $sample->warehouse?->only(['id', 'name']),
                    'collection_product_id' => $sample->collection_product_id,
                    'quality_control' => $this->sampleQualityControlPayload($sample),
                ];
            });

        $discards = (clone $discardQuery)
            ->latest('discarded_at')
            ->paginate(10, ['*'], 'discards_page')
            ->withQueryString()
            ->through(function (VAPSampleDiscard $discard) {
                return [
                    'id' => $discard->id,
                    'discard_method' => $discard->discard_method,
                    'qty' => $discard->qty,
                    'discarded_at' => optional($discard->discarded_at)?->toIso8601String(),
                    'discarded_by' => $discard->discardedBy?->only(['id', 'name']),
                    'lab' => $discard->lab?->only(['id', 'name']) ?? $discard->sample?->lab?->only(['id', 'name']),
                    'department' => $discard->department?->only(['id', 'name']) ?? $discard->sample?->department?->only(['id', 'name']),
                    'sample' => $discard->sample ? [
                        'id' => $discard->sample->id,
                        'name' => $discard->sample->name,
                        'code' => $discard->sample->code,
                        'status' => $discard->sample->status,
                        'sample_type' => $discard->sample->sample_type,
                        'customer' => $discard->sample->customer?->only(['id', 'name']),
                    ] : null,
                ];
            });

        return Inertia::render('VAPSamples/Reports', [
            'title' => 'Relatórios de Amostras',
            'filters' => $filters,
            'summary' => [
                'total_samples' => $totalSamples,
                'completed_samples' => $completedSamples,
                'pending_samples' => $pendingSamples,
                'in_progress_samples' => $inProgressSamples,
                'total_discards' => $totalDiscards,
                'discard_rate' => $totalSamples > 0 ? round(($totalDiscards / $totalSamples) * 100, 1) : 0,
                'avg_turnaround_hours' => $averageTurnaroundHours,
                'internal_qc_samples' => $internalQualityControl['total'],
            ],
            'internalQualityControl' => $internalQualityControl,
            'samples' => $samples,
            'discards' => $discards,
            'statusBreakdown' => $statusBreakdown,
            'sampleTypeBreakdown' => $sampleTypeBreakdown,
            'discardMethodBreakdown' => $discardMethodBreakdown,
            'sampleTimeline' => $sampleTimeline,
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name']),
            'labs' => VAPLab::whereKey($this->laboratoryAccess->activeLabId())->get(['id', 'name']),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'discardMethods' => $this->laboratoryAccess->discards()
                ->select('discard_method')
                ->distinct()
                ->orderBy('discard_method')
                ->pluck('discard_method')
                ->filter()
                ->values(),
            'sampleTypes' => $this->laboratoryAccess->samples()
                ->select('sample_type')
                ->distinct()
                ->orderBy('sample_type')
                ->pluck('sample_type')
                ->filter()
                ->values(),
            'generatedAt' => Carbon::now()->toIso8601String(),
        ]);
    }

    /**
     * @param  Collection<int, string>  $profiles
     * @param  array{portal_search?:?string,portal_stage?:?string,portal_page?:int}  $filters
     */
    private function pendingPortalAnalysisRequests(Collection $profiles, array $filters): LengthAwarePaginator
    {
        return CustomerRequest::query()
            ->forLaboratory($this->laboratoryAccess->activeLabId())
            ->with(['customer:id,name', 'warehouse:id,name,address,customer_id,email_verified_at'])
            ->awaitingIntake($filters['portal_stage'] ?? null)
            ->matchingRequest($filters['portal_search'] ?? null)
            ->latest('submitted_at')->latest('id')
            ->paginate(4, pageName: 'portal_page')
            ->appends($filters)
            ->through(function (CustomerRequest $request) use ($profiles): array {
                $details = collect($request->extra_data);
                $remaining = collect($request->intakeRows())->where('received', false);
                $canReview = $request->customer && $request->warehouse?->email_verified_at
                    && $request->customer_id === $request->warehouse->customer_id;
                $requiresReview = $request->requiresIntakeReview();

                return [
                    ...$request->only(['id', 'reference', 'title', 'customer_id', 'warehouse_id']),
                    'customer' => $request->customer?->name,
                    'warehouse' => $request->warehouse?->name ?: $request->warehouse?->address,
                    'preferred_date' => $request->preferred_date?->format('Y-m-d'),
                    'product' => data_get($details, 'intake_approval.scope.product_name') ?? $details->get('product_name'),
                    'can_review' => $canReview,
                    'requires_review' => $requiresReview,
                    'awaiting_correction' => $request->pendingCorrection() !== null,
                    'approved_at' => data_get($details, 'intake_approval.approved_at'),
                    'remaining_sample_count' => $remaining->count(),
                    'requested_profile_names' => collect($details->get('requested_profiles', []))
                        ->map(fn ($id) => $profiles->get($id, 'Perfil #'.$id))->values(),
                    ...($requiresReview ? [] : [
                        'description' => $request->description,
                        'details' => $details->only(['sample_name', 'product_name', 'product_id', 'matrix', 'matrix_id', 'lot',
                            'packaging', 'packaging_id', 'quantity', 'notes', 'requested_profiles']),
                        'next_sample_row' => $remaining->first(),
                    ]),
                ];
            });
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function sampleEntryPayloadFromImportRow(array $row, int $rowNumber): array
    {
        $requestOrigin = $this->normalizedImportChoice(
            $this->importString($row, ['request_origin', 'origem_do_trabalho', 'origem_do_pedido']),
            [
                'cliente' => 'client',
                'client' => 'client',
                'externo' => 'client',
                'interna' => 'internal',
                'interno' => 'internal',
                'internal' => 'internal',
            ],
            'client'
        );
        $collectionType = $this->normalizedImportChoice(
            $this->importString($row, ['collection_type', 'fluxo_de_colheita', 'tipo_de_colheita']),
            [
                'directa', 'direta' => 'direct',
                'directa' => 'direct',
                'direct' => 'direct',
                'imediata' => 'direct',
                'programada' => 'programmed',
                'programmed' => 'programmed',
                'planeada' => 'programmed',
            ],
            'direct'
        );
        $productId = $this->importEntityId(Product::class, $row, $rowNumber, ['product_id', 'produto_id'], [
            'product_name' => 'name',
            'produto' => 'name',
            'nome_do_produto' => 'name',
        ], false);
        $product = $productId ? Product::query()->find($productId) : null;
        $matrixId = $this->importEntityId(Matrix::class, $row, $rowNumber, ['matrix_id', 'matriz_id'], [
            'matrix_name' => 'description',
            'matrix' => 'description',
            'matriz' => 'description',
        ], false) ?: $product?->matrix_id;
        $profileIds = $this->importProfileIds($row, $rowNumber);
        $sampleType = strtoupper($this->importString($row, ['sample_type', 'tipo_de_amostra']) ?: 'ROTINA');

        return [
            'name' => $this->importString($row, ['name', 'sample_name', 'nome', 'nome_da_amostra', 'amostra']) ?: throw ValidationException::withMessages([
                'file' => "Linha {$rowNumber}: o nome da amostra é obrigatório.",
            ]),
            'code' => $this->importString($row, ['code', 'sample_code', 'codigo', 'codigo_da_amostra']),
            'sample_type' => $sampleType,
            'proposal_id' => $this->importInteger($row, ['proposal_id']),
            'collection_product_id' => null,
            'portal_request_id' => $this->importInteger($row, ['portal_request_id']),
            'customer_request_id' => $this->importInteger($row, ['customer_request_id']),
            'customer_id' => $this->importEntityId(Customer::class, $row, $rowNumber, ['customer_id', 'cliente_id'], [
                'customer_code' => 'code',
                'customer_name' => 'name',
                'codigo_do_cliente' => 'code',
                'cliente' => 'name',
            ]),
            'lab_id' => $this->importEntityId(VAPLab::class, $row, $rowNumber, ['lab_id', 'laboratorio_id'], [
                'lab_code' => 'code',
                'lab_name' => 'name',
                'laboratorio' => 'name',
                'codigo_do_laboratorio' => 'code',
            ]),
            'department_id' => $this->importEntityId(Department::class, $row, $rowNumber, ['department_id', 'departamento_id'], [
                'department_code' => 'code',
                'department_name' => 'name',
                'departamento' => 'name',
                'codigo_do_departamento' => 'code',
            ]),
            'warehouse_id' => $this->importEntityId(Warehouse::class, $row, $rowNumber, ['warehouse_id', 'armazem_id'], [
                'warehouse_code' => 'code',
                'warehouse_name' => 'name',
                'warehouse_address' => 'address',
                'armazem' => ['name', 'address'],
                'codigo_do_armazem' => 'code',
                'endereco_do_armazem' => 'address',
                'morada_do_armazem' => 'address',
            ]),
            'packaging_id' => $this->importEntityId(PackagingCategory::class, $row, $rowNumber, ['packaging_id', 'embalagem_id'], [
                'packaging_code' => 'code',
                'packaging_name' => 'name',
                'embalagem' => 'name',
                'codigo_da_embalagem' => 'code',
            ], false),
            'received_at' => $this->importString($row, ['received_at', 'recebido_em', 'data_de_recebimento']) ?: now()->toDateTimeString(),
            'requested_services' => $this->importString($row, ['requested_services', 'servicos_solicitados']),
            'obs' => $this->importString($row, ['obs', 'notes', 'observacoes']),
            'status' => $this->importString($row, ['status', 'estado']) ?: 'POR_INICIAR',
            'analysis_start_date' => $this->importString($row, ['analysis_start_date']),
            'analysis_end_date' => $this->importString($row, ['analysis_end_date']),
            'collected_by_lab' => $this->importBoolean($row, ['collected_by_lab']),
            'collected_at' => $this->importString($row, ['collected_at', 'colhido_em', 'data_de_colheita']),
            'client_submitted_info' => [
                'request_origin' => $requestOrigin,
                'collection_type' => $collectionType,
                'collection_location' => $this->importString($row, ['collection_location', 'local_de_colheita']),
                'vehicle_reference' => $this->importString($row, ['vehicle_reference', 'referencia_de_viatura', 'equipa_de_colheita']),
                'product_id' => $productId,
                'product_name' => $product?->name ?: $this->importString($row, ['product_name', 'produto', 'nome_do_produto']),
                'matrix_id' => $matrixId,
                'requested_profile_ids' => $profileIds,
                'decision_rule' => $this->importString($row, ['decision_rule', 'regra_de_decisao']),
                'decision_rule_reference' => $this->importString($row, ['decision_rule_reference', 'referencia_do_acordo']),
                'decision_rule_agreed_with' => $this->importString($row, ['decision_rule_agreed_with', 'acordado_com']),
                'decision_rule_agreed_on' => $this->importString($row, ['decision_rule_agreed_on', 'data_do_acordo']),
                'decision_rule_confirmed' => $this->importBoolean($row, ['decision_rule_confirmed', 'acordo_conferido']),
                'report_due_on' => $this->importString($row, ['report_due_on', 'prazo_de_entrega']),
                'conditioning_status' => $this->normalizedImportChoice(
                    $this->importString($row, ['conditioning_status', 'condicao_de_aceitacao', 'estado_de_aceitacao']),
                    [
                        'aceite' => 'accepted',
                        'aceito' => 'accepted',
                        'accepted' => 'accepted',
                        'aceite_com_restricoes' => 'restricted',
                        'restrito' => 'restricted',
                        'restricted' => 'restricted',
                        'rejeitado' => 'rejected',
                        'rejected' => 'rejected',
                    ],
                    null
                ),
                'quality_control_purpose' => $this->importString($row, ['quality_control_purpose', 'objetivo_do_controlo']) ?: ($requestOrigin === 'internal' ? 'raw_material_release' : null),
                'analysis_discipline' => $this->importString($row, ['analysis_discipline', 'disciplina']),
                'material_category' => $this->importString($row, ['material_category', 'categoria_do_material']) ?: ($requestOrigin === 'internal' ? 'raw_material' : null),
                'qc_decision' => $this->importString($row, ['qc_decision', 'decisao_esperada']) ?: ($requestOrigin === 'internal' ? 'hold_until_release' : null),
                'lot' => $this->importString($row, ['lot', 'lote']),
                'batch' => $this->importString($row, ['batch']),
                'origin' => $this->importString($row, ['origin', 'origem']),
                'location' => $this->importString($row, ['location', 'local']),
                'quantity' => $this->importString($row, ['quantity', 'quantidade_recebida']),
                'collected_qty' => $this->importString($row, ['collected_qty', 'quantidade_colhida']),
                'production_date' => $this->importString($row, ['production_date', 'data_de_producao']),
                'expiry_date' => $this->importString($row, ['expiry_date', 'data_de_validade']),
                'temperature_value' => $this->importString($row, ['temperature_value', 'temperatura']),
                'container_no' => $this->importString($row, ['container_no', 'contentor']),
                'du_no' => $this->importString($row, ['du_no']),
                'term_no' => $this->importString($row, ['term_no', 'termo']),
                'bl' => $this->importString($row, ['bl']),
                'sampling_plan_ref' => $this->importString($row, ['sampling_plan_ref', 'plano_de_amostragem']),
                'supplier_name' => $this->importString($row, ['supplier_name', 'fornecedor']),
                'packaging_condition' => $this->importString($row, ['packaging_condition', 'estado_da_embalagem']),
                'temperature_condition' => $this->importString($row, ['temperature_condition', 'condicao_termica']),
                'integrity_observations' => $this->importString($row, ['integrity_observations', 'observacoes_de_integridade']),
                'chain_of_custody_notes' => $this->importString($row, ['chain_of_custody_notes', 'notas_de_custodia']),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateEntryRow(array $payload, int $rowNumber, string $errorField): array
    {
        try {
            return $this->sampleEntryValidation->validate($payload, $this->laboratoryAccess->activeLabId());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                $errorField => ($errorField === 'samples' ? 'Amostra ' : 'Linha ').$rowNumber.': '.collect($exception->errors())->flatten()->first(),
            ]);
        }
    }

    /** @param Collection<int, array<string, mixed>> $payloads */
    private function ensureUniqueBatchCodes(Collection $payloads, string $errorField): void
    {
        $duplicate = $payloads->pluck('code')->filter(fn (mixed $code): bool => filled($code))->duplicatesStrict()->first();

        if ($duplicate !== null) {
            throw ValidationException::withMessages([$errorField => 'O código '.$duplicate.' está repetido na mesma fila de entrada.']);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $keys
     */
    private function importString(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $this->importRowValue($row, $key);

            if (filled($value)) {
                return trim((string) $value);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importRowValue(array $row, string $key): mixed
    {
        if (array_key_exists($key, $row)) {
            return $row[$key];
        }

        $normalizedKey = $this->normalizeImportKey($key);

        foreach ($row as $rowKey => $value) {
            if ($this->normalizeImportKey((string) $rowKey) === $normalizedKey) {
                return $value;
            }
        }

        return null;
    }

    private function normalizeImportKey(string $key): string
    {
        return Str::of($key)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_')
            ->toString();
    }

    /**
     * @param  array<string, string>  $map
     */
    private function normalizedImportChoice(?string $value, array $map, ?string $default): ?string
    {
        if (! filled($value)) {
            return $default;
        }

        return $map[$this->normalizeImportKey($value)] ?? $value;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $keys
     */
    private function importInteger(array $row, array $keys): ?int
    {
        $value = $this->importString($row, $keys);

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $keys
     */
    private function importBoolean(array $row, array $keys): bool
    {
        $value = strtolower((string) ($this->importString($row, $keys) ?? ''));

        return in_array($value, ['1', 'true', 'yes', 'sim', 's'], true);
    }

    /**
     * @param  class-string  $modelClass
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $idKeys
     * @param  array<string, string|array<int, string>>  $lookupColumns
     */
    private function importEntityId(
        string $modelClass,
        array $row,
        int $rowNumber,
        array $idKeys,
        array $lookupColumns,
        bool $required = true
    ): ?int {
        $id = $this->importInteger($row, $idKeys);

        if ($id) {
            return $id;
        }

        foreach ($lookupColumns as $key => $columns) {
            $value = $this->importString($row, [$key]);

            if (! $value) {
                continue;
            }

            $model = $modelClass::query()
                ->where(function ($query) use ($columns, $value) {
                    foreach ((array) $columns as $column) {
                        $query->orWhere($column, $value);
                    }
                })
                ->first();

            if ($model) {
                return (int) $model->getKey();
            }
        }

        if ($required) {
            throw ValidationException::withMessages([
                'file' => "Linha {$rowNumber}: não foi possível identificar ".str(class_basename($modelClass))->headline()->lower().'.',
            ]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, int>
     */
    private function importProfileIds(array $row, int $rowNumber): array
    {
        $raw = $this->importString($row, ['requested_profile_ids', 'profile_ids', 'profiles', 'perfis_analiticos', 'perfis_solicitados']);

        if (! $raw) {
            return [];
        }

        return collect(preg_split('/[,;|]/', $raw) ?: [])
            ->map(fn (string $value) => trim($value))
            ->filter()
            ->map(function (string $value) use ($rowNumber): int {
                if (is_numeric($value)) {
                    return (int) $value;
                }

                $profile = Profile::query()->where('name', $value)->first();

                if (! $profile) {
                    throw ValidationException::withMessages([
                        'file' => "Linha {$rowNumber}: o perfil '{$value}' não existe.",
                    ]);
                }

                return (int) $profile->id;
            })
            ->unique()
            ->values()
            ->all();
    }

    private function resolvePortalRequest(array $validated): ?CustomerRequest
    {
        $portalRequestId = $validated['portal_request_id'] ?? $validated['customer_request_id'] ?? null;

        if (! $portalRequestId) {
            return null;
        }

        $field = array_key_exists('portal_request_id', $validated) ? 'portal_request_id' : 'customer_request_id';
        $portalRequest = CustomerRequest::query()
            ->forLaboratory($this->laboratoryAccess->activeLabId())
            ->where('customer_id', $validated['customer_id'] ?? 0)
            ->where('warehouse_id', $validated['warehouse_id'] ?? 0)
            ->lockForUpdate()
            ->find($portalRequestId);

        if (! $portalRequest || ! in_array($portalRequest->portal_status, ['pending', 'in_progress'], true)) {
            throw ValidationException::withMessages([$field => 'Seleccione um pedido activo do cliente e local indicados.']);
        }

        $details = collect($portalRequest->extra_data);
        if ($portalRequest->requiresIntakeReview()) {
            throw ValidationException::withMessages([$field => 'Abra a revisão do pedido para aprovar e receber as amostras.']);
        }

        $batchIndex = data_get($validated, 'client_submitted_info.batch_sample_index');
        if ($batchIndex === null && filled($details->get('samples'))) {
            throw ValidationException::withMessages(['client_submitted_info.batch_sample_index' => 'Seleccione uma linha do pedido em lote.']);
        }
        if ($batchIndex === null && ($details->get('validated_sample_entry_id') || filled($details->get('validated_sample_entry_ids')))) {
            throw ValidationException::withMessages([$field => 'Esta amostra já foi registada.']);
        }
        $usedIndexes = collect(data_get($portalRequest->extra_data, 'validated_batch_indexes', []))
            ->filter(fn (mixed $index): bool => filter_var($index, FILTER_VALIDATE_INT) !== false)
            ->map(fn (mixed $index): int => (int) $index);

        if ($batchIndex !== null && $usedIndexes->contains((int) $batchIndex)) {
            throw ValidationException::withMessages([
                'client_submitted_info.batch_sample_index' => 'Esta linha do pedido do cliente já foi registada como amostra.',
            ]);
        }

        return $portalRequest;
    }

    private function markPortalRequestAsValidated(?CustomerRequest $portalRequest, VAPSampleEntry $sample): void
    {
        if (! $portalRequest) {
            return;
        }

        abort_unless($portalRequest->forceFill([
            'status' => 'in_progress',
            'answered' => false,
            'extra_data' => collect($portalRequest->extra_data ?? [])
                ->merge([
                    'validated_sample_entry_id' => $sample->id,
                    'validated_sample_code' => $sample->code,
                    'validated_by_id' => auth()->id(),
                    'validated_by_name' => auth()->user()->name,
                    'validated_at' => now()->toIso8601String(),
                ])
                ->merge([
                    'validated_sample_entry_ids' => collect($portalRequest->extra_data['validated_sample_entry_ids'] ?? [])
                        ->push($sample->id)
                        ->unique()
                        ->values()
                        ->all(),
                ])
                ->when(
                    data_get($sample->client_submitted_info, 'batch_sample_index') !== null,
                    function ($details) use ($sample) {
                        return $details->merge([
                            'validated_batch_indexes' => collect($details->get('validated_batch_indexes', []))
                                ->push((int) data_get($sample->client_submitted_info, 'batch_sample_index'))
                                ->unique()
                                ->values()
                                ->all(),
                        ]);
                    }
                )
                ->all(),
        ])->save(), 409);
    }

    private function sendSampleTrackingNotifications(VAPSampleEntry $sample, string $action, array $context = []): void
    {
        $sender = auth()->user();

        if (! $sender instanceof User) {
            return;
        }

        $templateKey = match ($action) {
            'created' => 'lab.sample.created',
            'status_updated' => 'lab.sample.status_updated',
            'quality_control_decision' => 'lab.sample.quality_decision',
            default => null,
        };

        if (! $templateKey) {
            return;
        }

        $recipients = collect([
            $sample->warehouse,
            $sample->receivedBy,
            $sender,
        ])->filter()->unique(fn ($recipient) => get_class($recipient).':'.$recipient->getKey());

        $analysisId = $sample->collectionProduct?->code?->analysis()?->value('analysis.id');

        $this->notificationTemplates->notify($recipients, $templateKey, [
            'sample_entry_id' => $sample->id,
            'sample_id' => $sample->id,
            'sample_code' => $sample->code ?: $sample->name,
            'conditioning_status' => data_get($sample->client_submitted_info, 'conditioning_status'),
            'required_parameter_count' => (int) data_get($sample->client_submitted_info, 'required_parameter_count', 0),
            'collection_product_id' => $sample->collection_product_id,
            'collection_url' => $this->collectionProductWorkflowUrl($sample),
            'analysis_url' => $analysisId ? route('analysis.edit', $analysisId) : null,
            'previous_status' => $context['previous_status'] ?? 'estado anterior',
            'status' => $sample->status,
            'decision_label' => $context['decision_label'] ?? 'decisão registada',
            'document_url' => route('vap_samples.show', $sample),
        ]);
    }
}
