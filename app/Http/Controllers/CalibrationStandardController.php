<?php

namespace App\Http\Controllers;

use App\Actions\ManageCalibrationStandard;
use App\Http\Requests\CalibrationStandardCertificateRequest;
use App\Http\Requests\CalibrationStandardRequest;
use App\Http\Requests\ReviewCalibrationReferenceRequest;
use App\Http\Resources\CalibrationJobResource;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\InventoryItem;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\CalibrationTraceability;
use App\Services\CalibrationTraceUsage;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\ReagentRegister;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\CalibrationReferences;
use App\Support\EquipmentStatus;
use App\Support\PdfResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CalibrationStandardController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly CalibrationTraceability $trace,
        private readonly ManageCalibrationStandard $manage,
        private readonly CalibrationTraceUsage $usage,
    ) {}

    private function lab(Request $request, ?CalibrationStandard $standard = null): int
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $lab = $this->laboratoryAccess->activeLabId();
        abort_if($standard && (int) $standard->lab_id !== $lab, 404);

        return $lab;
    }

    /** @return array<string,mixed> */
    private function options(User $actor, int $lab): array
    {
        $write = ! session()->has('impersonate');

        return [
            'contextLabId' => $lab, 'today' => today()->toDateString(),
            'disciplines' => CalibrationProcedure::DISCIPLINES, 'kinds' => CalibrationStandard::KINDS,
            'decisions' => CalibrationStandardCertificate::DECISIONS, 'origins' => CalibrationStandardCertificate::ORIGINS,
            'can' => [
                'materials' => ReagentRegister::readable($actor),
                'manage' => $write && $actor->can('manage_calibration_resources'),
                'approve' => $write && $actor->can('approve_calibrations'),
                'equipment' => $actor->can('view_iequipments'),
                'calibrate' => $write && $actor->can('add_calibrations'),
                'createCase' => $write && $actor->can('view_occurrences') && $actor->can('add_occurrences'),
                'linkCase' => $write && $actor->can('view_occurrences') && $actor->can('edit_occurrences'),
            ],
        ];
    }

    public function index(Request $request): Response
    {
        $lab = $this->lab($request);
        $item = null;
        if ($request->integer('item')) {
            abort_unless($request->user()->can('view_iequipments') && $request->user()->can('manage_calibration_resources'), 403);
            $item = InventoryItem::forLaboratory($lab)->equipment()->findOrFail($request->integer('item'));
        }
        $today = CarbonImmutable::today();
        $blocked = CalibrationTraceability::blocked($lab);

        return Inertia::render('Calibration/Standards/Index', [
            ...$this->options($request->user(), $lab),
            'item' => $item?->only(['id', 'code', 'name', 'brand', 'model', 'serial_number']),
            'standards' => CalibrationStandard::query()->where('lab_id', $lab)
                ->with(['certificates.issues' => fn ($q) => $q->where('lab_id', $lab)->whereNull('verified_at'),
                    'inventoryItem' => fn ($item) => $item->where('lab_id', $lab)->equipment()->with(EquipmentStatus::SUMMARY)])
                ->orderBy('discipline')->orderBy('code')->get()
                ->map(fn (CalibrationStandard $standard): array => $this->summary($standard, $today, $blocked)),
        ]);
    }

    public function references(Request $request): JsonResponse
    {
        $lab = $this->lab($request);
        $day = $request->validate(['on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']])['on'];

        return response()->json(CalibrationReferences::on($lab, CarbonImmutable::parse($day))->values())
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, CalibrationStandard $standard, LaboratoryWorkflowOwnership $ownership): Response
    {
        $lab = $this->lab($request, $standard);
        $actor = $request->user();
        $options = $this->options($actor, $lab);
        $can = $options['can'];
        $detail = $this->detail($standard, $actor);
        if ($request->has('certificate')) {
            $selected = filter_var($request->query('certificate'), FILTER_VALIDATE_INT);
            abort_unless($selected && $detail['certificates']->containsStrict('id', $selected), 404);
        }

        return Inertia::render('Calibration/Standards/Show', [
            ...$options, ...$detail,
            'people' => $can['manage'] || $can['approve'] ? $ownership->eligibleUsers($lab)->orderBy('name')->get()
                ->filter(fn (User $user): bool => $user->can('view_calibrations') && $user->can('manage_calibration_resources'))
                ->map(fn (User $user): array => $user->only(['id', 'name']))->values() : [],
            'sources' => $can['manage'] && $can['equipment'] ? $this->trace->internalOptions($standard) : [],
        ]);
    }

    public function pdf(Request $request, CalibrationStandard $standard, GeneralSettings $settings, ?int $certificate = null): HttpResponse
    {
        $lab = $this->lab($request, $standard);
        $selected = $certificate ?? $standard->currentCertificate?->id;
        abort_unless($selected && $standard->certificates()->whereKey($selected)->exists(), 404);
        $detail = $this->detail($standard, $request->user(), $selected);
        $report = PDF::loadView('PDFs.calibration-reference', [
            ...$detail, 'certificate' => $detail['certificates']->firstWhere('id', $selected),
            'settings' => $settings, 'laboratory' => VAPLab::whereKey($lab)->value('name'), 'issued_by' => $request->user()->name,
        ], [], ['format' => 'A4']);

        return PdfResponse::download($report, 'PAD-'.$selected.'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string,mixed> */
    private function detail(CalibrationStandard $standard, User $actor, ?int $selected = null): array
    {
        $lab = (int) $standard->lab_id;
        $blocked = CalibrationTraceability::blocked($lab);
        $standard->load(['certificates' => fn ($query) => $query->withCount('jobs'),
            'certificates.issues' => fn ($q) => $q->where('lab_id', $lab)->with(['owner:id,name', 'nonConformity']),
            'inventoryItem' => fn ($item) => $item->where('lab_id', $lab)->equipment()->with(EquipmentStatus::SUMMARY)]);
        $item = $actor->can('view_iequipments') ? $standard->inventoryItem : null;
        $usage = $this->usage->dossier($standard, $actor, $blocked, $selected);
        $cards = $this->usage->issueCards($lab, $standard->certificates->pluck('issues')->collapse(), $actor);
        $summary = $this->summary($standard, CarbonImmutable::today(), $blocked);

        return [
            'standard' => [
                ...$summary, ...$standard->only(['manufacturer', 'model', 'notes']), 'revision' => $standard->revision(),
                'locked' => $standard->certificates->where('decision', '!=', 'cancelled')->isNotEmpty(),
                'inventory_item_id' => $item?->id,
                'item' => $item ? trim($item->code.' · '.$item->name, ' ·') : null,
                'equipment' => $item ? ['url' => route('vap-inventory.items.show', $item), 'status' => EquipmentStatus::summary($item)] : null,
            ],
            'certificates' => $standard->certificates->map(function (CalibrationStandardCertificate $certificate, int $index) use ($standard, $blocked, $actor, $cards): array {
                $previous = $standard->certificates->skip($index + 1)->whereIn('decision', CalibrationStandardCertificate::HISTORICAL)->first();

                return [
                    ...$certificate->only(['id', 'number', 'issuer', 'accreditation', 'coverage_factor', 'drift', 'notes', 'origin', 'method',
                        'reference', 'evidence_reference', 'decision', 'review_note', 'events', 'source_certificate_id']),
                    'revision' => $certificate->revision(),
                    'calibrated_at' => $certificate->calibrated_at->toDateString(), 'due_at' => $certificate->due_at->toDateString(),
                    ...CalibrationReferences::points($certificate, $previous),
                    'jobs' => $certificate->getAttribute('jobs_count'), 'chain' => CalibrationTraceability::chain($certificate),
                    'blocked' => in_array($certificate->id, $blocked, true),
                    'blocked_nodes' => array_values(array_intersect(array_column(CalibrationTraceability::chain($certificate), 'id'), $blocked)),
                    'otherReviewer' => $certificate->decision === 'pending'
                        && $this->trace->independentReviewerRequired($actor, $standard->lab_id, $certificate->created_by_id),
                    'issues' => $certificate->issues->map(fn (CalibrationTraceIssue $issue): array => $cards[$issue->id]),
                ];
            }),
            'usage' => Arr::except($usage, 'job_ids'),
            'jobs' => CalibrationJobResource::collection(CalibrationJob::query()->where('lab_id', $lab)->whereKey($usage['job_ids'])
                ->with(['instrument', 'customer:id,name', 'technician:id,name', 'currentCertificate'])->latest('calibrated_at')->latest('id')->get())->resolve(),
        ];
    }

    /** @param list<int> $blocked
     * @return array<string,mixed> */
    private function summary(CalibrationStandard $standard, CarbonImmutable $today, array $blocked): array
    {
        $described = CalibrationReferences::describe($standard, $today, $blocked);
        $nominals = array_column($described['values'], 'nominal');
        $issues = $standard->certificates->pluck('issues')->collapse()->whereNull('verified_at');

        return [
            ...Arr::except($described, ['values', 'chain', 'version', 'drift_source']), ...$standard->only(['status', 'status_reason']),
            'range' => $nominals === [] ? null : [min($nominals), max($nominals)],
            'days_left' => $described['certificate'] === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($described['certificate']['due_at']), false),
            'pending' => $standard->certificates->where('decision', 'pending')->pluck('id'),
            'returned' => $standard->certificates->where('decision', 'returned')->pluck('id'),
            'alerts' => $issues->pluck('reference_id')->values(),
            'investigation_due' => $issues->min('due_on')?->toDateString(),
            'chain_count' => count($described['chain']),
            'search_terms' => $standard->certificates->mapWithKeys(fn ($cert): array => [$cert->id => $cert->number.' '.$cert->issuer]),
        ];
    }

    public function store(CalibrationStandardRequest $request): RedirectResponse
    {
        $standard = $this->manage->save($request->user()->id, $this->lab($request), null, null, $request->values());

        return to_route('calibration.standards.show', $standard)->with('toast', ['title' => 'Padrão registado', 'message' => 'Junte agora o certificado de calibração.']);
    }

    public function update(CalibrationStandardRequest $request, CalibrationStandard $standard): RedirectResponse
    {
        $this->manage->save($request->user()->id, $this->lab($request, $standard), $standard->id, $request->validated('revision'), $request->values());

        return back()->with('toast', ['title' => 'Padrão actualizado', 'message' => $standard->code]);
    }

    public function destroy(Request $request, CalibrationStandard $standard): RedirectResponse
    {
        $this->manage->remove($request->user()->id, $this->lab($request, $standard), $standard->id, $request->string('revision')->toString());

        return to_route('calibration.standards.index')->with('toast', ['title' => 'Padrão apagado', 'message' => $standard->code]);
    }

    public function storeCertificate(CalibrationStandardCertificateRequest $request, CalibrationStandard $standard): RedirectResponse
    {
        $this->manage->submit($request->user()->id, $this->lab($request, $standard), $standard->id, null, $request->validated('revision'), $request->values());

        return back()->with('toast', ['title' => 'Certificado enviado para revisão', 'message' => 'Os novos valores ficam disponíveis após aprovação.']);
    }

    public function updateCertificate(CalibrationStandardCertificateRequest $request, CalibrationStandard $standard, CalibrationStandardCertificate $certificate): RedirectResponse
    {
        $this->manage->submit($request->user()->id, $this->lab($request, $standard), $standard->id, $certificate->id, $request->validated('revision'), $request->values());

        return back()->with('toast', ['title' => 'Certificado reenviado para revisão', 'message' => $certificate->number]);
    }

    public function review(ReviewCalibrationReferenceRequest $request, CalibrationStandard $standard, CalibrationStandardCertificate $certificate): RedirectResponse
    {
        $this->manage->review($request->user()->id, $this->lab($request, $standard), $standard->id, $certificate->id, $request->validated('revision'), $request->values());

        return back()->with('toast', ['title' => $request->validated('decision') === 'approved' ? 'Certificado aprovado' : 'Certificado devolvido', 'message' => $certificate->number]);
    }

    public function evidence(Request $request, CalibrationStandard $standard, CalibrationStandardCertificate $certificate, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $this->lab($request, $standard);
        abort_unless($certificate->calibration_standard_id === $standard->id, 404);

        return $files->download($certificate, collect($certificate->events)->pluck('files')->collapse(), $media);
    }

    public function destroyCertificate(Request $request, CalibrationStandard $standard, CalibrationStandardCertificate $certificate): RedirectResponse
    {
        $this->manage->cancel($request->user()->id, $this->lab($request, $standard), $standard->id, $certificate->id, $request->string('revision')->toString());

        return back()->with('toast', ['title' => 'Envio cancelado', 'message' => $certificate->number]);
    }
}
