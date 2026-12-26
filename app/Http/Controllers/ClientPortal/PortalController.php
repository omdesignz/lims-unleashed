<?php

namespace App\Http\Controllers\ClientPortal;

use App\Actions\SubmitPortalServiceRequest;
use App\Exports\CollectionParametersSheetExport;
use App\Http\Requests\ComplaintWorkRequest;
use App\Http\Requests\Portal\StorePortalCustomerRequest;
use App\Http\Resources\CollectionProductResource;
use App\Http\Resources\CustomerRequestResource;
use App\Http\Resources\PortalDocumentResource;
use App\Http\Resources\WarehouseResource;
use App\Models\CollectionProduct;
use App\Models\ContractGuide;
use App\Models\CreditNote;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestCategory;
use App\Models\CustomerRequestMessage;
use App\Models\FAQ;
use App\Models\FAQCategory;
use App\Models\Invoice;
use App\Models\Passkey;
use App\Models\PortalServiceInvitation;
use App\Models\Quote;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AnalysisCatalogue;
use App\Services\ComplaintConversation;
use App\Services\PortalDocumentAccess;
use App\Services\PortalServiceDestinations;
use App\Services\RatingLaboratoryAccess;
use App\Services\SharedDocumentDeliveryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ReportStudioPdfRenderer;
use App\Support\SpreadsheetDownloadResponder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Jenssegers\Agent\Agent;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalController extends Controller
{
    public function __construct(
        private readonly PortalDocumentAccess $documents,
        private readonly SharedDocumentDeliveryAccess $documentIntegrity,
    ) {}

    private function portalWarehouse(): Warehouse
    {
        return auth()->guard('portal')->user();
    }

    /** @return array{categories: list<string>, series: list<array{name: string, data: list<int>}>} */
    private function buildPortalRequestTrendChart(): array
    {
        $currentMonth = now()->startOfMonth();
        $months = collect(range(6, 0))->map(fn (int $offset) => $currentMonth->copy()->subMonths($offset));
        $totals = $this->portalRequests()
            ->where('created_at', '>=', $months->first())
            ->where('created_at', '<', $currentMonth->copy()->addMonth())
            ->selectRaw("TO_CHAR(created_at, 'YYYY-MM') AS month_key,
                COUNT(*) FILTER (WHERE request_type = 'analysis_request') AS analysis,
                COUNT(*) FILTER (WHERE request_type = 'collection_request') AS collections,
                COUNT(*) FILTER (WHERE request_type NOT IN ('analysis_request', 'collection_request')) AS other")
            ->groupBy('month_key')->toBase()->get()->keyBy('month_key');

        $series = [];
        foreach (['analysis' => 'Análises', 'collections' => 'Colheitas', 'other' => 'Outros pedidos'] as $key => $name) {
            $series[] = [
                'name' => $name,
                'data' => $months->map(fn (Carbon $month): int => (int) ($totals[$month->format('Y-m')]->{$key} ?? 0))->all(),
            ];
        }

        return [
            'categories' => $months->map(fn (Carbon $month): string => $month->translatedFormat('M Y'))->all(),
            'series' => $series,
        ];
    }

    private function portalRequests(): Builder
    {
        $warehouse = $this->portalWarehouse();

        return CustomerRequest::query()->forPortal($warehouse);
    }

    /** @return array{total: int, open: int, completed: int, analysis: int, collections: int, statuses: array<string, int>} */
    private function requestSummary(Builder $query): array
    {
        $totals = $query->reorder()
            ->selectRaw(CustomerRequest::PORTAL_STATUS_SQL.' AS portal_state, request_type, COUNT(*) AS total')
            ->groupBy('portal_state', 'request_type')->toBase()->get();
        $status = $totals->groupBy('portal_state')->map->sum('total');

        return [
            'total' => (int) $totals->sum('total'),
            'open' => ($status['pending'] ?? 0) + ($status['in_progress'] ?? 0),
            'completed' => $status['completed'] ?? 0,
            'analysis' => (int) $totals->where('request_type', 'analysis_request')->sum('total'),
            'collections' => (int) $totals->where('request_type', 'collection_request')->sum('total'),
            'statuses' => [
                'pending' => $status['pending'] ?? 0, 'in_progress' => $status['in_progress'] ?? 0,
                'completed' => $status['completed'] ?? 0, 'cancelled' => $status['cancelled'] ?? 0,
            ],
        ];
    }

    private function buildPortalAssetChart(array $stats): array
    {
        return [
            'labels' => [
                'Certificados',
                'Colheitas',
                'Facturas',
                'Recibos',
                'Guias',
                'Notas crédito',
            ],
            'series' => [
                (int) ($stats['qualitycertificates'] ?? 0),
                (int) ($stats['collections'] ?? 0),
                (int) ($stats['invoices'] ?? 0),
                (int) ($stats['receipts'] ?? 0),
                (int) ($stats['contractguides'] ?? 0),
                (int) ($stats['creditnotes'] ?? 0),
            ],
        ];
    }

    private function filteredRequests(): Builder
    {
        $filters = request()->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status_filter' => ['nullable', 'string', 'in:open,unread,reply,pending,in_progress,completed,cancelled'],
            'request_type' => ['nullable', 'string', 'max:100'],
        ]);
        $query = $this->portalRequests()->with('category', 'customer', 'warehouse', 'lab:id,name');
        if (filled($filters['search'] ?? null)) {
            $pattern = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn (Builder $search): Builder => $search->whereLike('title', $pattern)
                ->orWhereLike('description', $pattern)->orWhereLike('reference', $pattern)
                ->orWhereHas('complaint', fn (Builder $items) => $items->whereLike('reference', $pattern)
                    ->whereColumn('complaints.lab_id', 'customer_requests.lab_id')->whereColumn('complaints.warehouse_id', 'customer_requests.warehouse_id')
                    ->whereColumn('complaints.customer_id', 'customer_requests.customer_id')));
        }
        if (($filters['status_filter'] ?? null) === 'unread') {
            $query->withUnreadMessages(true);
        } elseif (($filters['status_filter'] ?? null) === 'reply') {
            $query->awaitingComplaintReply();
        } elseif (($filters['status_filter'] ?? null) === 'open') {
            $query->whereRaw(CustomerRequest::PORTAL_STATUS_SQL." IN ('pending', 'in_progress')");
        } elseif (filled($filters['status_filter'] ?? null)) {
            $query->whereRaw(CustomerRequest::PORTAL_STATUS_SQL.' = ?', [$filters['status_filter']]);
        }
        if (($filters['status_filter'] ?? null) !== 'reply' && filled($filters['request_type'] ?? null)) {
            $query->where('request_type', $filters['request_type']);
        }

        return $query->latest('updated_at')->orderByDesc('id');
    }

    /** @return Collection<int, CustomerRequestCategory> */
    private function portalRequestCategories(): Collection
    {
        return CustomerRequestCategory::query()->orderBy('name')->get(['id', 'name']);
    }

    private function portalCollectionBaseQuery(): Builder
    {
        $site = $this->portalWarehouse();
        $released = $this->documents->releasedCertificates($site)->select('quality_certificates.id');
        $available = static fn (Builder|HasOne $query): Builder|HasOne => $query->whereIn('quality_certificates.id', $released);

        return CollectionProduct::query()
            ->with([
                'product',
                'code.samples',
                'code.completed_analysis',
                'code.pending_analysis',
                'code.in_progress_analysis',
                'customer',
                'warehouse',
                'temperature',
                'packaging',
                'vehicle',
                'collection.collectionable',
                'quality_certificate' => $available,
            ])
            ->where('warehouse_id', $site->id)
            ->where('customer_id', $site->customer_id)
            ->when(request()->input('search'), function ($query, $search) {
                $query->where(function ($nested) use ($search) {
                    $nested->where('lot', 'ilike', "%{$search}%")
                        ->orWhere('comercial_brand', 'ilike', "%{$search}%")
                        ->orWhereRelation('code', 'code', 'ilike', "%{$search}%")
                        ->orWhereRelation('product', 'name', 'ilike', "%{$search}%");
                });
            })
            ->when(request()->input('status_filter'), function ($query, $status) use ($available) {
                if ($status === 'certificate_ready') {
                    $query->whereHas('quality_certificate', $available);

                    return;
                }

                if ($status === 'analysis_pending') {
                    $query->whereDoesntHave('quality_certificate', $available)
                        ->where(function ($nested) {
                            $nested->whereRelation('collection.collectionable', 'placed_analysis', true)
                                ->orWhereHas('code.pending_analysis');
                        });

                    return;
                }

                if ($status === 'in_progress') {
                    $query->whereHas('code.in_progress_analysis');
                }
            })
            ->when(request()->input('type_filter'), function ($query, $type) {
                $query->whereRelation('collection', 'collectionable_type', $type);
            })
            ->when(request()->input('date_filter'), function ($query, $dateFilter) {
                $startDate = match ($dateFilter) {
                    'last_week' => now()->subWeek(),
                    'last_month' => now()->subMonth(),
                    'last_quarter' => now()->subMonths(3),
                    default => null,
                };

                if ($startDate) {
                    $query->whereDate('collection_date', '>=', $startDate->toDateString());
                }
            })
            ->latest('collection_date')
            ->latest('id');
    }

    private function resolvePortalCategoryId(string $requestType, ?int $categoryId = null): ?int
    {
        if ($categoryId) {
            return $categoryId;
        }

        $mapping = [
            'analysis_request' => ['análise', 'analise', 'ensaio'],
            'complaint' => ['reclamação', 'reclamacao', 'complaint'],
            'collection_request' => ['colheita', 'coleta'],
            'certificate_support' => ['certificado'],
            'document_request' => ['documento', 'guia', 'comprovativo'],
            'billing_support' => ['fatura', 'factura', 'pagamento', 'recibo'],
            'general_support' => ['suporte', 'geral'],
        ];

        $terms = $mapping[$requestType] ?? [];

        if ($terms === []) {
            return CustomerRequestCategory::query()->value('id');
        }

        $category = CustomerRequestCategory::query()
            ->where(function ($query) use ($terms) {
                foreach ($terms as $term) {
                    $query->orWhere('name', 'ilike', '%'.$term.'%');
                }
            })
            ->orderBy('name')
            ->first();

        return $category?->id ?? CustomerRequestCategory::query()->value('id');
    }

    public function dashboard(): Response
    {
        $warehouse = $this->portalWarehouse();
        $recentRequests = $this->portalRequests()->with('category', 'customer', 'warehouse', 'lab:id,name')
            ->withInbox(true)->orderByDesc('unread_messages')->latest('updated_at')->orderByDesc('id')->limit(5)->get();
        $requests = $this->requestSummary($this->portalRequests());
        $invoices = $this->documents->query(Invoice::class, $warehouse);
        $overdue = (clone $invoices)->paymentStatus('unpaid')->where('due_date', '<', today()->toDateString())->sum('amount_due');
        $stats = [
            'overdue' => 'AOA '.number_format($overdue, 2),
            'qualitycertificates' => $this->documents->releasedCertificates($warehouse)->count(),
            'contractguides' => $this->documents->query(ContractGuide::class, $warehouse)->count(),
            'collections' => CollectionProduct::where('warehouse_id', $warehouse->id)->where('customer_id', $warehouse->customer_id)->count(),
            'invoices' => $invoices->count(),
            'creditnotes' => $this->documents->query(CreditNote::class, $warehouse)->count(),
            'receipts' => $this->documents->query(Receipt::class, $warehouse)->count(),
            'open_requests' => $requests['open'],
            'analysis_requests' => $requests['analysis'],
            'collection_requests' => $requests['collections'],
        ];

        return Inertia::render('ClientPortal/Dashboard', [
            'stats' => $stats,
            'charts' => [
                'request_trend' => $this->buildPortalRequestTrendChart(),
                'request_status' => [
                    'labels' => ['Pendente', 'Em tratamento', 'Concluído', 'Cancelado'],
                    'series' => array_values($requests['statuses']),
                ],
                'asset_visibility' => $this->buildPortalAssetChart($stats),
            ],
            'services' => CustomerRequest::PORTAL_SERVICES,
            'laboratories' => app(PortalServiceDestinations::class)->availableTo($warehouse),
            'invitation_count' => PortalServiceInvitation::query()->availableTo($warehouse)->whereNull('analysis_preset')->count(),
            'prepared_requests' => $this->preparedRequests($warehouse),
            'recentRequests' => CustomerRequestResource::collection($recentRequests),
            'feedback' => function () use ($warehouse): ?array {
                if (session()->has('impersonate') || ! $warehouse->email_verified_at || ! $warehouse->customer) {
                    return null;
                }
                $access = app(RatingLaboratoryAccess::class);
                $responses = $access->responses($warehouse);
                $submitted = session('submitted_rating_id');
                $last = $submitted ? $responses->clone()->find($submitted) : null;

                return [
                    'pending' => $access->pendingInvitations($warehouse->id)->count(),
                    'waiting' => $responses->where('follow_up_status', 'waiting')->count(),
                    'receipt' => $last ? ['reference' => $last->reference(), 'url' => route('portal.ratings.show', $last)] : null,
                ];
            },
            'complaints_to_answer' => $this->portalRequests()->awaitingComplaintReply()->count(),
        ]);
    }

    /** @return list<array{id:int, lab_name:string, product_name:string, expires_at:string}> */
    private function preparedRequests(Warehouse $warehouse): array
    {
        return PortalServiceInvitation::query()->availableTo($warehouse)->whereNotNull('analysis_preset')
            ->with('lab:id,name')->orderBy('expires_at')->get()
            ->map(fn (PortalServiceInvitation $invite): array => [
                'id' => $invite->id, 'lab_name' => $invite->lab->name,
                'product_name' => $invite->analysis_preset['product_name'],
                'expires_at' => $invite->expires_at->toIso8601String(),
            ])->all();
    }

    public function faqs(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'integer', 'min:1'],
        ]);
        $questions = FAQ::query()->whereRaw("trim(description) <> ''");
        $categories = FAQCategory::query()
            ->whereIn('id', (clone $questions)->select('category_id'))
            ->orderBy('name')->get(['id as value', 'name as label']);

        if (filled($filters['search'] ?? null)) {
            $pattern = '%'.addcslashes($filters['search'], '%_\\').'%';
            $questions->where(fn (Builder $query): Builder => $query->whereLike('description', $pattern)
                ->orWhereHas('answers', fn (Builder $answers): Builder => $answers->whereLike('description', $pattern)));
        }
        if (filled($filters['category'] ?? null)) {
            $questions->where('category_id', $filters['category']);
        }

        return Inertia::render('ClientPortal/FAQs/Index', [
            'record' => JsonResource::collection(
                $questions->with([
                    'category:id,name',
                    'answers' => fn (HasMany $answers): HasMany => $answers->select('id', 'faq_id', 'description')
                        ->whereRaw("trim(description) <> ''")->orderBy('id'),
                ])->orderBy('description')->orderBy('id')
                    ->paginate(10, ['id', 'description', 'category_id'])->appends($filters)
            ),
            'categories' => $categories,
            'query' => $filters,
        ]);
    }

    /**
     * Display a listing of the resource.
     */
    public function requests(Request $request, ComplaintConversation $conversation): Response
    {
        $warehouse = $this->portalWarehouse();
        $query = $this->filteredRequests();
        $input = $request->validate([
            'service' => ['nullable', 'string', Rule::in(array_column(CustomerRequest::PORTAL_SERVICES, 'type'))],
            'title' => ['nullable', 'string', 'max:255'],
            'lab' => ['nullable', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:255'],
            'repeat' => ['nullable', 'integer', 'min:1', 'prohibits:prepared'],
            'prepared' => ['nullable', 'integer', 'min:1'],
            'about' => ['nullable', 'integer', 'min:1', 'prohibits:prepared,repeat,revise'],
            'revise' => ['nullable', 'integer', 'min:1', 'prohibits:prepared,repeat'],
        ]);
        $prepared = null;
        $repeat = null;
        $correction = null;
        $about = null;
        if (isset($input['about'])) {
            $about = CustomerRequest::query()->complaintOrigins($warehouse)->findOrFail($input['about']);
            $input = ['service' => 'complaint', 'lab' => $about->lab_id, 'title' => $about->title];
        } elseif (isset($input['revise'])) {
            $record = $this->portalRequests()->contactable()->with('lab:id,name')->findOrFail($input['revise']);
            abort_unless($record->canReviseAnalysis() && ! $request->session()->has('impersonate'), 404);
            $correction = $record->correctionDraft();
            $input = ['service' => 'analysis_request', 'lab' => $record->lab_id, 'title' => $record->title];
        } elseif (isset($input['prepared'])) {
            $prepared = PortalServiceInvitation::query()->availableTo($warehouse)->whereNotNull('analysis_preset')
                ->findOrFail($input['prepared']);
            $input = ['service' => 'analysis_request'];
        } elseif (isset($input['repeat'])) {
            $repeat = $this->portalRequests()->where('request_type', 'analysis_request')->contactable()->findOrFail($input['repeat']);
            $input = ['service' => 'analysis_request', 'lab' => $repeat->lab_id];
        }
        $service = collect(CustomerRequest::PORTAL_SERVICES)->firstWhere('type', $input['service'] ?? $request->input('request_type'));
        $filters = $request->only(['search', 'status_filter', 'request_type']);
        $summary = $this->requestSummary(clone $query);
        $requests = $query->withInbox(true)->paginate(6, total: $summary['total'])->appends($filters);

        return Inertia::render('ClientPortal/Requests/Index', [
            'complaintUploads' => ComplaintWorkRequest::uploadLimits(),
            'status_counts' => $summary['statuses'],
            'established_laboratories' => app(PortalServiceDestinations::class)->availableTo($warehouse),
            'prepared_requests' => $this->preparedRequests($warehouse),
            'invitations' => PortalServiceInvitation::query()->availableTo($warehouse)
                ->with('lab:id,name')->orderBy('expires_at')->get()->map(fn ($invitation): array => [
                    'token' => $invitation->token, 'lab_id' => $invitation->lab_id, 'lab_name' => $invitation->lab->name,
                    'product_name' => $invitation->analysis_preset['product_name'] ?? null,
                    'expires_at' => $invitation->expires_at->toIso8601String(),
                ]),
            'warehouse' => WarehouseResource::make($warehouse),
            'request_categories' => $this->portalRequestCategories(),
            'service_catalog' => CustomerRequest::PORTAL_SERVICES,
            ...app(AnalysisCatalogue::class)->options(),
            'record' => CustomerRequestResource::collection($requests),
            'query' => $filters + ['page' => $requests->currentPage()],
            'prefill' => [
                'request_type' => $service['type'] ?? null,
                'correction' => $correction ? collect($correction)->except('details')->all() : null,
                'about' => $about ? $conversation->origins(collect([$about]))[0] : null,
                'open_form' => $about !== null || $correction !== null || $prepared !== null || $repeat !== null || $request->boolean('new'),
                'invitation' => $prepared?->token,
                'repeat_reference' => $repeat?->reference,
                'details' => $correction['details'] ?? $prepared?->analysis_preset ?? $repeat?->reusableAnalysisDetails() ?? [],
                'title' => $input['title'] ?? $service['title'] ?? null,
                'lab' => isset($input['lab']) ? (int) $input['lab'] : null,
                'reference' => $input['reference'] ?? null,
            ],
        ]);
    }

    public function services(): Response
    {
        return Inertia::render('ClientPortal/Services/Index', [
            'services' => CustomerRequest::PORTAL_SERVICES,
            'laboratories' => app(PortalServiceDestinations::class)->availableTo($this->portalWarehouse()),
            'warehouse' => WarehouseResource::make($this->portalWarehouse()),
        ]);
    }

    public function profile()
    {
        return Inertia::render('ClientPortal/Profile', [
            'warehouse' => WarehouseResource::make($this->portalWarehouse()),
            'requestStats' => array_intersect_key($this->requestSummary($this->portalRequests()), array_flip(['total', 'open', 'completed'])),
        ]);
    }

    public function security()
    {
        $warehouse = $this->portalWarehouse();
        $passkeys = $warehouse->passkeys()
            ->latest()
            ->get(['id', 'name', 'last_used_at', 'created_at'])
            ->map(fn (Passkey $passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'last_used_at' => optional($passkey->last_used_at)?->toIso8601String(),
                'created_at' => optional($passkey->created_at)?->toIso8601String(),
            ]);

        return Inertia::render('ClientPortal/Security', [
            'warehouse' => WarehouseResource::make($warehouse),
            'sessions' => $this->portalSessions(),
            'passkeys' => $passkeys,
            'security' => [
                'email_verified' => (bool) $warehouse?->email_verified_at,
                'two_factor_enabled' => (bool) $warehouse?->two_factor_secret,
                'two_factor_confirmed' => (bool) $warehouse?->two_factor_confirmed_at,
                'has_password' => ! empty($warehouse?->password),
                'passkey_count' => $passkeys->count(),
                'last_login_at' => $warehouse?->last_login_at,
                'last_activity_at' => $warehouse?->last_activity_at,
            ],
        ]);
    }

    private function portalSessions(): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        $warehouse = $this->portalWarehouse();

        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $warehouse->getAuthIdentifier())
            ->orderByDesc('last_activity')
            ->get()
            ->map(function ($session) {
                $agent = new Agent;
                $agent->setUserAgent($session->user_agent);

                return [
                    'id' => $session->id,
                    'ip_address' => $session->ip_address,
                    'is_current_device' => $session->id === request()->session()->getId(),
                    'last_active' => Carbon::createFromTimestamp($session->last_activity)->diffForHumans(),
                    'agent' => [
                        'is_desktop' => $agent->isDesktop(),
                        'platform' => $agent->platform() ?: 'Desconhecido',
                        'browser' => $agent->browser() ?: 'Desconhecido',
                    ],
                ];
            })
            ->all();
    }

    /**
     * Display a listing of the resource.
     */
    public function invoices()
    {

        return Inertia::render('ClientPortal/Invoices/Index', [
            'record' => PortalDocumentResource::collection(
                $this->documents->query(Invoice::class, $this->portalWarehouse())
                    ->with('warehouse', 'customer')
                    ->where('warehouse_id', auth()->guard('portal')->user()->id)
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('inv_no', 'ilike', "%{$search}%");
                    })
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => 'Emissão',
                    'value' => 'date',
                ],
                [
                    'name' => 'Referência',
                    'value' => 'inv_no',
                ],
                [
                    'name' => 'Total',
                    'value' => 'total',
                ],
            ],
            'query' => request()->only(['search', 'filter']),
        ]);
    }

    public function receipts()
    {

        return Inertia::render('ClientPortal/Receipts/Index', [
            'record' => PortalDocumentResource::collection(
                $this->documents->query(Receipt::class, $this->portalWarehouse())
                    ->with('warehouse', 'customer')
                    ->where('warehouse_id', auth()->guard('portal')->user()->id)
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('rec_no', 'ilike', "%{$search}%");
                    })
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => 'Emissão',
                    'value' => 'date',
                ],
                [
                    'name' => 'Referência',
                    'value' => 'rec_no',
                ],
                [
                    'name' => 'Cliente',
                    'value' => 'customer',
                ],
                [
                    'name' => 'Armazém',
                    'value' => 'warehouse',
                ],
                [
                    'name' => 'Total',
                    'value' => 'total',
                ],
            ],
            'query' => request()->only(['search', 'filter']),
        ]);
    }

    public function collections()
    {
        $baseQuery = $this->portalCollectionBaseQuery();
        $summaryRecords = (clone $baseQuery)->get();

        return Inertia::render('ClientPortal/Collections/Index', [
            'record' => CollectionProductResource::collection(
                $baseQuery
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => 'Código',
                    'value' => 'cl',
                ],
                [
                    'name' => 'Produto',
                    'value' => 'product',
                ],
                [
                    'name' => 'Colheita',
                    'value' => 'collection_date',
                ],
                [
                    'name' => 'Cliente',
                    'value' => 'customer',
                ],
                [
                    'name' => 'Armazém',
                    'value' => 'warehouse',
                ],
                [
                    'name' => 'Lote',
                    'value' => 'lot',
                ],
                [
                    'name' => 'BL',
                    'value' => 'bl',
                ],
                [
                    'name' => 'QTD',
                    'value' => 'qty',
                ],
                [
                    'name' => 'Marca Comercial',
                    'value' => 'comercial_brand',
                ],
                [
                    'name' => 'Acompanhamento',
                    'value' => 'tracking.label',
                ],
            ],
            'summary' => [
                'total' => $summaryRecords->count(),
                'recent' => $summaryRecords->filter(fn ($record) => optional($record->collection_date ?? $record->created_at)?->gte(now()->subDays(30)))->count(),
                'certificate_ready' => $summaryRecords->filter(fn ($record) => (bool) $record->quality_certificate)->count(),
                'analysis_pending' => $summaryRecords->filter(fn ($record) => ! $record->quality_certificate && (($record->collection?->collectionable?->placed_analysis ?? false) || $record->code?->pending_analysis?->count() > 0))->count(),
                'in_progress' => $summaryRecords->filter(fn ($record) => $record->code?->in_progress_analysis?->count() > 0)->count(),
            ],
            'query' => request()->only(['search', 'status_filter', 'type_filter', 'date_filter', 'page']),
        ]);
    }

    public function exportCollections(Request $request)
    {
        $validated = $request->validate([
            'recordIds' => ['nullable', 'array'],
            'recordIds.*' => ['integer'],
        ]);

        $query = $this->portalCollectionBaseQuery();

        if (! empty($validated['recordIds'])) {
            $query->whereIn('id', $validated['recordIds']);
        }

        $records = $query->get();

        abort_if($records->isEmpty(), 404, '');

        return SpreadsheetDownloadResponder::download(
            new CollectionParametersSheetExport($records),
            'portal-collections-parameters.xlsx'
        );
    }

    public function contractguides()
    {

        return Inertia::render('ClientPortal/ContractGuides/Index', [
            'record' => PortalDocumentResource::collection(
                $this->documents->query(ContractGuide::class, $this->portalWarehouse())
                    ->with('warehouse', 'customer')
                    ->where('warehouse_id', auth()->guard('portal')->user()->id)
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('guide_no', 'ilike', "%{$search}%");
                    })
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => 'Emissão',
                    'value' => 'date',
                ],
                [
                    'name' => 'Referência',
                    'value' => 'guide_no',
                ],
                [
                    'name' => 'Cliente',
                    'value' => 'customer',
                ],
                [
                    'name' => 'Armazém',
                    'value' => 'warehouse',
                ],
            ],
            'query' => request()->only(['search', 'filter']),
        ]);
    }

    public function creditnotes()
    {

        return Inertia::render('ClientPortal/CreditNotes/Index', [
            'record' => PortalDocumentResource::collection(
                $this->documents->query(CreditNote::class, $this->portalWarehouse())
                    ->with(['warehouse', 'customer', 'invoice' => fn (BelongsTo $invoice): BelongsTo => $invoice->withTrashed()])
                    ->where('warehouse_id', auth()->guard('portal')->user()->id)
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('note_no', 'ilike', "%{$search}%");
                    })
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => 'Emissão',
                    'value' => 'date',
                ],
                [
                    'name' => 'Referência',
                    'value' => 'note_no',
                ],
                [
                    'name' => 'Cliente',
                    'value' => 'customer',
                ],
                [
                    'name' => 'Armazém',
                    'value' => 'warehouse',
                ],
                [
                    'name' => 'Total',
                    'value' => 'total',
                ],
            ],
            'query' => request()->only(['search', 'filter']),
        ]);
    }

    public function quotes()
    {

        return Inertia::render('ClientPortal/Quotes/Index', [
            'record' => PortalDocumentResource::collection(
                $this->documents->query(Quote::class, $this->portalWarehouse())
                    ->with('warehouse', 'customer')
                    ->where('warehouse_id', auth()->guard('portal')->user()->id)
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('quote_no', 'ilike', "%{$search}%");
                    })
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => 'Emissão',
                    'value' => 'date',
                ],
                [
                    'name' => 'Referência',
                    'value' => 'quote_no',
                ],
                [
                    'name' => 'Cliente',
                    'value' => 'customer',
                ],
                [
                    'name' => 'Armazém',
                    'value' => 'warehouse',
                ],
                [
                    'name' => 'Total',
                    'value' => 'total',
                ],
            ],
            'query' => request()->only(['search', 'filter']),
        ]);
    }

    public function qualitycertificates()
    {

        return Inertia::render('ClientPortal/QualityCertificates/Index', [
            'record' => PortalDocumentResource::collection(
                $this->documents->releasedCertificates($this->portalWarehouse())
                    ->with('lab_code', 'product')
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where(fn (Builder $match): Builder => $match
                            ->where('code', 'ilike', "%{$search}%")
                            ->orWhereRelation('lab_code', 'code', 'ilike', "%{$search}%"));
                    })
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => true,
            'fields' => [
                [
                    'name' => 'Código de Laboratório',
                    'value' => 'lab_code',
                ],
                [
                    'name' => 'Nº Documento',
                    'value' => 'code',
                ],
                [
                    'name' => 'Cliente',
                    'value' => 'customer',
                ],
                [
                    'name' => 'Armazém',
                    'value' => 'warehouse',
                ],
            ],
            'query' => request()->only(['search', 'filter']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return Inertia::render('ClientPortal/Invoices/Create', [
            'discount_categories' => collect(DiscountCategory::all())->map(function ($item) {
                return [
                    'value' => $item->id,
                    'label' => $item->symbol,
                ];
            }),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function storerequest(StorePortalCustomerRequest $request, SubmitPortalServiceRequest $submit)
    {
        $validated = $request->validated();
        $validated['category_id'] = $this->resolvePortalCategoryId($validated['request_type'], $validated['category_id'] ?? null);
        $record = $submit->execute((int) $this->portalWarehouse()->id, $validated);

        if ($record->isComplaint()) {
            return to_route('portal.requests.conversation', $record->id)
                ->with('toast', ['title' => $record->wasRecentlyCreated ? 'Reclamação recebida' : 'Reclamação já registada', 'message' => $record->complaint->reference().' · Acompanhe aqui a investigação e a resposta.']);
        }

        return to_route('portal.requests.conversation', $record->id)
            ->with('toast', ['title' => 'Pedido enviado', 'message' => $record->reference.' · Acompanhe aqui a resposta do laboratório.']);
    }

    public function exportRequests(): StreamedResponse
    {
        $filename = 'pedidos-'.now()->format('Y-m-d').'.csv';
        $requests = $this->filteredRequests()->get();

        return response()->streamDownload(function () use ($requests): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Referência', 'Assunto', 'Tipo', 'Estado', 'Prioridade', 'Data preferida', 'Enviado em'], escape: '');

            $types = array_column(CustomerRequest::PORTAL_SERVICES, 'label', 'type');
            $states = ['pending' => 'Pendente', 'in_progress' => 'Em tratamento', 'completed' => 'Concluído', 'cancelled' => 'Cancelado'];
            $priorities = ['low' => 'Baixa', 'normal' => 'Normal', 'high' => 'Alta'];

            foreach ($requests as $request) {
                fputcsv($handle, array_map(fn (?string $value): string => preg_match('/^[\s]*[=+@\-]/u', (string) $value) ? "'".$value : (string) $value, [
                    $request->reference,
                    $request->title,
                    $types[$request->request_type] ?? $request->request_type,
                    $states[$request->portal_status] ?? $request->portal_status,
                    $priorities[$request->priority] ?? $request->priority,
                    $request->preferred_date?->format('Y-m-d'),
                    ($request->submitted_at ?? $request->created_at)?->format('Y-m-d H:i:s'),
                ]), escape: '');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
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
        // Find the record
        $record = Invoice::with('items.itemable.code', 'customer', 'warehouse', 'user', 'invoice_category')->findOrFail($id);

        // Return Inertia View with record data
        return Inertia::render('ClientPortal/Invoices/Edit', [

            'record' => [
                'id' => $record->id,
                'date' => $record->date,
                'internal_ref' => $record->internal_ref,
                'inv_no' => $record->inv_no,
                'obs' => $record->obs,
                'status' => $record->status,
                'use_matrix_price' => $record->use_matrix_price,
                'is_original' => $record->is_original,
                'exported_saft' => $record->exported_saft,
                'type_id' => [
                    'value' => $record->type_id,
                    'label' => $record->invoice_category->code,
                ],
                'customer_id' => [
                    'value' => $record->customer_id,
                    'label' => $record->customer->name,
                ],
                'user_id' => [
                    'value' => $record->user_id,
                    'label' => $record->user->name,
                ],
                'warehouse_id' => [
                    'value' => $record?->warehouse?->id,
                    'label' => $record?->warehouse?->address,
                ],
                'items' => collect($record->items)->map(function ($item) {
                    return [
                        'id' => $item->id ?? null,
                        'invoice_id' => $item->invoice_id ?? null,
                        'unit_id' => [
                            'value' => $item->unit_id,
                            'label' => $item->unit->code,
                        ],
                        'exemption_id' => $item->exemption_id ?? null,
                        'exemption_code' => $item->exemption_code ?? null,
                        'discount_id' => $item->discount_id,
                        'item_id' => [
                            'value' => $item->item_id,
                            'label' => $item->item_description,
                            'price' => $item->unit_price + $item->discount_amount,
                            'tax_id' => $item->tax_id,
                            'charge_tax' => $item->charge_tax,
                            'tax_percentage' => $item->tax_percentage,
                            'exemption_id' => $item->exemption_id,
                            'exemption_code' => $item->exemption_code,
                        ],
                        'item_description' => $item->item_description,
                        'itemable_id' => [
                            'value' => $item->itemable_id ?? '',
                            'label' => $item->itemable?->code?->code ?? '',
                        ],
                        'itemable_type' => $item->itemable_type,
                        'qty' => $item->qty ?? 1,
                        'unit_price' => $item->unit_price,
                        'tax_id' => $item->tax_id,
                        'total' => $item->total,
                        'discount_percentage' => $item->discount_percentage,
                        'discount_amount' => $item->discount_id == 1 ? $item->discount_percentage : $item->discount_amount,
                        'tax_percentage' => $item->tax_percentage,
                        'tax_amount' => $item->tax_amount,
                        'obs' => $item->obs,
                        'charge_tax' => $item->charge_tax,
                    ];
                }),
            ],
            'discount_categories' => collect(DiscountCategory::all())->map(function ($item) {
                return [
                    'value' => $item->id,
                    'label' => $item->symbol,
                ];
            }),
        ]);
    }

    public function markAsDone(Request $request, int $id): RedirectResponse
    {
        $request->validate(['end_delivery_after' => ['nullable', 'integer', 'min:1']]);
        $confirmedCount = $request->filled('end_delivery_after') ? $request->integer('end_delivery_after') : null;

        DB::transaction(function () use ($id, $confirmedCount): void {
            $recipient = $this->portalWarehouse();
            $record = CustomerRequest::query()->where('warehouse_id', $recipient->id)
                ->where('customer_id', $recipient->customer_id)->lockForUpdate()->findOrFail($id);
            if ($record->isComplaint()) {
                throw ValidationException::withMessages(['delivery' => 'Acompanhe e responda à reclamação na conversa com o laboratório.']);
            }
            if ($record->status === 'completed') {
                return;
            }

            $progress = $record->intakeProgress();
            if ($progress && ! $progress['can_complete']) {
                throw ValidationException::withMessages(['delivery' => 'Aguarde a recepção das amostras ou cancele o pedido se já não pretende entregá-las.']);
            }
            $partial = $progress && $progress['received'] > 0 && $progress['received'] < $progress['total'];
            if ($confirmedCount !== ($partial ? $progress['received'] : null)) {
                throw ValidationException::withMessages(['delivery' => 'Consulte a recepção actualizada antes de confirmar o fim da entrega.']);
            }
            if ($partial) {
                $message = new CustomerRequestMessage([
                    'body' => "O cliente encerrou a entrega parcial. O laboratório recebeu {$progress['received']} de {$progress['total']} amostras. As restantes não serão entregues.",
                ]);
                abort_unless($record->messages()->save($message), 409);
            }
            abort_unless($record->update(['answered' => true, 'status' => 'completed', 'resolved_at' => now()]), 409);
        }, 3);

        return back()->with('toast', ['title' => 'Notificação', 'message' => 'Registo actualizado com êxito']);
    }

    public function destroyrequest(int $id): RedirectResponse
    {
        DB::transaction(function () use ($id): void {
            $recipient = $this->portalWarehouse();
            $record = CustomerRequest::query()->where('warehouse_id', $recipient->id)
                ->where('customer_id', $recipient->customer_id)->lockForUpdate()->findOrFail($id);
            if ($record->isComplaint()) {
                throw ValidationException::withMessages(['delivery' => 'Acompanhe e responda à reclamação na conversa com o laboratório.']);
            }
            if (! ($record->intakeProgress()['can_cancel'] ?? true)) {
                throw ValidationException::withMessages(['delivery' => 'O laboratório já recebeu amostras. Consulte o pedido para acompanhar a entrega.']);
            }
            abort_unless($record->update(['status' => 'cancelled']), 409);
            abort_unless($record->delete(), 409);
        }, 3);

        return back()->with('toast', ['title' => 'Notificação', 'message' => 'Registo removido com êxito']);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy()
    {
        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and delete the record
        foreach (Invoice::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->delete();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => '',
                'message' => 'Registo removido com êxito',
            ],
        ]);
    }

    /**
     * restore the specified resource from storage.
     */
    public function restore()
    {
        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and restore the record
        foreach (Invoice::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->restore();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => '',
                'message' => 'Registo restaurado com êxito',
            ],
        ]);
    }

    public function getInvoice()
    {
        $data = [];

        if (request()->has('q')) {
            $search = request()->q;

            $data = DB::table('invoices')
                ->select('invoices.*')
                ->where('inv_no', 'ilike', "%$search%")
                ->get();
        }

        return response()->json($data);
    }

    public function getInvoicePDF()
    {
        $model = $this->documents->query(Invoice::class, $this->portalWarehouse())
            ->with('items.exemption', 'items.unit', 'items.itemable', 'customer', 'warehouse', 'invoice_category', 'user')
            ->where('warehouse_id', $this->portalWarehouse()->id)
            ->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildInvoicePayload(
            $model,
            app(GeneralSettings::class)
        );

        $filename = $model->inv_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('invoice', $payload, $filename);

        if (request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('baixou o Factura Nº '.$model->inv_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, true);
        }  if (! request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('visualizou o Factura Nº '.$model->inv_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, false);
        }

    }

    public function getQuotePDF()
    {

        $model = $this->documents->query(Quote::class, $this->portalWarehouse())
            ->with('items', 'user', 'customer', 'warehouse')
            ->where('warehouse_id', $this->portalWarehouse()->id)
            ->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildQuotePayload(
            $model,
            app(GeneralSettings::class)
        );

        $filename = $model->quote_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('quote', $payload, $filename);

        if (request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('baixou o Proforma Nº '.$model->quote_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, true);
        }  if (! request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('visualizou o Proforma Nº '.$model->quote_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, false);
        }

    }

    public function getCreditNotePDF()
    {
        $model = $this->documents->query(CreditNote::class, $this->portalWarehouse())
            ->with(['items', 'user', 'customer', 'warehouse', 'invoice' => fn (BelongsTo $invoice): BelongsTo => $invoice->withTrashed()])
            ->where('warehouse_id', $this->portalWarehouse()->id)
            ->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildCreditNotePayload(
            $model,
            app(GeneralSettings::class)
        );

        $filename = $model->note_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('credit_note', $payload, $filename);

        if (request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('baixou o Nota de Crédito Nº '.$model->note_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, true);
        }  if (! request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('visualizou o Nota de Crédito Nº '.$model->note_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, false);
        }

    }

    public function getReceiptPDF()
    {
        $model = $this->documents->query(Receipt::class, $this->portalWarehouse())
            ->with(['user', 'customer', 'warehouse', 'items.invoice' => fn (BelongsTo $invoice): BelongsTo => $invoice->withTrashed()])
            ->where('warehouse_id', $this->portalWarehouse()->id)
            ->findOrFail(request()->integer('id'));
        $payload = app(ReportStudioPdfBuilder::class)->buildReceiptPayload(
            $model,
            app(GeneralSettings::class)
        );

        $filename = $model->rec_no.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('receipt', $payload, $filename);

        if (request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('baixou o Recibo Nº '.$model->rec_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, true);
        }  if (! request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('visualizou o Recibo Nº '.$model->rec_no);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, false);
        }

    }

    public function getContractGuidePDF()
    {

        $app_name = app(GeneralSettings::class)->app_name;
        $app_validation_number = app(GeneralSettings::class)->app_agt_validation_number;
        // $model = ContractGuide::with('items.exemption', 'items.unit', 'items.itemable', 'customer', 'warehouse', 'invoice_category', 'user')->find(request()->id);
        $model = $this->documents->query(ContractGuide::class, $this->portalWarehouse())
            ->with('items.product', 'items.country', 'warehouse', 'customer', 'user')
            ->where('warehouse_id', $this->portalWarehouse()->id)
            ->findOrFail(request()->integer('id'));
        // dd($model);

        $pdf = PDF::loadView('PDFs.contractguide', [
            'model' => $model,
            'settings' => app(GeneralSettings::class),
        ], [], [
            'margin_left' => 15,
            'margin_right' => 15,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_header' => 10,
            'margin_footer' => 10,
            'title' => 'Guia de contratação Nº '.$model->guide_no,
            'author' => $model->user?->name,
            'watermark' => 'PAGO',
            'show_watermark' => false,
            'display_mode' => 'fullpage',
            'watermark_text_alpha' => 0.1,
            'showBarcodeNumbers' => false,
        ]);

        if (request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('baixou a Guia de contratação Nº '.$model->guide_no);

            return PdfResponse::download($pdf, $model->guide_no.'.pdf');
        }  if (! request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('visualizou a Guia de contratação Nº '.$model->guide_no);

            return PdfResponse::inline($pdf, $model->guide_no.'.pdf');
        }

    }

    public function getQualityCertificatePDF()
    {
        $model = $this->documents->releasedCertificates($this->portalWarehouse())
            ->with('collection', 'lab_code', 'user', 'customer', 'warehouse')
            ->where('warehouse_id', $this->portalWarehouse()->id)
            ->findOrFail(request()->integer('id'));
        $this->documentIntegrity->assertCertificateIntegrity($model);
        $payload = app(ReportStudioPdfBuilder::class)->buildAnalysisReportPayload($model, app(GeneralSettings::class));

        $filename = $model->code.'.pdf';
        $renderedPdf = app(ReportStudioPdfRenderer::class)->renderDocument('analysis', $payload, $filename);

        if (request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('baixou o Boletim Analítico Nº '.$model->code);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, true);
        }  if (! request()->q) {
            activity()
                ->by(auth()->guard('portal')->user())
                ->log('visualizou o Boletim Analítico Nº '.$model->code);

            return $this->reportStudioPdfResponse($renderedPdf, $filename, false);
        }

    }

    /**
     * @param  array{content: string, renderer: string}  $renderedPdf
     */
    private function reportStudioPdfResponse(array $renderedPdf, string $filename, bool $download)
    {
        return response($renderedPdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
        ]);
    }
}
