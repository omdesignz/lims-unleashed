<?php

namespace App\Http\Controllers;

use App\Actions\RecordControlRun;
use App\Actions\ReviewControlPoint;
use App\Http\Requests\ControlChartRequest;
use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\Product;
use App\Models\UncertaintyBudget;
use App\Models\VAPSampleEntry;
use App\Services\ControlChartFeed;
use App\Services\ControlChartSignals;
use App\Services\EquipmentLinks;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\ManagementReviewDecisions;
use App\Services\QualityControlDeviations;
use App\Services\SampleLaboratoryAccess;
use App\Services\UncertaintyControls;
use App\Support\ControlChartDocument;
use App\Support\ControlChartEvaluation;
use App\Support\ControlChartPerformance;
use App\Support\ProficiencyPerformance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Activity;

/**
 * Control charts of the active laboratory: their limits, the control values
 * recorded on them and the action taken when a value is out of control.
 * A recorded value is never edited: a wrong value is excluded, with its
 * reason, and the right one recorded.
 */
class ControlChartController extends Controller
{
    /** @var array<string, string> */
    private const POINT_NAMES = [
        'measured_at' => 'data da medição',
        'value' => 'valor',
        'replicate_a' => 'primeira réplica',
        'replicate_b' => 'segunda réplica',
        'run_reference' => 'corrida ou lote analítico',
        'notes' => 'notas',
        'entries' => 'valores',
    ];

    /** Points a chart on the wall shows; the rules look back eleven at most. */
    private const RECENT_POINTS = 30;

    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly ControlChartFeed $feed,
        private readonly LaboratoryWorkflowMutationAccess $mutationAccess,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeAbility('view');
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,archived'],
            'need' => ['nullable', 'in:action,source,late,unset,warning,steady'],
        ]);
        $status = $filters['status'] ?? 'active';

        $search = trim($filters['search'] ?? '');
        $pattern = '%'.addcslashes($search, '%_\\').'%';
        $canViewSamples = $request->user()->can('view_samples');
        $labId = $this->laboratoryAccess->activeLabId();
        $charts = $this->labCharts()
            ->with('points.'.QualityControlDeviations::POINT_RELATION)
            ->with(['parameter:id,name,code', 'controlProduct:id,name', 'points:id,control_chart_id,measured_at,value,replicate_a,replicate_b,excluded,corrective_action,first_signal,run_reference,sample_entry_id,result_id,paired_result_id', 'points.sampleEntry:id,lab_id'])
            ->where('status', $status)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereLike('name', $pattern)->orWhereLike('method', $pattern)->orWhereLike('control_material', $pattern)
                ->orWhereLike('material_lot', $pattern)
                ->orWhereHas('controlProduct', fn (Builder $product) => $product->whereLike('name', $pattern))
                ->orWhereHas('parameter', fn (Builder $parameter) => $parameter->whereLike('name', $pattern)->orWhereLike('code', $pattern))
                ->orWhereHas('points', fn (Builder $point) => $point->whereLike('run_reference', $pattern)
                    ->where(fn (Builder $source) => $source
                        ->where(fn (Builder $manual) => $manual->whereNull('sample_entry_id')->whereNull('result_id')->whereNull('paired_result_id'))
                        ->when($canViewSamples, fn (Builder $visible) => $visible->orWhereHas('sampleEntry', fn (Builder $entry) => $entry->where('lab_id', $labId)))))))
            ->orderBy('name')->orderBy('id')->get();
        $sourceIssues = $this->feed->openSourceIssues($labId, $charts);
        $charts = $charts->map(function (ControlChart $chart) use ($canViewSamples, $labId, $sourceIssues): array {
            $signals = ControlChartSignals::evaluate($chart);

            return [
                ...$this->summary($chart, $signals),
                'source_issues' => count($sourceIssues[$chart->id] ?? []),
                'first_source_issue' => array_key_first($sourceIssues[$chart->id] ?? []),
                'limits' => $chart->limits(), 'standard_deviation' => $chart->standard_deviation,
                'points' => $this->recentPoints($signals),
                'awaiting_action' => collect($signals)->where('needs_action', true)
                    ->map(fn (array $signal, int $index): array => [
                        ...Arr::only($signal, ['id', 'sequence', 'measured_at', 'measured_at_time', 'value', 'action_rule_labels', 'historical_signal']),
                        'run_reference' => $chart->points[$index]->visibleReference($labId, $canViewSamples),
                    ])->values()->all(),
            ];
        })->values();

        return Inertia::render('ControlCharts/Index', [
            'charts' => $charts,
            'filters' => ['search' => $search, 'status' => $status, 'need' => $status === 'active' ? ($filters['need'] ?? '') : ''],
            'rules' => ControlChartEvaluation::RULES,
            'types' => $this->options(ControlChart::TYPES),
            'permissions' => $this->permissions(),
        ]);
    }

    public function store(ControlChartRequest $request): RedirectResponse
    {
        $this->authorizeAbility('add');
        $data = $request->validated();

        $chart = ControlChart::query()->create([
            ...$data,
            ...$this->enteredLimits($data, $request),
            'lab_id' => $this->laboratoryAccess->activeLabId(),
            'status' => 'active',
            'created_by_id' => $request->user()->id,
        ]);

        $imported = $this->feed->feed($chart);

        return to_route('control-charts.show', $chart)->with('toast', [
            'title' => 'Carta de controlo criada',
            'message' => match (true) {
                $imported > 0 => $imported.' resultados aprovados das amostras de controlo foram trazidos para a carta.',
                ControlChartFeed::feedsFromResults($chart) => 'Os resultados aprovados das amostras de controlo entram na carta automaticamente.',
                $chart->limits() !== null => 'Registe os valores de controlo à medida que são obtidos.',
                default => 'Defina os limites, ou calcule-os quando tiver pelo menos '.ControlChartEvaluation::MINIMUM_POINTS_FOR_LIMITS.' pontos.',
            },
        ]);
    }

    public function show(ControlChart $chart): Response
    {
        $this->authorizeAbility('view');
        $this->assertOwns($chart);
        $chart->load(['parameter:id,name,code', 'controlProduct:id,name', 'points.recordedBy:id,name', 'points.correctiveActionBy:id,name', 'points.sampleEntry:id,code,lab_id', 'limitsSetBy:id,name']);
        $discrepancies = $this->feed->discrepancies($chart);
        $document = new ControlChartDocument($chart, $discrepancies['points']);

        return Inertia::render('ControlCharts/Show', [
            'chart' => [
                ...$this->summary($chart, $document->signals()),
                'chart_type' => $chart->chart_type,
                'limits_revision' => ControlChartSignals::limitsRevision($chart),
                'has_result_points' => $chart->points->contains(fn (ControlChartPoint $point): bool => $point->fromResult()),
                'parameter_id' => $chart->parameter ? ['value' => $chart->parameter->id, 'label' => trim($chart->parameter->code.' · '.$chart->parameter->name, ' ·')] : null,
                'control_product_id' => $chart->controlProduct ? ['value' => $chart->controlProduct->id, 'label' => $chart->controlProduct->name] : null,
                'feeds_from_results' => ControlChartFeed::feedsFromResults($chart),
                'matrix' => $chart->matrix,
                'material_lot' => $chart->material_lot,
                'centre_line' => $chart->centre_line,
                'standard_deviation' => $chart->standard_deviation,
                'limits_source' => $chart->limits_source,
                'limits_source_label' => ControlChart::LIMIT_SOURCES[$chart->limits_source] ?? null,
                'limits_basis' => $chart->limits_basis,
                'reference_value' => $chart->reference_value,
                'reference_uncertainty' => $chart->reference_uncertainty,
                'limits_point_count' => $chart->limits_point_count,
                'limits_set_at' => $chart->limits_set_at?->format('d/m/Y H:i'),
                'limits_set_by' => $chart->limitsSetBy?->name,
                'notes' => $chart->notes,
                'status' => $chart->status,
            ],
            'limits' => $chart->limits(),
            'points' => $document->points(),
            'statistics' => $document->statistics(),
            'performance' => ControlChartPerformance::of($chart, $document->points()),
            'budgetDraft' => $chart->status === 'active' && $chart->parameter && request()->user()->can(UncertaintyBudget::MANAGE) && ! session()->has('impersonate') ? [
                'lab_id' => $chart->lab_id, 'parameter' => $chart->parameter->only(['id', 'name', 'code']),
                'expressions' => UncertaintyBudget::EXPRESSIONS,
                'scope' => [
                    'title' => mb_substr($chart->parameter->name, 0, 200), 'parameter_id' => $chart->parameter_id,
                    'method' => $chart->method, 'matrix' => $chart->matrix, 'unit' => $chart->unit, 'level' => $chart->reference_value,
                    'notes' => 'Carta de controlo · '.$chart->name,
                ],
            ] : null,
            'uncertaintyBudgets' => UncertaintyControls::related(request()->user(), (int) $chart->lab_id, $chart->id, true),
            'limitHistory' => $this->limitHistory($chart),
            'pointHistory' => $this->pointHistory($chart),
            'proficiency' => $chart->parameter && request()->user()->can('view_proficiency_tests')
                ? app(ProficiencyPerformance::class)->byParameter((int) $chart->lab_id, [$chart->parameter->name])[0] ?? null : null,
            'pointEquipment' => fn () => app(EquipmentLinks::class)->panels(request()->user(), $chart->lab_id, 'control_point', $chart->points->modelKeys()),
            'selectedPoint' => request()->integer('point') ?: null,
            'reviewDecisions' => fn () => app(ManagementReviewDecisions::class)->forSource(request()->user(), $chart->lab_id, 'chart_point', $chart->points->modelKeys()),
            'controlSamples' => $this->controlSamples($chart, $discrepancies['samples']),
            'rules' => ControlChartEvaluation::RULES,
            'minimumPointsForLimits' => ControlChartEvaluation::MINIMUM_POINTS_FOR_LIMITS,
            'recommendedPointsForLimits' => ControlChartEvaluation::RECOMMENDED_POINTS_FOR_LIMITS,
            'permissions' => $this->permissions(),
        ]);
    }

    public function update(ControlChartRequest $request, ControlChart $chart): RedirectResponse
    {
        $this->authorizeAbility('edit');
        $this->assertOwns($chart);
        $data = $request->validated();

        DB::transaction(function () use ($chart, $data, $request): void {
            $this->mutationAccess->operator($request->user()->id, $this->laboratoryAccess->activeLabId(), 'edit_control_charts');
            $chart = $this->labCharts()->lockForUpdate()->findOrFail($chart->id);
            $this->ensureCurrentRevision($chart, $data['revision']);
            unset($data['revision']);

            if (array_key_exists('centre_line', $data) && $data['centre_line'] === null) {
                $data['standard_deviation'] = null;
                $data['limits_basis'] = null;
            }
            $proposed = (clone $chart)->fill($data);
            if ($chart->points->isNotEmpty() && filled($chart->unit) && $proposed->isDirty('unit')) {
                throw ValidationException::withMessages(['unit' => 'Os pontos já têm uma unidade. Para usar outra, crie uma nova carta.']);
            }
            if ($proposed->isDirty(['parameter_id', 'control_product_id']) && $chart->points->contains(fn (ControlChartPoint $point): bool => $point->fromResult())) {
                $field = $proposed->isDirty('parameter_id') ? 'parameter_id' : 'control_product_id';
                throw ValidationException::withMessages([$field => 'Esta carta já recebeu resultados. Para mudar o parâmetro ou o material, crie outra carta.']);
            }
            if ($proposed->centre_line !== null && ! $proposed->isRange() && $proposed->standard_deviation === null) {
                throw ValidationException::withMessages(['standard_deviation' => 'Indique o desvio-padrão ou retire também a linha central.']);
            }
            if ($proposed->isDirty('limits_basis') && $proposed->centre_line !== null && blank($proposed->limits_basis)) {
                throw ValidationException::withMessages(['limits_basis' => 'Indique o fundamento dos limites.']);
            }

            $limitsChanged = $proposed->isDirty(['centre_line', 'standard_deviation']);
            if ($limitsChanged) {
                ControlChartSignals::capture($chart);
            }
            $chart->fill($data);
            if ($limitsChanged) {
                $chart->fill($this->enteredLimits($data, $request));
            }
            $chart->saveOrFail();
            if ($limitsChanged) {
                ControlChartSignals::capture($chart->refresh());
            }
        }, 3);

        $imported = $this->feed->feed($chart->fresh());

        return back()->with('toast', ['title' => 'Carta de controlo actualizada', 'message' => $imported > 0
            ? $imported.' resultados aprovados das amostras de controlo foram trazidos para a carta.'
            : 'As alterações aos limites ficam no histórico da carta.']);
    }

    /**
     * Brings any approved result of the chart's quality control samples that
     * is not yet on it. Approval does this on its own; this repeats it.
     */
    public function feedResults(ControlChart $chart): RedirectResponse
    {
        $this->authorizeAbility('edit');
        $this->assertOwns($chart);
        abort_unless(ControlChartFeed::feedsFromResults($chart), 409, 'A carta não tem parâmetro e material de controlo definidos.');

        $imported = $this->feed->feed($chart);

        return back()->with('toast', ['title' => 'Resultados das amostras de controlo', 'message' => $imported > 0
            ? $imported.' novos pontos a partir de resultados aprovados.'
            : 'Não há resultados aprovados novos para esta carta.']);
    }

    /**
     * Catalogue products marked as control material, for choosing a chart's.
     */
    public function materials(Request $request): JsonResponse
    {
        $this->authorizeAbility('view');
        $search = trim((string) $request->query('q', ''));

        return response()->json(Product::query()
            ->where('is_control_material', true)
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'ilike', "%{$search}%"))
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name']));
    }

    /**
     * Sets the limits from the included points: mean and sample standard
     * deviation (mean chart) or mean range (range chart).
     */
    public function computeLimits(Request $request, ControlChart $chart): RedirectResponse
    {
        $this->authorizeAbility('edit');
        $this->assertOwns($chart);
        $validated = $request->validate([
            'revision' => ['required', 'string', 'size:64'],
            'limits_basis' => ['nullable', 'string', 'max:2000'],
            'last_points' => ['nullable', 'integer', Rule::in([20, 30, 60]), 'prohibits:since'],
            'since' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['limits_basis' => 'fundamento dos limites', 'since' => 'primeiro dia do período']);

        DB::transaction(function () use ($chart, $validated, $request): void {
            $this->mutationAccess->operator($request->user()->id, $this->laboratoryAccess->activeLabId(), 'edit_control_charts');
            $chart = $this->labCharts()->lockForUpdate()->findOrFail($chart->id);
            $this->ensureCurrentRevision($chart, $validated['revision']);
            $chosen = $chart->points->where('excluded', false);
            if ($since = $validated['since'] ?? null) {
                $chosen = $chosen->where('measured_at', '>=', CarbonImmutable::parse($since)->startOfDay());
            }
            if ($last = $validated['last_points'] ?? null) {
                $chosen = $chosen->take(-$last);
            }
            if ($chosen->contains(fn (ControlChartPoint $point): bool => $point->fromResult())
                && array_intersect($chosen->modelKeys(), array_keys($this->feed->discrepancies($chart)['points']))) {
                throw ValidationException::withMessages(['limits' => 'Há pontos cuja origem mudou. Reveja os pontos afectados ou escolha outro período.']);
            }
            $values = $chosen->pluck('value')->all();

            try {
                $computed = ControlChartEvaluation::computeLimits($chart->chart_type, $values);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['limits' => $exception->getMessage()]);
            }

            ControlChartSignals::capture($chart);
            $chart->fill([
                'centre_line' => $computed['centre_line'],
                'standard_deviation' => $computed['standard_deviation'],
                'limits_source' => 'computed',
                'limits_basis' => filled($validated['limits_basis'] ?? null)
                    ? $validated['limits_basis']
                    : sprintf('Calculados a partir de %d pontos incluídos, de %s a %s.', $computed['point_count'],
                        $chosen->first()->measured_at->format('d/m/Y'), $chosen->last()->measured_at->format('d/m/Y')),
                'limits_point_count' => $computed['point_count'],
                'limits_set_at' => now(),
                'limits_set_by_id' => $request->user()->id,
            ])->saveOrFail();
            ControlChartSignals::capture($chart->refresh());
        }, 3);

        return back()->with('toast', ['title' => 'Limites calculados', 'message' => 'A carta foi reavaliada. Os sinais anteriores sem acção continuam em aberto.']);
    }

    public function storePoint(Request $request, ControlChart $chart, RecordControlRun $record): RedirectResponse
    {
        $this->authorizeAbility('edit');
        $this->assertOwns($chart);
        abort_if($chart->status !== 'active', 409, 'Uma carta arquivada não recebe novos pontos.');

        $this->normaliseDecimals($request, ['value', 'replicate_a', 'replicate_b']);
        $validated = $request->validate([
            ...$this->runRules(),
            'value' => [$chart->isRange() ? 'prohibited' : 'required', 'numeric', 'between:-1000000000,1000000000'],
            'replicate_a' => [$chart->isRange() ? 'required' : 'prohibited', 'numeric', 'between:-1000000000,1000000000'],
            'replicate_b' => [$chart->isRange() ? 'required' : 'prohibited', 'numeric', 'between:-1000000000,1000000000'],
        ], [], self::POINT_NAMES);

        $summary = $record->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, [
            ...$validated, 'entries' => [['chart_id' => $chart->id, ...Arr::only($validated, ['value', 'replicate_a', 'replicate_b'])]],
        ]);

        return back()->with('toast', ['title' => 'Ponto registado', 'message' => $this->runFeedback($summary)]);
    }

    /**
     * Records the control values of one analytical run on several charts at
     * once: one date and reference, a value for each chart that was controlled.
     */
    public function storeRun(Request $request, RecordControlRun $record): RedirectResponse
    {
        $this->authorizeAbility('edit');
        if (is_array($request->input('entries'))) {
            $request->merge(['entries' => array_map(function (mixed $entry): mixed {
                if (! is_array($entry)) {
                    return $entry;
                }

                foreach (['value', 'replicate_a', 'replicate_b'] as $field) {
                    $entry[$field] = $this->decimal($entry[$field] ?? null);
                }

                return $entry;
            }, $request->input('entries'))]);
        }

        $validated = $request->validate([
            ...$this->runRules(),
            'entries' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'entries.*' => ['required', 'array:chart_id,value,replicate_a,replicate_b'],
            'entries.*.chart_id' => ['required', 'integer', 'min:1', 'distinct'],
            'entries.*.value' => ['nullable', 'numeric', 'between:-1000000000,1000000000'],
            'entries.*.replicate_a' => ['nullable', 'numeric', 'between:-1000000000,1000000000'],
            'entries.*.replicate_b' => ['nullable', 'numeric', 'between:-1000000000,1000000000'],
        ], ['entries.required' => 'Escreva pelo menos um valor.'], [
            ...self::POINT_NAMES,
            'entries.*.chart_id' => 'carta',
            'entries.*.value' => 'valor',
            'entries.*.replicate_a' => 'primeira réplica',
            'entries.*.replicate_b' => 'segunda réplica',
        ]);

        $summary = $record->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $validated);
        $count = count($validated['entries']);

        return back()->with('toast', [
            'title' => $count === 1 ? 'Valor registado' : $count.' valores registados',
            'message' => $this->runFeedback($summary),
        ]);
    }

    /** @param array{out:list<string>, warnings:list<string>, unevaluated:list<string>} $summary */
    private function runFeedback(array $summary): string
    {
        $feedback = [];
        foreach (['out' => 'Fora de controlo', 'warnings' => 'Aviso', 'unevaluated' => 'Sem limites definidos'] as $key => $label) {
            if ($summary[$key]) {
                $feedback[] = $label.' · '.implode(', ', $summary[$key]).'.';
            }
        }

        return $feedback ? implode(' ', $feedback) : 'Todos os valores registados estão sob controlo.';
    }

    /** @return array<string, list<string>> */
    private function runRules(): array
    {
        return [
            'measured_at' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'run_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @param  list<string>  $fields */
    private function normaliseDecimals(Request $request, array $fields): void
    {
        $request->merge(collect($fields)->filter(fn (string $field): bool => $request->has($field))
            ->mapWithKeys(fn (string $field): array => [$field => $this->decimal($request->input($field))])->all());
    }

    private function decimal(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $number = trim($value);
        if (preg_match('/^[+-]?\d{1,3}(?:[ \x{00a0}\x{202f}]\d{3})+(?:[,.]\d+)?$/u', $number)) {
            $number = preg_replace('/[ \x{00a0}\x{202f}]/u', '', $number);
        }

        return $number === '' ? null : str_replace(',', '.', $number);
    }

    /**
     * Excludes or includes a point, with its reason, and records the action
     * taken on it. The value itself never changes.
     */
    public function updatePoint(Request $request, ControlChart $chart, ControlChartPoint $point, ReviewControlPoint $review): RedirectResponse
    {
        $this->authorizeAbility('edit');
        $this->assertOwns($chart);
        abort_unless((int) $point->control_chart_id === (int) $chart->id, 404);

        $validated = $request->validate([
            'revision' => ['required', 'string', 'size:64'],
            'excluded' => ['required', 'boolean'],
            'value' => ['prohibited'],
            'replicate_a' => ['prohibited'],
            'replicate_b' => ['prohibited'],
            'measured_at' => ['prohibited'],
            'recorded_by_id' => ['prohibited'],
            'corrective_action_by_id' => ['prohibited'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'exclusion_reason' => ['nullable', 'string', 'max:2000', Rule::requiredIf($request->boolean('excluded'))],
            'corrective_action' => ['nullable', 'string', 'max:4000'],
        ], [
            'exclusion_reason.required' => 'Indique porque o ponto é excluído.',
        ], [
            'exclusion_reason' => 'motivo da exclusão',
            'corrective_action' => 'acção tomada',
        ]);

        $review->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $chart->id, $point->id, $validated);

        return back()->with('toast', ['title' => 'Ponto actualizado', 'message' => $validated['excluded'] ? 'O ponto deixou de contar para as regras e para os limites calculados.' : 'O registo do ponto foi actualizado.']);
    }

    public function destroy(Request $request, ControlChart $chart): RedirectResponse
    {
        $this->authorizeAbility('delete');
        $this->assertOwns($chart);
        $revision = $request->validate(['revision' => ['required', 'string', 'size:64']])['revision'];
        DB::transaction(function () use ($chart, $revision): void {
            $this->mutationAccess->operator(auth()->id(), $this->laboratoryAccess->activeLabId(), 'delete_control_charts');
            $current = $this->labCharts()->lockForUpdate()->findOrFail($chart->id);
            $this->ensureCurrentRevision($current, $revision);
            if ($current->points()->whereHas('deviations', fn ($query) => $query->where('lab_id', $current->lab_id)->where('status', '<>', 'closed'))->exists()) {
                throw ValidationException::withMessages(['revision' => 'Encerre as não conformidades associadas antes de eliminar a carta.']);
            }
            if (EquipmentLinks::linkedIds($current->lab_id, 'control_point', $current->points()->pluck('id')->all())) {
                throw ValidationException::withMessages(['revision' => 'A carta tem registos de equipamento associados. Preserve o histórico.']);
            }
            $current->deleteOrFail();
        }, 3);

        return to_route('control-charts.index')->with('toast', ['title' => 'Carta de controlo eliminada', 'message' => $chart->name]);
    }

    public function exportPdf(ControlChart $chart): HttpResponse
    {
        $this->authorizeAbility('view');
        $this->assertOwns($chart);
        $chart->load(['parameter:id,name,code', 'controlProduct:id,name', 'points.recordedBy:id,name', 'points.correctiveActionBy:id,name', 'points.sampleEntry:id,code,lab_id', 'limitsSetBy:id,name', 'lab:id,name']);

        return (new ControlChartDocument($chart, $this->feed->discrepancies($chart)['points']))->download();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(ControlChart $chart, array $signals): array
    {
        $points = collect($signals);
        $included = $points->where('excluded', false);
        $latest = $included->last();

        return [
            'id' => $chart->id,
            'name' => $chart->name,
            'type_label' => ControlChart::TYPES[$chart->chart_type] ?? $chart->chart_type,
            'is_range' => $chart->isRange(),
            'parameter' => $chart->parameter ? trim(($chart->parameter->code ? $chart->parameter->code.' · ' : '').$chart->parameter->name) : null,
            'method' => $chart->method,
            'control_material' => $chart->control_material ?: $chart->controlProduct?->name,
            'control_product' => $chart->controlProduct?->name,
            'unit' => $chart->unit,
            'has_limits' => $chart->limits() !== null,
            'point_count' => $included->count(),
            'last_measured_at' => $latest['measured_at'] ?? null,
            'latest_value' => $latest['value'] ?? null,
            'control_interval_days' => $chart->control_interval_days,
            'control_due_at' => ControlChartSignals::dueAt($chart, $latest['measured_at_iso'] ?? null),
            'state' => $latest['state'] ?? null,
            'state_label' => $latest ? ControlChartEvaluation::STATES[$latest['state']] : null,
            'open_actions' => $points->where('needs_action', true)->count(),
        ];
    }

    /**
     * The latest included points, as the wall draws them and as a new value is
     * judged beside them.
     *
     * @return list<array{id: int, value: float, state: string, measured_at: ?string}>
     */
    private function recentPoints(array $signals): array
    {
        return collect($signals)
            ->where('excluded', false)
            ->slice(-self::RECENT_POINTS)
            ->map(fn (array $point): array => [...Arr::only($point, ['id', 'value', 'state', 'measured_at', 'measured_at_iso', 'measured_at_time']), 'excluded' => false])
            ->values()
            ->all();
    }

    /**
     * Limits typed by a person: who and when, never a point count.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function enteredLimits(array $data, Request $request): array
    {
        $set = filled($data['centre_line'] ?? null);

        return [
            'limits_source' => $set ? 'entered' : null,
            'limits_point_count' => null,
            'limits_set_at' => $set ? now() : null,
            'limits_set_by_id' => $set ? $request->user()->id : null,
        ];
    }

    /**
     * The latest quality control samples of the chart's control material in
     * this laboratory, with how many of their results are on the chart.
     *
     * @param  array<int,list<string>>  $issues
     * @return list<array<string, mixed>>
     */
    private function controlSamples(ControlChart $chart, array $issues): array
    {
        if (! $chart->control_product_id || ! auth()->user()->can('view_samples')) {
            return [];
        }

        $plotted = $chart->points->whereNotNull('sample_entry_id')->countBy('sample_entry_id');

        return VAPSampleEntry::query()
            ->where('lab_id', $chart->lab_id)
            ->whereHas('collectionProduct', fn (Builder $query) => $query->where('product_id', $chart->control_product_id))
            ->latest('received_at')
            ->latest('id')
            ->limit(10)
            ->get(['id', 'code', 'status', 'received_at'])
            ->map(fn (VAPSampleEntry $entry): array => [
                'id' => $entry->id,
                'code' => $entry->code,
                'received_at' => $entry->received_at?->format('d/m/Y'),
                'points' => (int) ($plotted[$entry->id] ?? 0),
                'issues' => $issues[$entry->id] ?? [],
                'url' => route('vap_samples.show', $entry->id),
            ])
            ->all();
    }

    /** @return array<int,list<array<string,mixed>>> */
    private function pointHistory(ControlChart $chart): array
    {
        return Activity::query()->where('log_name', 'control_charts')->where('event', 'point_reviewed')
            ->where('subject_type', (new ControlChartPoint)->getMorphClass())
            ->whereIn('subject_id', $chart->points()->reorder()->select('id'))
            ->with('causer:id,name')->latest('id')->get()->groupBy('subject_id')
            ->map(fn ($events): array => $events->map(fn (Activity $event): array => [
                'id' => $event->id, 'by' => $event->causer?->name, 'at' => $event->created_at?->format('d/m/Y H:i'),
                'reason' => data_get($event->properties, 'reason'),
                'source_issue' => data_get($event->properties, 'source_issue'),
                'before' => data_get($event->properties, 'before'),
                'after' => data_get($event->properties, 'after'),
            ])->all())->all();
    }

    /**
     * Every change to the chart's limits, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function limitHistory(ControlChart $chart): array
    {
        $fields = ['centre_line', 'standard_deviation', 'limits_basis', 'limits_source', 'limits_point_count', 'limits_set_at'];
        $activities = Activity::query()
            ->where('subject_type', $chart->getMorphClass())
            ->where('subject_id', $chart->id)
            ->whereIn('event', ['created', 'updated'])
            ->where(function (Builder $query) use ($fields): void {
                foreach ($fields as $field) {
                    $query->orWhereJsonContainsKey('attribute_changes->attributes->'.$field);
                }
            })
            ->with('causer:id,name')->orderBy('id')->get();

        // Spatie records changed attributes only. Carry the remaining fields forward for each revision.
        $snapshot = [];
        $history = [];
        foreach ($activities as $activity) {
            $changes = (array) $activity->attribute_changes?->get('attributes', []);
            $snapshot = array_replace($snapshot, Arr::only($changes, $fields));
            if ($activity->event === 'created' && ! isset($snapshot['centre_line'])) {
                continue;
            }

            $history[] = [
                'id' => $activity->id,
                'at' => $activity->created_at?->format('d/m/Y H:i'),
                'by' => $activity->causer?->name,
                'centre_line' => $snapshot['centre_line'] ?? null,
                'standard_deviation' => $snapshot['standard_deviation'] ?? null,
                'source' => ControlChart::LIMIT_SOURCES[$snapshot['limits_source'] ?? ''] ?? null,
                'basis' => $snapshot['limits_basis'] ?? null,
                'count' => $snapshot['limits_point_count'] ?? null,
            ];
        }

        return array_reverse($history);
    }

    /** @return Builder<ControlChart> */
    private function labCharts(): Builder
    {
        return ControlChart::query()->where('lab_id', $this->laboratoryAccess->activeLabId());
    }

    private function ensureCurrentRevision(ControlChart $chart, string $revision): void
    {
        if (! hash_equals(ControlChartSignals::limitsRevision($chart), $revision)) {
            throw ValidationException::withMessages([
                'revision' => 'A carta ou os pontos mudaram. Reveja os dados actuais antes de confirmar.',
            ]);
        }
    }

    private function assertOwns(ControlChart $chart): void
    {
        abort_unless((int) $chart->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }

    private function authorizeAbility(string $ability): void
    {
        $user = auth()->user();
        abort_if($ability !== 'view' && session()->has('impersonate'), 403);
        abort_unless($user->hasRole('admin') || $user->can($ability.'_'.ControlChart::MENU_NAME), 403);
    }

    /**
     * @return array{add: bool, edit: bool, delete: bool, samples:bool, report:bool}
     */
    private function permissions(): array
    {
        $user = auth()->user();
        $can = fn (string $ability): bool => ! session()->has('impersonate') && ($user->hasRole('admin') || $user->can($ability.'_'.ControlChart::MENU_NAME));

        return ['add' => $can('add'), 'edit' => $can('edit'), 'delete' => $can('delete'), 'samples' => $user->can('view_samples'),
            'report' => ! session()->has('impersonate') && $user->can('view_occurrences') && $user->can('add_occurrences')];
    }

    /**
     * @param  array<string, string>  $labels
     * @return list<array{value: string, label: string}>
     */
    private function options(array $labels): array
    {
        return collect($labels)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values()->all();
    }
}
