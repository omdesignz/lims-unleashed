<?php

namespace App\Http\Controllers;

use App\Http\Requests\CalibrationInstrumentRequest;
use App\Http\Resources\CalibrationJobResource;
use App\Models\CalibrationCertificate;
use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\InventoryItem;
use App\Services\CalibrationWorkflow;
use App\Services\SampleLaboratoryAccess;
use App\Support\EquipmentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Every instrument the laboratory calibrates, with the date its next calibration is due. */
class CalibrationInstrumentController extends Controller
{
    /** The day of the last certified calibration, counted only while its certificate stands. */
    private const LAST = '(select max(j.calibrated_at) from calibration_jobs j where j.calibration_instrument_id = calibration_instruments.id and j.deleted_at is null
        and exists (select 1 from calibration_certificates c where c.calibration_job_id = j.id and c.status = \'issued\'))';

    private const NEXT = '('.self::LAST.' + make_interval(months => calibration_instruments.interval_months::int))::date';

    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly CalibrationWorkflow $workflow,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'view' => ['nullable', Rule::in(['overdue', 'due', 'never', 'customers', 'own', 'retired'])],
        ]);
        $view = $filters['view'] ?? null;

        return Inertia::render('Calibration/Instruments/Index', [
            'instruments' => fn () => $this->scoped($view)
                ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $inner) => $inner
                    ->whereAny(['name', 'code', 'serial_number', 'customer_tag', 'manufacturer', 'model'], 'ilike', "%{$search}%")
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'ilike', "%{$search}%"))))
                ->select('calibration_instruments.*')->selectRaw(self::LAST.' as last_calibrated_at')->selectRaw(self::NEXT.' as next_calibration_at')
                ->with(['customer:id,name', 'inventoryItem:id,name,code'])
                ->withCount(['jobs as open_jobs_count' => fn (Builder $query) => $query->whereIn('status', CalibrationJob::OPEN)])
                ->orderByRaw(in_array($view, ['overdue', 'due'], true) ? 'next_calibration_at asc' : 'calibration_instruments.name asc')->orderBy('calibration_instruments.id')
                ->paginate(25)->withQueryString()->through(fn (CalibrationInstrument $instrument): array => [
                    ...self::option($instrument),
                    'last_calibrated_at' => $instrument->getAttribute('last_calibrated_at'), 'next_calibration_at' => $instrument->getAttribute('next_calibration_at'),
                    'open_jobs' => $instrument->getAttribute('open_jobs_count'),
                ]),
            'stats' => fn (): array => collect(['overdue', 'due', 'never', 'customers', 'own', 'retired'])
                ->mapWithKeys(fn (string $key): array => [$key => $this->scoped($key)->count()])->put('total', $this->scoped(null)->count())->all(),
            'filters' => ['search' => $filters['search'] ?? '', 'view' => $view ?? ''],
            'disciplines' => CalibrationProcedure::DISCIPLINES,
            'procedures' => fn () => $this->procedures(),
        ]);
    }

    /** Instruments for the reception form: by customer, or the laboratory's own. */
    public function search(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'customer' => ['nullable', 'integer'], 'own' => ['nullable', 'boolean']]);

        return response()->json($this->scoped(null)
            ->when($data['customer'] ?? null, fn (Builder $query, int $customer) => $query->where('customer_id', $customer))
            ->when($request->boolean('own'), fn (Builder $query) => $query->whereNull('customer_id'))
            ->when($data['q'] ?? null, fn (Builder $query, string $search) => $query->whereAny(['name', 'code', 'serial_number', 'customer_tag'], 'ilike', "%{$search}%"))
            ->select('calibration_instruments.*')->selectRaw(self::LAST.' as last_calibrated_at')->selectRaw(self::NEXT.' as next_calibration_at')
            ->with(['customer:id,name', 'inventoryItem:id,name,code'])
            ->withCount(['jobs as open_jobs_count' => fn (Builder $query) => $query->whereIn('status', CalibrationJob::OPEN)])
            ->orderBy('name')->limit(100)->get()->map(fn (CalibrationInstrument $instrument): array => [
                ...self::option($instrument),
                'last_calibrated_at' => $instrument->getAttribute('last_calibrated_at'), 'next_calibration_at' => $instrument->getAttribute('next_calibration_at'),
                'open_jobs' => $instrument->getAttribute('open_jobs_count'),
            ]));
    }

    /** The laboratory's own equipment, to tie an instrument to its inventory record. */
    public function equipment(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $search = $request->string('q')->limit(120, '')->toString();

        $inventory = $request->user()->can('view_iequipments');
        $fields = $inventory ? ['name', 'code', 'internal_code', 'serial_number', 'model', 'brand', 'location'] : ['name', 'code'];

        return response()->json(InventoryItem::forLaboratory($this->laboratoryAccess->activeLabId())->equipment()->where('is_reagent', false)
            ->whereDoesntHave('equipmentControl', fn (Builder $control) => $control->where('state', 'retired'))
            ->unless($inventory, fn (Builder $items) => $items->where(fn (Builder $query) => $query
                ->whereNotNull('eq_cat_id')->orWhereNotNull('next_calibration_date')->orWhereNotNull('last_calibration_date')
                ->orWhereHas('equipmentControl', fn (Builder $control) => $control->where('calibration_required', true))))
            ->when($search !== '', fn (Builder $query) => $query->whereAny($fields, 'ilike', "%{$search}%"))
            ->orderBy('name')->orderBy('id')->limit(30)->get(['id', ...$fields])->map->only(['id', ...$fields]));
    }

    public function show(Request $request, CalibrationInstrument $instrument): Response
    {
        $this->authorizeInstrument($request, $instrument, 'view_calibrations');
        $instrument->load(['customer:id,name', 'inventoryItem' => fn ($item) => $item->where('lab_id', $instrument->lab_id)->equipment()->with(EquipmentStatus::SUMMARY), 'procedure:id,code,title']);
        $certificates = CalibrationCertificate::query()->where('lab_id', $instrument->lab_id)->where('status', 'issued')
            ->whereHas('job', fn (Builder $query) => $query->where('calibration_instrument_id', $instrument->id))->oldest('issued_at')->oldest('id')->get();
        $dates = DB::table('calibration_instruments')->where('id', $instrument->id)->selectRaw(self::LAST.' as last')->selectRaw(self::NEXT.' as next')->first();

        return Inertia::render('Calibration/Instruments/Show', [
            'instrument' => [
                ...self::option($instrument), ...$instrument->only(['accuracy_class', 'tolerance', 'location', 'notes', 'manufacturer', 'model', 'calibration_procedure_id']),
                'procedure' => $instrument->procedure ? $instrument->procedure->code.' · '.$instrument->procedure->title : null,
                'last_calibrated_at' => $dates->last, 'next_calibration_at' => $dates->next,
                'own_equipment' => EquipmentStatus::forCalibration($instrument->inventoryItem, $request->user(), $instrument->lab_id),
            ],
            'jobs' => CalibrationJobResource::collection($instrument->jobs()->with(['instrument', 'customer:id,name', 'technician:id,name', 'currentCertificate'])->latest('received_at')->latest('id')->limit(50)->get())->resolve(),
            // The error found at each point, calibration after calibration: what tells whether the interval is right.
            'trend' => $certificates->map(fn (CalibrationCertificate $certificate): array => [
                'number' => $certificate->number, 'calibrated_at' => $certificate->payload['job']['calibrated_at'], 'adjusted' => (bool) $certificate->payload['job']['adjusted'],
                'points' => array_values(array_map(fn (array $point): array => [
                    'nominal' => $point['nominal'], 'direction' => $point['direction'], 'error' => $point['reported_error'] ?? null, 'uncertainty' => $point['uncertainty'], 'tolerance' => $point['tolerance'],
                ], array_filter($certificate->payload['results']['as_found']['points'] ?? [], fn (array $point): bool => $point['error'] !== null))),
            ])->values(),
            'disciplines' => CalibrationProcedure::DISCIPLINES,
            'procedures' => $this->procedures(),
        ]);
    }

    public function store(CalibrationInstrumentRequest $request): RedirectResponse
    {
        $instrument = $this->register($request);

        return to_route('calibration.instruments.show', $instrument)->with('toast', ['title' => 'Instrumento registado', 'message' => $instrument->code.' · '.$instrument->name]);
    }

    /** The same from inside the reception form, which stays open. */
    public function quickStore(CalibrationInstrumentRequest $request): JsonResponse
    {
        return response()->json(self::option($this->register($request)->load(['customer:id,name', 'inventoryItem:id,name,code'])), 201);
    }

    public function update(CalibrationInstrumentRequest $request, CalibrationInstrument $instrument): RedirectResponse
    {
        $this->authorizeInstrument($request, $instrument, 'edit_calibrations');
        $data = $request->validated();
        if (blank($data['code'] ?? null)) {
            unset($data['code']);
        }
        DB::transaction(function () use ($instrument, $data): void {
            $locked = CalibrationInstrument::query()->where('lab_id', $instrument->lab_id)->lockForUpdate()->findOrFail($instrument->id);
            $locked->fill($data);
            if ($locked->isDirty('inventory_item_id') && $locked->jobs()->withTrashed()->exists()) {
                throw ValidationException::withMessages(['inventory_item_id' => 'Um instrumento com ordens registadas não pode mudar de equipamento.']);
            }
            if ($locked->inventory_item_id && $locked->customer_id) {
                throw ValidationException::withMessages(['customer_id' => 'O equipamento do laboratório não pode ser atribuído a um cliente.']);
            }
            abort_unless($locked->save(), 409);
        });

        return back()->with('toast', ['title' => 'Instrumento actualizado', 'message' => 'Os certificados já emitidos mantêm os dados de então.']);
    }

    public function destroy(Request $request, CalibrationInstrument $instrument): RedirectResponse
    {
        $this->authorizeInstrument($request, $instrument, 'edit_calibrations');
        if ($instrument->jobs()->withTrashed()->exists()) {
            return back()->withErrors(['instrument' => 'Este instrumento tem calibrações. Retire-o de serviço em vez de o apagar.']);
        }
        $instrument->delete();

        return to_route('calibration.instruments.index')->with('toast', ['title' => 'Instrumento apagado', 'message' => $instrument->name]);
    }

    private function register(CalibrationInstrumentRequest $request): CalibrationInstrument
    {
        $labId = $this->laboratoryAccess->activeLabId();

        return DB::transaction(function () use ($request, $labId): CalibrationInstrument {
            $data = $request->validated();
            $data['code'] = filled($data['code'] ?? null) ? $data['code'] : $this->workflow->nextInstrumentCode($labId);

            return CalibrationInstrument::query()->create([...$data, 'lab_id' => $labId, 'created_by_id' => $request->user()->id])->refresh();
        });
    }

    /** @return array<string, mixed> */
    public static function option(CalibrationInstrument $instrument): array
    {
        return [
            ...$instrument->only(['id', 'code', 'name', 'discipline', 'serial_number', 'customer_tag', 'unit', 'range_min', 'range_max', 'resolution', 'interval_months', 'status', 'calibration_procedure_id', 'customer_id', 'inventory_item_id']),
            'make' => trim($instrument->manufacturer.' '.$instrument->model) ?: null,
            'customer' => $instrument->customer?->name,
            'item' => $instrument->inventoryItem ? trim($instrument->inventoryItem->code.' · '.$instrument->inventoryItem->name, ' ·') : null,
        ];
    }

    private function scoped(?string $view): Builder
    {
        $query = CalibrationInstrument::query()->where('calibration_instruments.lab_id', $this->laboratoryAccess->activeLabId())
            ->where('calibration_instruments.status', $view === 'retired' ? 'retired' : 'active');

        return match ($view) {
            'overdue' => $query->whereRaw(self::NEXT.' < ?', [today()->toDateString()]),
            'due' => $query->whereRaw(self::NEXT.' between ? and ?', [today()->toDateString(), today()->addDays(60)->toDateString()]),
            'never' => $query->whereRaw(self::LAST.' is null'),
            'customers' => $query->whereNotNull('customer_id'),
            'own' => $query->whereNull('customer_id'),
            default => $query,
        };
    }

    /** @return list<array<string, mixed>> */
    private function procedures(): array
    {
        return CalibrationProcedure::query()->where('lab_id', $this->laboratoryAccess->activeLabId())->where('status', 'active')->orderBy('code')
            ->get(['id', 'code', 'title', 'discipline', 'unit'])->toArray();
    }

    private function authorizeInstrument(Request $request, CalibrationInstrument $instrument, string $ability): void
    {
        abort_unless($request->user()->can($ability), 403);
        abort_unless((int) $instrument->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }
}
