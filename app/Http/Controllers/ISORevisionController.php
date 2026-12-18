<?php

namespace App\Http\Controllers;

use App\Actions\ReviseQualityCertificate;
use App\Http\Requests\CertificateRevisionRequest;
use App\Models\ISOActivityLog;
use App\Models\QualityCertificate;
use App\Models\QualityCertificateRevision;
use App\Models\User;
use App\Services\SampleLaboratoryAccess;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Document;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

class ISORevisionController extends Controller
{
    private const AUTHORS = ['createdBy:id,name', 'approvedBy:id,name'];

    public function __construct(private readonly SampleLaboratoryAccess $laboratory) {}

    /** @return array<string, mixed> */
    private function context(QualityCertificate $certificate): array
    {
        $certificate->loadMissing(['currentRevision:id,quality_certificate_id,version,revision_number,effective_date,change_type,is_current,approved_by_id', 'currentRevision.approvedBy:id,name']);
        $actor = request()->user();

        return [
            'certificate' => $certificate,
            'approvers' => $actor->can('validate_quality_certificates') && ! session()->has('impersonate') ? [$actor->only('id', 'name')] : [],
            'revisionAccess' => [
                'context_lab_id' => $this->laboratory->activeLabId(),
                'expected_version' => $certificate->revisionKey(),
            ],
        ];
    }

    public function index(QualityCertificate $certificate): Response
    {
        $logs = ISOActivityLog::forCertificate($certificate);
        $revisions = $certificate->revisions()
            ->with(self::AUTHORS)
            ->select(['id', 'quality_certificate_id', 'revision_number', 'version', 'change_type', 'change_reason',
                'change_description', 'is_current', 'created_by_id', 'approved_by_id', 'effective_date',
                'created_at', 'superseded_date', 'compliance_metadata', 'snapshot_data->certificate as historical'])
            ->withCasts(['historical' => 'array'])
            ->orderByDesc('revision_number')->paginate(20)
            ->through(function (QualityCertificateRevision $revision) use ($certificate): QualityCertificateRevision {
                $revision->historical = (int) ($revision->historical['id'] ?? 0) === $certificate->id
                    ? Arr::only($revision->historical, ['obs', 'extra_data']) : [];

                return $revision;
            });

        return Inertia::render('QualityCertificates/ISORevisions/Index', [
            ...$this->context($certificate->load(['customer:id,name', 'product:id,name', 'warehouse:id,name'])),
            'revisions' => $revisions,
            'evidence' => [
                'activity_count' => (clone $logs)->count(),
                'with_reason' => $certificate->revisions()->whereRaw("trim(change_reason) <> ''")->count(),
            ],
            'activityLogs' => $logs->with('causer:id,name')->orderByDesc('id')->limit(10)
                ->get(['id', 'event', 'causer_id', 'causer_type', 'description', 'created_at']),
        ]);
    }

    public function create(QualityCertificate $certificate): Response
    {
        $context = $this->context($certificate);
        abort_unless($context['approvers'], 403);

        return Inertia::render('QualityCertificates/ISORevisions/Create', $context);
    }

    public function store(CertificateRevisionRequest $request, QualityCertificate $certificate, ReviseQualityCertificate $revise, ?QualityCertificateRevision $revision = null): RedirectResponse
    {
        $created = $revise->execute($this->laboratory->activeLabId(), $request->user()->id, $certificate->id, $request->validated(), $revision?->id);

        return to_route('qualitycertificates.iso-revisions.index', $certificate)->with('toast', [
            'title' => 'Revisão v'.$created->version.' registada',
            'message' => $revision ? 'Os campos da versão seleccionada foram repostos. O histórico anterior foi conservado.' : 'O histórico do boletim foi actualizado.',
        ]);
    }

    public function show(QualityCertificate $certificate, QualityCertificateRevision $revision): Response
    {
        $snapshot = $revision->snapshot_data ?? [];

        return Inertia::render('QualityCertificates/ISORevisions/Show', [
            ...$this->context($certificate),
            'revision' => $revision->load(self::AUTHORS)->makeHidden('snapshot_data'),
            'snapshot' => $snapshot,
            'relatedLogs' => ISOActivityLog::forCertificate($certificate)->whereIn('id', $revision->activity_log_ids ?? [])
                ->with('causer:id,name')->orderByDesc('id')->get(),
            'differences' => isset($snapshot['certificate']) ? $this->differences($snapshot['certificate'], $certificate->attributesToArray()) : [],
        ]);
    }

    public function snapshot(QualityCertificate $certificate, QualityCertificateRevision $revision): JsonResponse
    {
        return response()->json([
            'revision' => $revision->load(self::AUTHORS)->makeHidden('snapshot_data'),
            'snapshot' => $revision->snapshot_data,
            'certificate' => $certificate->only(['id', 'code', 'customer_id', 'product_id']),
        ]);
    }

    public function approvers(QualityCertificate $certificate): JsonResponse
    {
        return response()->json(['approvers' => $this->context($certificate)['approvers']]);
    }

    public function auditTrail(Request $request, QualityCertificate $certificate): Response
    {
        $filters = $request->validate([
            'causer_id' => ['nullable', 'integer', 'min:1'],
            'change_type' => ['nullable', 'string', 'max:150'],
            'entity_type' => ['nullable', 'string', 'max:150'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ]);
        $logs = ISOActivityLog::forCertificate($certificate);
        $options = [
            'users' => User::withTrashed()->whereIn('id', (clone $logs)->select('causer_id')
                ->whereIn('causer_type', [(new User)->getMorphClass(), User::class]))->orderBy('name')->get(['id', 'name']),
            'events' => (clone $logs)->whereNotNull('event')->distinct()->orderBy('event')->pluck('event'),
            'entities' => (clone $logs)->distinct()->orderBy('subject_type')->pluck('subject_type'),
        ];
        foreach (['causer_id' => 'causer_id', 'change_type' => 'event', 'entity_type' => 'subject_type'] as $key => $column) {
            if (isset($filters[$key])) {
                $logs->where($column, $filters[$key]);
            }
        }
        if (isset($filters['date_from'])) {
            $logs->where('created_at', '>=', $request->date('date_from')->startOfDay());
        }
        if (isset($filters['date_to'])) {
            $logs->where('created_at', '<', $request->date('date_to')->addDay()->startOfDay());
        }

        return Inertia::render('QualityCertificates/ISORevisions/AuditTrail', [
            'certificate' => $certificate->only('id', 'code'),
            'logs' => $logs->with('causer:id,name')->latest()->orderByDesc('id')->paginate(50)->withQueryString(),
            'filters' => (object) $filters,
            'options' => $options,
        ]);
    }

    public function export(QualityCertificate $certificate): Document
    {
        $pdf = PDF::loadView('exports.revision-history', [
            'certificate' => $certificate,
            'revisions' => $certificate->revisions()->with(self::AUTHORS)->orderByDesc('revision_number')->get(),
            'exportDate' => now(),
        ]);

        return PdfResponse::download($pdf, "historico-revisoes-{$certificate->code}.pdf");
    }

    public function compare(Request $request, QualityCertificate $certificate): Response|JsonResponse|Document
    {
        $from = $request->route('revision_a') ?? $request->route('revision') ?? $request->input('revision_a');
        $to = $request->route('revision_b') ?? $request->input('revision_b') ?? $certificate->currentRevision?->id;
        $ids = validator(['revision_a' => $from, 'revision_b' => $to], [
            'revision_a' => ['required', 'integer', 'min:1'],
            'revision_b' => ['required', 'integer', 'min:1'],
        ])->validate();
        if ((int) $ids['revision_a'] === (int) $ids['revision_b']) {
            throw ValidationException::withMessages(['revision_b' => 'Escolha duas revisões diferentes.']);
        }

        $pair = $certificate->revisions()->with(self::AUTHORS)->findOrFail(array_values($ids))->keyBy('id');
        $a = $pair[(int) $ids['revision_a']];
        $b = $pair[(int) $ids['revision_b']];
        $left = $a->snapshot_data ?? [];
        $right = $b->snapshot_data ?? [];
        $groups = [];
        $sections = [
            'certificate' => ['Dados do boletim', $left['certificate'] ?? $left, $right['certificate'] ?? $right],
            'iso' => ['Controlo da revisão', $a->compliance_metadata ?? [], $b->compliance_metadata ?? []],
            'metadata' => ['Autoria e motivo', [
                'change_reason' => $a->change_reason, 'change_type' => $a->change_type,
                'created_by' => $a->createdBy?->name, 'approved_by' => $a->approvedBy?->name,
            ], [
                'change_reason' => $b->change_reason, 'change_type' => $b->change_type,
                'created_by' => $b->createdBy?->name, 'approved_by' => $b->approvedBy?->name,
            ]],
        ];
        foreach (['collection_product' => 'Amostra', 'customer' => 'Cliente', 'warehouse' => 'Local', 'product' => 'Produto'] as $key => $label) {
            $sections[$key] = [$label, $left['relations'][$key] ?? [], $right['relations'][$key] ?? []];
        }
        foreach ($sections as $category => [$label, $before, $after]) {
            $items = $this->differences($before, $after);
            if ($items) {
                $groups[] = compact('category', 'label', 'items') + ['count' => count($items)];
            }
        }

        $oldResults = collect($left['relations']['results'] ?? [])->keyBy('id');
        $newResults = collect($right['relations']['results'] ?? [])->keyBy('id');
        $results = [];
        foreach ($oldResults->keys()->merge($newResults->keys())->unique() as $id) {
            $old = $oldResults->get($id, []);
            $new = $newResults->get($id, []);
            foreach ($this->differences($old, $new) as $item) {
                $item['label'] = ($new['parameter_label'] ?? $old['parameter_label'] ?? 'Resultado').' #'.$id.' · '.$item['label'];
                $item['field'] = $id.'.'.$item['field'];
                $results[] = $item;
            }
        }
        if ($results) {
            $groups[] = ['category' => 'results', 'label' => 'Resultados', 'items' => $results, 'count' => count($results)];
        }

        $data = [
            'certificate' => $certificate, 'revisionA' => $a->makeHidden('snapshot_data'),
            'revisionB' => $b->makeHidden('snapshot_data'), 'differences' => $groups,
        ];
        if ($request->routeIs('iso-revisions.export-comparison')) {
            return PdfResponse::download(PDF::loadView('exports.revision-comparison', $data),
                "comparacao-{$certificate->code}-{$a->version}-{$b->version}.pdf");
        }

        return $request->wantsJson() ? response()->json($data) : Inertia::render('QualityCertificates/ISORevisions/Compare', $data);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array<string,mixed>>
     */
    private function differences(array $before, array $after): array
    {
        $labels = [
            'code' => 'Código', 'status' => 'Estado', 'name' => 'Nome', 'description' => 'Descrição', 'address' => 'Morada', 'obs' => 'Observações',
            'customer_id' => 'Cliente', 'product_id' => 'Produto', 'warehouse_id' => 'Local', 'collection_id' => 'Amostra',
            'validated_at' => 'Data de validação', 'validated_by' => 'Validador', 'extra_data' => 'Dados adicionais',
            'iso_section' => 'Referência', 'risk_assessment' => 'Risco', 'change_type' => 'Tipo de alteração',
            'change_category' => 'Categoria', 'approval_workflow' => 'Aprovação', 'restored_from_revision' => 'Revisão reposta',
            'change_reason' => 'Motivo', 'created_by' => 'Autor', 'approved_by' => 'Aprovado por', 'approved_date' => 'Data de aprovação',
            'inserted_value' => 'Valor registado', 'verified_value' => 'Valor verificado', 'approved_value' => 'Valor aprovado',
            'parameter_id' => 'Parâmetro', 'parameter_label' => 'Nome do parâmetro', 'start_date' => 'Início', 'end_date' => 'Fim',
        ];
        $items = [];
        foreach (array_intersect_key($labels, $before + $after) as $field => $label) {
            $valueA = $before[$field] ?? null;
            $valueB = $after[$field] ?? null;
            if ($valueA === $valueB) {
                continue;
            }
            $items[] = compact('field', 'label', 'valueA', 'valueB') + [
                'change_type' => $valueA === null ? 'ADDED' : ($valueB === null ? 'REMOVED' : 'MODIFIED'),
            ];
        }

        return $items;
    }
}
