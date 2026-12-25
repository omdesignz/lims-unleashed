<?php

namespace App\Http\Controllers;

use App\Exports\ProficiencyTestResultsTemplateExport;
use App\Http\Requests\ProficiencyTestRequest;
use App\Http\Resources\ProficiencyTestResource;
use App\Models\ISOActivityLog;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\EnvironmentalControl;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ProficiencyControl;
use App\Services\ProficiencyCoverage;
use App\Services\ProficiencyFollowUp;
use App\Services\ProficiencySamples;
use App\Services\ProficiencyStages;
use App\Services\ProficiencyWorkspace;
use App\Services\SampleLaboratoryAccess;
use App\Support\ProficiencyPerformance;
use App\Support\ProficiencyTestNotifier;
use App\Support\RelatedNonConformities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProficiencyTestController extends Controller
{
    public function __construct(
        private readonly ProficiencyTestNotifier $notifier,
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly ProficiencyPerformance $performance,
        private readonly ProficiencyCoverage $coverage,
        private readonly ProficiencyStages $stages,
    ) {}

    private function can(string $permission): bool
    {
        return auth()->user()->hasRole('admin') || auth()->user()->can($permission);
    }

    /** @param array<string, mixed>|null $editor */
    public function index(?array $editor = null): Response
    {
        abort_unless($this->can('view_proficiency_tests'), 403);
        $filters = request()->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string'],
            'scheme_type' => ['nullable', 'string'],
            'filter' => ['nullable', 'in:trashed'],
            'view' => ['nullable', 'in:plan'],
        ]);
        $lab = $this->laboratoryAccess->activeLabId();

        $rounds = $this->labTests();
        if (($filters['filter'] ?? null) === 'trashed') {
            $rounds->onlyTrashed();
        }
        if (filled($filters['search'] ?? null)) {
            $term = '%'.$filters['search'].'%';
            $rounds->where(fn (Builder $query) => $query->whereLike('name', $term)
                ->orWhereLike('provider_name', $term)->orWhereLike('round_reference', $term));
        }
        foreach (['status', 'scheme_type'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $rounds->where($field, $filters[$field]);
            }
        }

        $totals = (clone $rounds)->toBase()
            ->select('status', 'outcome', 'role', 'scheme_type')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('status', 'outcome', 'role', 'scheme_type')->get();

        $labels = [
            'status' => ProficiencyTest::STAGES,
            'outcome' => ['pending' => 'Pendente', 'satisfactory' => 'Satisfatório', 'questionable' => 'Questionável', 'unsatisfactory' => 'Insatisfatório'],
            'role' => ['participant' => 'Participante', 'organizer' => 'Organizador'],
        ];
        $charts = [];
        foreach ($labels as $field => $options) {
            $charts[$field] = [
                'labels' => array_values($options),
                'series' => array_map(fn (string $value): int => $totals->where($field, $value)->sum('aggregate'), array_keys($options)),
            ];
        }

        return Inertia::render('ProficiencyTest/Index', [
            'record' => ProficiencyTestResource::collection(
                (clone $rounds)->latest()->orderByDesc('id')->paginate(10, total: $totals->sum('aggregate'))->withQueryString()
            ),
            'board' => $this->performance->board($rounds),
            'performance' => $this->performance->byParameter($lab),
            'plan' => ($board = $this->coverage->board($lab))['entries'],
            'planSuggestions' => $this->planSuggestions($board),
            'team' => $this->can('edit_proficiency_tests') || $this->can('add_proficiency_tests') ? $this->team($lab) : [],
            'contextLabId' => $lab,
            'laboratory' => VAPLab::whereKey($lab)->value('name'),
            'editor' => $editor,
            'query' => $filters + ['filter' => null],
            'statusOptions' => array_keys($labels['status']),
            'schemeOptions' => ['proficiency', 'interlaboratory'],
            'roleOptions' => array_keys($labels['role']),
            'charts' => $charts,
            'summary' => [
                'closed' => $totals->where('status', 'closed')->sum('aggregate'),
                'attention' => (clone $rounds)->with('findings.nonConformity')->get()->filter($this->needsAttention(...))->count(),
                'interlaboratory' => $totals->where('scheme_type', 'interlaboratory')->sum('aggregate'),
            ],
            'permissions' => [
                'add' => $this->can('add_proficiency_tests'),
                'edit' => $this->can('edit_proficiency_tests'),
                'plan' => auth()->user()->can('edit_proficiency_tests') && ! request()->session()->has('impersonate'),
                'delete' => $this->can('delete_proficiency_tests'),
                'restore' => $this->can('restore_proficiency_tests'),
            ],
        ]);
    }

    /** A round asks for attention over its deadline or over a result still being followed up. */
    private function needsAttention(ProficiencyTest $round): bool
    {
        return in_array($round->deadlineState(), ['overdue', 'due_soon'], true) || ProficiencyFollowUp::isPending($round);
    }

    /** @return list<array{id: int, name: string}> */
    private function team(int $lab): array
    {
        return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($lab)->orderBy('name')->get(['users.id', 'users.name'])
            ->map(fn (User $member): array => $member->only(['id', 'name']))->all();
    }

    /**
     * Parameters the laboratory already takes to rounds or keeps under control, and that the plan does not mention.
     *
     * @param  array{entries: list<array<string, mixed>>, suggestions: list<array{name: string, unit: ?string, rounds: int}>}  $board
     * @return list<array{name: string, unit: ?string, rounds: int}>
     */
    private function planSuggestions(array $board): array
    {
        $known = collect([...array_column($board['entries'], 'parameter'), ...array_column($board['suggestions'], 'name')])->map(ProficiencyPerformance::nameKey(...));
        $controlled = $this->can('view_control_charts') ? app(ProficiencyControl::class)->parameters($this->laboratoryAccess->activeLabId()) : [];

        return [...$board['suggestions'], ...collect($controlled)->reject(fn (array $row): bool => $known->contains(ProficiencyPerformance::nameKey($row['name'])))
            ->map(fn (array $row): array => [...$row, 'rounds' => 0])->values()->all()];
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): Response
    {
        abort_if(! $this->can('add_proficiency_tests'), 403, '');

        return $this->index(['id' => null]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ProficiencyTestRequest $request): RedirectResponse
    {
        $test = $this->save($request, null, 'created');
        $this->notifier->notifyCreated($test);

        return to_route('proficiency_tests.show', $test)->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_created'),
            ],
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(ProficiencyTest $test, RelatedNonConformities $related, ProficiencyWorkspace $workspace, ProficiencySamples $samples): Response
    {
        abort_if(! $this->can('view_proficiency_tests'), 403, '');
        $this->assertOwnsTest($test);
        $viewer = request()->user();
        $followUp = $workspace->detail($viewer, $test);
        $linked = array_filter(array_column(array_column($followUp['rows'], 'case'), 'number'));

        return Inertia::render('ProficiencyTest/Show', [
            'test' => ProficiencyTestResource::make($test)->resolve(),
            'charts' => $this->testCharts($test),
            'trend' => $this->performance->byParameter($test->lab_id, array_column($test->ownResults(), 'name')),
            'laboratory' => $test->lab?->name,
            'history' => $test->recentHistory(),
            'nonConformities' => collect($this->can('view_occurrences') ? $related->mentioning($test->lab_id, $test->round_reference) : [])->reject(fn (array $record): bool => in_array($record['nc_number'], $linked, true))->values(),
            'followUp' => $followUp,
            'sample' => $samples->card($viewer, $test),
            'milestones' => ProficiencyWorkspace::milestones($test),
            'conditions' => ProficiencyStages::CONDITIONS,
            'canEdit' => $this->can('edit_proficiency_tests'),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(ProficiencyTest $test): Response
    {
        abort_if(! $this->can('edit_proficiency_tests'), 403, '');
        $this->assertOwnsTest($test);

        return $this->index(ProficiencyTestResource::make($test)->resolve());
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(ProficiencyTestRequest $request, ProficiencyTest $test): RedirectResponse
    {
        $before = $test->only(['status', 'outcome']);
        $test = $this->save($request, $test, 'updated');
        $this->notifier->notifyUpdated($test, $before);

        return back()->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans('gestlab.toasts.record_successfully_updated'),
        ]);
    }

    public function updateResults(ProficiencyTestRequest $request, ProficiencyTest $test): RedirectResponse
    {
        $test = $this->save($request, $test, 'results');
        $this->notifier->notifyResultsUpdated($test);

        return redirect()->route('proficiency_tests.show', $test)->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => 'Resultados do ensaio de proficiência actualizados.',
        ]);
    }

    /** Moves the round to the stage asked for. */
    public function advance(Request $request, ProficiencyTest $test): RedirectResponse
    {
        abort_unless($this->can('edit_proficiency_tests'), 403);
        $this->assertOwnsTest($test);
        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(ProficiencyTest::STAGES))],
            'revision' => ['required', 'string', 'size:64'],
            'on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
            'condition' => ['nullable', Rule::in(array_keys(ProficiencyStages::CONDITIONS))],
            'reason' => ['nullable', 'string', 'min:3', 'max:2000'],
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ], ['on.before_or_equal' => 'A data não pode estar no futuro.', 'attachment_files.*.max' => 'Cada ficheiro pode ter até 10 MB.'],
            ['status' => 'etapa', 'revision' => 'versão da ronda', 'on' => 'data', 'note' => 'nota', 'condition' => 'estado da amostra', 'reason' => 'motivo']);
        $before = $test->only(['status', 'outcome']);

        $test = $this->change($request->user()->id, $test, $validated['revision'], 'edit_proficiency_tests', 'advanced', function (ProficiencyTest $round) use ($validated): void {
            if ($round->status === $validated['status']) {
                throw ValidationException::withMessages(['status' => 'A ronda já está nesta etapa.']);
            }
            $round->status = $validated['status'];
        }, $validated);
        $this->notifier->notifyUpdated($test, $before);

        return back()->with('toast', ['title' => ProficiencyTest::STAGES[$test->status], 'message' => "A ronda {$test->round_reference} mudou de etapa."]);
    }

    public function downloadResultsTemplate(ProficiencyTest $test): BinaryFileResponse
    {
        abort_if(! $this->can('view_proficiency_tests'), 403, '');
        $this->assertOwnsTest($test);

        $fileName = str($test->round_reference ?: $test->name)
            ->slug()
            ->append('-proficiency-results.xlsx')
            ->toString();

        return Excel::download(new ProficiencyTestResultsTemplateExport($test), $fileName);
    }

    public function importResults(ProficiencyTestRequest $request, ProficiencyTest $test): RedirectResponse
    {
        $test = $this->save($request, $test, 'imported');
        $this->notifier->notifyResultsUpdated($test);

        return redirect()->route('proficiency_tests.show', $test)->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => 'Resultados importados para a ronda de proficiência.',
        ]);
    }

    private function save(ProficiencyTestRequest $request, ?ProficiencyTest $test, string $event): ProficiencyTest
    {
        $permission = $test ? 'edit_proficiency_tests' : 'add_proficiency_tests';

        return $this->change($request->user()->id, $test, $request->validated('revision'), $permission, $event,
            fn (ProficiencyTest $record) => $record->fill($request->safe()->except(['lab_id', 'revision'])));
    }

    /** Ties the round to the sample the laboratory received, or lets it go. */
    public function sample(Request $request, ProficiencyTest $test, ProficiencySamples $samples): RedirectResponse
    {
        abort_unless($this->can('edit_proficiency_tests') && $this->can('view_samples') && ! $request->session()->has('impersonate'), 403);
        $this->assertOwnsTest($test);
        $validated = $request->validate(['revision' => ['required', 'string', 'size:64'], 'sample_entry_id' => ['present', 'nullable', 'integer', 'min:1']],
            [], ['revision' => 'versão da ronda', 'sample_entry_id' => 'amostra']);
        $this->change($request->user()->id, $test, $validated['revision'], 'edit_proficiency_tests', 'sample',
            fn (ProficiencyTest $round) => $samples->attach($round, $validated['sample_entry_id']));

        return back()->with('success', $validated['sample_entry_id'] ? 'Amostra associada à ronda.' : 'A ronda deixou de ter amostra associada.');
    }

    /** Takes the approved results of the sample as the ones to hand in. */
    public function sampleResults(Request $request, ProficiencyTest $test, ProficiencySamples $samples): RedirectResponse
    {
        abort_unless($this->can('edit_proficiency_tests') && $this->can('view_samples') && $this->can('view_results') && ! $request->session()->has('impersonate'), 403);
        $this->assertOwnsTest($test);
        $validated = $request->validate(['revision' => ['required', 'string', 'size:64']], [], ['revision' => 'versão da ronda']);
        $count = 0;
        $this->change($request->user()->id, $test, $validated['revision'], 'edit_proficiency_tests', 'sample_results', function (ProficiencyTest $round) use ($samples, &$count): void {
            $count = $samples->fill($round);
        });

        return back()->with('success', $count === 1 ? '1 resultado aprovado passou para a ronda.' : "{$count} resultados aprovados passaram para a ronda.");
    }

    /**
     * @param  callable(ProficiencyTest): mixed  $apply
     * @param  array<string, mixed>  $context  what goes with a change of stage
     */
    private function change(int $userId, ?ProficiencyTest $test, ?string $revision, string $permission, string $event, callable $apply, array $context = []): ProficiencyTest
    {
        $labId = $this->laboratoryAccess->activeLabId();

        return DB::transaction(function () use ($userId, $test, $revision, $labId, $permission, $event, $apply, $context): ProficiencyTest {
            $actor = $this->access->operator($userId, $labId, $permission);
            $record = $test ? $this->labTests()->lockForUpdate()->findOrFail($test->id) : new ProficiencyTest(['lab_id' => $labId]);
            if ($test && ($revision ?? $test->revision()) !== $record->revision()) {
                throw ValidationException::withMessages(['revision' => 'A ronda foi alterada entretanto. Reabra a versão actual antes de continuar.']);
            }

            $before = $record->getRawOriginal();
            $from = $test ? $record->status : null;
            $reported = ProficiencyStages::reported($record);
            $apply($record);
            if ($event !== 'advanced' && $from !== null) {
                ProficiencyStages::protect($record, $from, $reported);
            }
            if ($record->owner_id && $record->isDirty('owner_id')) {
                app(EnvironmentalControl::class)->owner($labId, $record->owner_id);
            }
            $record->fillScores();
            $record->performance_summary = $record->calculatePerformanceSummary();
            if ($from !== null && ($issue = ProficiencyStages::issue($record, $from, $context['reason'] ?? null)) !== null) {
                throw ValidationException::withMessages($event === 'advanced' || ! isset($issue['reason']) ? $issue
                    : ['status' => 'Para voltar atrás, mude a etapa na página da ronda e diga o motivo.']);
            }
            if ($record->status !== $from) {
                $this->stages->record($record, $actor, $from, $context);
            }
            abort_unless($record->save(), 409);
            $record->refresh();
            $description = match ($event) {
                'created' => 'Registou uma ronda de proficiência.',
                'updated' => 'Actualizou a ronda de proficiência.',
                'results' => 'Actualizou os resultados da ronda de proficiência.',
                'imported' => 'Importou os resultados da ronda de proficiência.',
                'sample' => $record->sample_entry_id ? 'Associou a amostra à ronda de proficiência.' : 'Retirou a amostra da ronda de proficiência.',
                'sample_results' => 'Passou os resultados aprovados da amostra para a ronda de proficiência.',
                'advanced' => 'Passou a ronda de proficiência a «'.ProficiencyTest::STAGES[$record->status].'».',
            };
            ISOActivityLog::recordQualityChange($record, $actor, $event, $description, $before, $context['reason'] ?? null);
            $this->access->operator($userId, $labId, $permission);
            if ((int) $record->lab_id !== $labId || $this->labTests()->find($record->id)?->revision() !== $record->revision()) {
                throw ValidationException::withMessages(['history' => 'Não foi possível confirmar a versão guardada da ronda.']);
            }

            return $record;
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request): RedirectResponse
    {
        abort_if(! $this->can('delete_proficiency_tests'), 403, '');
        $this->mutateRecords($request, restore: false);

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
    public function restore(Request $request): RedirectResponse
    {
        abort_if(! $this->can('restore_proficiency_tests'), 403, '');
        $this->mutateRecords($request, restore: true);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    /** @return Builder<ProficiencyTest> */
    private function labTests(): Builder
    {
        return ProficiencyTest::query()->where('lab_id', $this->laboratoryAccess->activeLabId());
    }

    private function assertOwnsTest(ProficiencyTest $test): void
    {
        abort_unless((int) $test->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }

    private function mutateRecords(Request $request, bool $restore): void
    {
        $validated = $request->validate([
            'recordIds' => ['required', 'array', 'min:1', 'max:100'],
            'recordIds.*' => ['required', 'integer', 'distinct'],
        ]);

        DB::transaction(function () use ($validated, $restore, $request): void {
            $permission = $restore ? 'restore_proficiency_tests' : 'delete_proficiency_tests';
            $actor = $this->access->operator($request->user()->id, $this->laboratoryAccess->activeLabId(), $permission);
            $records = $this->labTests()
                ->withTrashed()
                ->whereKey($validated['recordIds'])
                ->orderBy('id')->lockForUpdate()
                ->get();

            abort_unless($records->count() === count($validated['recordIds']), 404);

            foreach ($records as $record) {
                if ($restore !== $record->trashed()) {
                    continue;
                }
                if (! $restore && $record->findings()->with('nonConformity')->get()->contains(fn (ProficiencyFinding $finding): bool => ! $finding->isSettled())) {
                    throw ValidationException::withMessages(['recordIds' => "A ronda {$record->round_reference} tem seguimento por concluir."]);
                }
                $before = $record->getRawOriginal();
                abort_unless($restore ? $record->restore() : $record->delete(), 409);
                $record->refresh();
                ISOActivityLog::recordQualityChange($record, $actor, $restore ? 'restored' : 'archived',
                    ($restore ? 'Reactivou' : 'Arquivou').' a ronda de proficiência.', $before);
            }
        });
    }

    private function testCharts(ProficiencyTest $test): array
    {
        $participantResults = collect($test->participant_results ?? []);
        $flatResults = $participantResults
            ->flatMap(fn (array $participant) => collect($participant['results'] ?? [])->map(fn (array $result) => [
                ...$result,
                'participant' => $participant['code'] ?? $participant['name'] ?? 'Lab',
            ]))
            ->values();

        $zScoreResults = $flatResults
            ->filter(fn (array $result) => is_numeric($result['z_score'] ?? null))
            ->values();

        return [
            'z_scores' => [
                'categories' => $zScoreResults->map(fn (array $result) => ($result['participant'] ?? 'Lab').' - '.($result['parameter_code'] ?? $result['parameter'] ?? 'Parâmetro'))->all(),
                'series' => [
                    [
                        'name' => 'z-score',
                        'data' => $zScoreResults->map(fn (array $result) => round((float) $result['z_score'], 2))->all(),
                    ],
                ],
            ],
            'performance' => [
                'labels' => ['Satisfatório', 'Questionável', 'Insatisfatório'],
                'series' => [
                    (int) ($test->performance_summary['satisfactory'] ?? 0),
                    (int) ($test->performance_summary['questionable'] ?? 0),
                    (int) ($test->performance_summary['unsatisfactory'] ?? 0),
                ],
            ],
            'participant_status' => [
                'labels' => ['Pendente', 'Inscrito', 'Submetido', 'Revisto', 'Requer acção'],
                'series' => collect(['pending', 'enrolled', 'submitted', 'reviewed', 'requires_action'])
                    ->map(fn (string $key) => (int) ($test->participantStatusCounts()[$key] ?? 0))
                    ->values()
                    ->all(),
            ],
        ];
    }
}
