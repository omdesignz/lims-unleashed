<?php

namespace App\Http\Controllers;

use App\Http\Requests\CalibrationJobRequest;
use App\Http\Requests\CalibrationMeasurementRequest;
use App\Http\Requests\CalibrationReceptionRequest;
use App\Http\Resources\CalibrationJobResource;
use App\Models\CalibrationCertificate;
use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\InventoryItem;
use App\Models\User;
use App\Services\CalibrationWorkflow;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\CalibrationReferences;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

/** Calibration jobs of the active laboratory, from reception to delivery. */
class CalibrationJobController extends Controller
{
    private const BOARD_SIZE = 8;

    /** Each step of the workflow, who may take it and what it needs to be told. */
    private const STEPS = [
        'submit' => ['ability' => 'edit_calibrations', 'field' => null, 'done' => 'Medições entregues para revisão.'],
        'return' => ['ability' => 'approve_calibrations', 'field' => 'reason', 'done' => 'Ordem devolvida para correcção.'],
        'issue' => ['ability' => 'approve_calibrations', 'field' => null, 'done' => 'Certificado emitido.'],
        'amend' => ['ability' => 'approve_calibrations', 'field' => 'reason', 'done' => 'Ordem reaberta. O certificado actual mantém-se válido até emitir o corrigido.'],
        'void' => ['ability' => 'approve_calibrations', 'field' => 'reason', 'done' => 'Certificado anulado.'],
        'deliver' => ['ability' => 'edit_calibrations', 'field' => 'receiver', 'done' => 'Entrega registada.'],
        'cancel' => ['ability' => 'edit_calibrations', 'field' => 'reason', 'done' => 'Ordem cancelada.'],
    ];

    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly CalibrationWorkflow $workflow,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', Rule::in([...CalibrationJob::STAGES, CalibrationJob::CANCELLED, 'overdue'])],
        ]);

        return Inertia::render('Calibration/Jobs/Index', [
            'jobs' => fn () => CalibrationJobResource::collection($this->search($filters)->paginate(20)->withQueryString()),
            'board' => fn (): array => $this->board(),
            'stats' => fn (): array => $this->stats(),
            'filters' => ['search' => $filters['search'] ?? '', 'stage' => $filters['stage'] ?? ''],
            'setup' => fn (): array => [
                'procedures' => CalibrationProcedure::query()->where('lab_id', $this->labId())->where('status', 'active')->count(),
                'standards' => DB::table('calibration_standards')->where('lab_id', $this->labId())->where('status', 'active')->whereNull('deleted_at')->count(),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('add_calibrations'), 403);
        $labId = $this->labId();
        $chosen = $request->integer('instrument') ?: null;
        $item = $request->integer('item') ? InventoryItem::query()->where('lab_id', $labId)->find($request->integer('item')) : null;
        $chosen ??= $item ? CalibrationInstrument::query()->where('lab_id', $labId)->where('inventory_item_id', $item->id)->value('id') : null;
        $instrument = $chosen ? CalibrationInstrument::query()->where('lab_id', $labId)->with(['customer:id,name', 'inventoryItem:id,name,code'])->find($chosen) : null;

        return Inertia::render('Calibration/Jobs/Create', [
            'procedures' => $this->activeProcedures(),
            'technicians' => $this->technicians(),
            'instrument' => $instrument ? CalibrationInstrumentController::option($instrument) : null,
            'item' => $item && ! $instrument ? ['id' => $item->id, 'name' => $item->name, 'code' => $item->code] : null,
            'disciplines' => CalibrationProcedure::DISCIPLINES,
        ]);
    }

    public function store(CalibrationReceptionRequest $request): RedirectResponse
    {
        $labId = $this->labId();
        $data = $request->validated();
        $jobs = DB::transaction(fn (): array => array_map(fn (array $item): CalibrationJob => $this->workflow->open(
            $request->user(), $labId,
            CalibrationInstrument::query()->where('lab_id', $labId)->findOrFail($item['calibration_instrument_id']),
            [...collect($data)->except('items')->all(), 'calibration_procedure_id' => $item['calibration_procedure_id'], 'condition_notes' => $item['condition_notes'] ?? null],
        ), $data['items']));

        return (count($jobs) === 1 ? to_route('calibration.jobs.show', $jobs[0]) : to_route('calibration.jobs.index'))->with('toast', [
            'title' => count($jobs) === 1 ? 'Instrumento recebido' : count($jobs).' instrumentos recebidos',
            'message' => count($jobs) === 1 ? 'Ordem '.$jobs[0]->number.'.' : 'Ordens '.$jobs[0]->number.' a '.$jobs[count($jobs) - 1]->number.'.',
        ]);
    }

    public function show(Request $request, CalibrationJob $job): Response
    {
        $this->authorizeJob($request, $job, 'view_calibrations');
        $job->load(['instrument.customer:id,name', 'instrument.inventoryItem:id,name,code', 'customer:id,name', 'technician:id,name', 'measuredBy:id,name', 'procedure', 'certificates.issuedBy:id,name']);
        $procedure = $job->procedure_snapshot ?? $job->procedure->snapshot();
        $open = in_array($job->status, CalibrationJob::OPEN, true);
        $user = $request->user();

        return Inertia::render('Calibration/Jobs/Show', [
            'job' => [
                ...$job->only(['id', 'number', 'status', 'revision', 'site', 'site_address', 'customer_reference', 'condition_notes', 'conformity_requested',
                    'interval_agreed', 'environment', 'measurements', 'results', 'adjusted', 'adjustment_notes', 'remarks', 'deviation_notes', 'review_notes', 'amendment_reason',
                    'delivered_to', 'cancel_reason', 'calibration_procedure_id', 'technician_id']),
                'received_at' => $job->received_at->toDateString(), 'due_at' => $job->due_at?->toDateString(), 'calibrated_at' => $job->calibrated_at?->toDateString(),
                'submitted_at' => $job->submitted_at?->toIso8601String(), 'delivered_at' => $job->delivered_at?->toIso8601String(),
                'is_overdue' => $job->isOverdue(), 'customer' => $job->customer?->name, 'technician' => $job->technician?->name, 'measured_by' => $job->measuredBy?->name,
                'started' => $job->procedure_snapshot !== null,
            ],
            'instrument' => [
                ...($job->instrument_snapshot ?? $job->instrument->snapshot()),
                'id' => $job->calibration_instrument_id, 'interval_months' => $job->instrument->interval_months, 'own_equipment' => $job->instrument->inventoryItem?->only(['id', 'name', 'code']),
            ],
            'procedure' => $procedure,
            'newerProcedure' => $job->procedure_snapshot !== null && $open && $job->procedure->revision > $job->procedure_snapshot['revision'] ? $job->procedure->revision : null,
            'standards' => $open ? CalibrationReferences::on($this->labId(), CarbonImmutable::parse($job->calibrated_at ?? today()))->values() : $this->workflow->standardsOf($job)->values(),
            'missing' => $job->status === CalibrationJob::MEASURING || $job->status === CalibrationJob::REVIEW ? $this->workflow->missing($job) : [],
            'certificates' => $job->certificates->map(fn (CalibrationCertificate $certificate): array => [
                ...$certificate->only(['id', 'number', 'version', 'status', 'amendment_reason', 'void_reason']),
                'issued_at' => $certificate->issued_at->toIso8601String(), 'issued_by' => $certificate->issuedBy?->name,
                'conformity' => $certificate->payload['conformity'] ?? null, 'next_calibration_at' => $certificate->payload['next_calibration_at'] ?? null,
                'verify_url' => route('calibration.verify', $certificate->verification_code), 'intact' => $certificate->isIntact(),
            ]),
            'previous' => $this->previous($job),
            'history' => $this->history($job),
            'procedures' => fn () => $job->procedure_snapshot === null ? $this->activeProcedures() : [],
            'technicians' => fn () => $open ? $this->technicians() : [],
            'permissions' => [
                'edit' => $user->can('edit_calibrations'), 'approve' => $user->can('approve_calibrations'),
                'ownWork' => $job->status === CalibrationJob::REVIEW && $this->workflow->ownWork($user, $job),
            ],
        ]);
    }

    public function update(CalibrationJobRequest $request, CalibrationJob $job): RedirectResponse
    {
        $this->authorizeJob($request, $job, 'edit_calibrations');
        $data = $request->validated();
        $this->workflow->plan($request->user(), $job, $data['revision'], collect($data)->except('revision')->all());

        return back()->with('toast', ['title' => 'Ordem actualizada', 'message' => 'As alterações foram guardadas.']);
    }

    public function measurements(CalibrationMeasurementRequest $request, CalibrationJob $job): RedirectResponse
    {
        $this->authorizeJob($request, $job, 'edit_calibrations');
        $data = $request->validated();
        $this->workflow->record($request->user(), $job, $data['revision'], collect($data)->except('revision')->all());

        return back()->with('toast', ['title' => 'Medições guardadas', 'message' => 'Pode continuar mais tarde.']);
    }

    public function step(Request $request, CalibrationJob $job, string $step): RedirectResponse
    {
        ['ability' => $ability, 'field' => $field, 'done' => $done] = self::STEPS[$step];
        $this->authorizeJob($request, $job, $ability);
        $data = $request->validate([
            'revision' => ['required', 'integer'],
            ...($field === null ? [] : [$field => ['required', 'string', 'max:1000']]),
        ], attributes: ['reason' => 'motivo', 'receiver' => 'quem recebeu']);
        $method = $step === 'return' ? 'returnToBench' : $step;
        $job = $this->workflow->{$method}($request->user(), $job, $data['revision'], ...($field === null ? [] : [$data[$field]]));

        return back()->with('toast', ['title' => $job->number, 'message' => $done]);
    }

    /** @param array<string, mixed> $filters */
    private function search(array $filters): Builder
    {
        $stage = $filters['stage'] ?? null;

        return $this->jobs()
            ->when($stage === 'overdue', fn (Builder $query) => $this->overdue($query))
            ->when($stage && $stage !== 'overdue', fn (Builder $query) => $query->where('status', $stage))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $inner) => $inner
                ->where('number', 'ilike', "%{$search}%")
                ->orWhere('customer_reference', 'ilike', "%{$search}%")
                ->orWhereHas('certificates', fn (Builder $certificate) => $certificate->where('number', 'ilike', "%{$search}%"))
                ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'ilike', "%{$search}%"))
                ->orWhereHas('instrument', fn (Builder $instrument) => $instrument->whereAny(['name', 'code', 'serial_number', 'customer_tag', 'manufacturer', 'model'], 'ilike', "%{$search}%"))))
            ->with(['instrument', 'customer:id,name', 'technician:id,name', 'currentCertificate'])
            ->latest('received_at')->latest('id');
    }

    /** What is in the laboratory now, oldest commitment first. @return list<array<string, mixed>> */
    private function board(): array
    {
        return collect([CalibrationJob::RECEIVED, CalibrationJob::MEASURING, CalibrationJob::REVIEW, CalibrationJob::ISSUED])
            ->map(function (string $status): array {
                $query = $this->jobs()->where('status', $status);

                return [
                    'key' => $status, 'count' => (clone $query)->count(),
                    'records' => CalibrationJobResource::collection($query->with(['instrument', 'customer:id,name', 'technician:id,name', 'currentCertificate'])
                        ->orderByRaw('due_at asc nulls last')->orderBy('received_at')->orderBy('id')->limit(self::BOARD_SIZE)->get())->resolve(),
                ];
            })->all();
    }

    /** @return array<string, int> */
    private function stats(): array
    {
        $counts = $this->jobs()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'total' => (int) $counts->sum(),
            ...collect([...CalibrationJob::STAGES, CalibrationJob::CANCELLED])->mapWithKeys(fn (string $status): array => [$status => (int) ($counts[$status] ?? 0)])->all(),
            'overdue' => $this->overdue($this->jobs())->count(),
        ];
    }

    private function overdue(Builder $query): Builder
    {
        return $query->whereIn('status', CalibrationJob::OPEN)->whereDate('due_at', '<', today());
    }

    private function jobs(): Builder
    {
        return CalibrationJob::query()->where('lab_id', $this->labId());
    }

    /** The last certified results of the same instrument, to compare point by point. @return array<string, mixed>|null */
    private function previous(CalibrationJob $job): ?array
    {
        $certificate = CalibrationCertificate::query()->where('lab_id', $job->lab_id)->where('status', 'issued')
            ->whereHas('job', fn (Builder $query) => $query->where('calibration_instrument_id', $job->calibration_instrument_id)->whereKeyNot($job->id)
                ->when($job->calibrated_at, fn (Builder $inner) => $inner->whereDate('calibrated_at', '<=', $job->calibrated_at)))
            ->latest('issued_at')->latest('id')->first();
        if ($certificate === null) {
            return null;
        }
        $run = $certificate->payload['results']['as_left'] ?? $certificate->payload['results']['as_found'];

        return [
            'number' => $certificate->number, 'job_id' => $certificate->calibration_job_id, 'calibrated_at' => $certificate->payload['job']['calibrated_at'],
            'points' => array_map(fn (array $point): array => ['nominal' => $point['nominal'], 'direction' => $point['direction'], 'error' => $point['reported_error'] ?? null], $run['points'] ?? []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function history(CalibrationJob $job): array
    {
        return Activity::query()->with('causer')->where('log_name', CalibrationJob::LOG)
            ->where('subject_type', $job->getMorphClass())->where('subject_id', $job->id)->latest('id')->get()
            ->map(fn (Activity $entry): array => [
                'id' => $entry->id, 'title' => $entry->description, 'event' => $entry->event, 'note' => $entry->getProperty('note'),
                'actor' => $entry->causer?->name, 'at' => $entry->created_at->toIso8601String(),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function activeProcedures(): array
    {
        return CalibrationProcedure::query()->where('lab_id', $this->labId())->where('status', 'active')->orderBy('code')
            ->get(['id', 'code', 'title', 'discipline', 'unit', 'revision'])->toArray();
    }

    /** @return list<array{value: int, label: string}> */
    private function technicians(): array
    {
        return $this->ownership->eligibleUsers($this->labId())->orderBy('name')->get(['users.id', 'name'])
            ->filter(fn (User $user): bool => $user->can('edit_calibrations'))
            ->map(fn (User $user): array => ['value' => $user->id, 'label' => $user->name])->values()->all();
    }

    private function authorizeJob(Request $request, CalibrationJob $job, string $ability): void
    {
        abort_unless($request->user()->can($ability), 403);
        abort_unless((int) $job->lab_id === $this->labId(), 404);
    }

    private function labId(): int
    {
        return $this->laboratoryAccess->activeLabId();
    }
}
