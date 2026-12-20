<?php

namespace App\Http\Controllers;

use App\Http\Requests\QualityObjectiveRequest;
use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\QualityIndicators;
use App\Support\QualityRecords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class QualityObjectiveController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
        private readonly QualityIndicators $indicators,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(QualityObjective::READ), 403);
        $labId = $this->access->activeLabId();
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/Objectives', [
            'canManage' => $canManage, 'labId' => $labId, 'today' => today()->toDateString(),
            'objectives' => QualityObjective::query()->where('lab_id', $labId)->with(['owner:id,name', 'measurements'])->orderBy('status')->orderBy('title')->orderBy('id')->get()
                ->map(fn (QualityObjective $objective): array => [...$this->card($objective), 'track' => $objective->track($this->indicators, 12)]),
            'indicators' => $this->catalogue(),
            ...($canManage ? ['people' => $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name'])] : []),
        ]);
    }

    public function show(Request $request, int $objective): Response
    {
        abort_unless($request->user()->canAny(QualityObjective::READ), 403);
        $objective = QualityObjective::query()->where('lab_id', $this->access->activeLabId())->with(['owner:id,name', 'measurements'])->findOrFail($objective);
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/Objective', [
            'canManage' => $canManage,
            'objective' => [...$this->card($objective), ...$objective->only(['lab_id', 'plan', 'conclusion']), 'revision' => $objective->revision()],
            'track' => $objective->track($this->indicators, 36),
            'indicators' => $this->catalogue(),
            'history' => $objective->recentHistory(),
            ...($canManage ? ['people' => $this->ownership->eligibleUsers($objective->lab_id)->orderBy('name')->get(['id', 'name'])] : []),
        ]);
    }

    public function store(QualityObjectiveRequest $request): RedirectResponse
    {
        $objective = $this->records->create($request, QualityObjective::class, [...$this->settled($request->values()), 'created_by_id' => $request->user()->id], 'Definiu o objectivo');

        return to_route('quality-objectives.show', $objective)->with('success', 'Objectivo definido.');
    }

    public function update(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        $this->records->change($request, QualityObjective::class, $objective, 'updated', 'Alterou o objectivo', function (QualityObjective $objective) use ($request): void {
            $values = $this->settled($request->values());
            // The periods already measured would stop meaning what they meant.
            if ($objective->measurements()->exists() && ($values['frequency'] !== $objective->frequency || $values['source'] !== $objective->source)) {
                throw ValidationException::withMessages(['frequency' => 'Já há períodos registados. Encerre este objectivo e abra outro para medir de outra forma.']);
            }
            $objective->fill($values);
        });

        return back()->with('success', 'Objectivo guardado.');
    }

    /** Records one period, or explains it when the figure comes from the laboratory's own records. */
    public function measure(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        DB::transaction(function () use ($request, $objective): void {
            $objective = QualityObjective::query()->where('lab_id', $this->access->activeLabId())->with('measurements')->lockForUpdate()->findOrFail($objective);
            if ($request->validated('revision') !== $objective->revision()) {
                throw ValidationException::withMessages(['revision' => 'O objectivo mudou entretanto. Reabra a versão actual antes de continuar.']);
            }
            $start = $request->validated('period_start');
            if (! collect($objective->periods(1000))->contains(fn (array $period): bool => $period['start']->toDateString() === $start)) {
                throw ValidationException::withMessages(['period_start' => 'Escolha um período deste objectivo.']);
            }
            $manual = $objective->source === QualityObjective::MANUAL;
            $values = ['value' => $manual ? $request->validated('value') : null, 'note' => $request->validated('note'), 'recorded_by_id' => $request->user()->id];
            if ($values['value'] === null && blank($values['note'])) {
                throw ValidationException::withMessages($manual ? ['value' => 'Indique o valor do período.'] : ['note' => 'Escreva o que explica o período.']);
            }
            $entry = $objective->measurements->first(fn (QualityObjectiveMeasurement $entry): bool => $entry->period_start->toDateString() === $start);
            if ($entry === null) {
                $this->records->create($request, QualityObjectiveMeasurement::class, [...$values, 'objective_id' => $objective->id, 'period_start' => $start], 'Registou um período do objectivo');
            } else {
                $this->records->amend($request, $entry, 'updated', 'Corrigiu um período do objectivo', fn (QualityObjectiveMeasurement $entry) => $entry->fill($values));
            }
        });

        return back()->with('success', 'Período guardado.');
    }

    public function close(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        $this->records->change($request, QualityObjective::class, $objective, 'closed', 'Encerrou o objectivo', function (QualityObjective $objective) use ($request): void {
            $objective->fill(['status' => 'closed', 'conclusion' => $request->validated('conclusion'), 'ends_on' => $objective->ends_on?->isBefore(today()) ? $objective->ends_on : today()]);
        });

        return back()->with('success', 'Objectivo encerrado.');
    }

    public function destroy(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        $this->records->archive($request, QualityObjective::class, $objective, 'Arquivou o objectivo');

        return to_route('quality-objectives.index')->with('success', 'Objectivo arquivado.');
    }

    /**
     * An indicator brings its own unit.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function settled(array $values): array
    {
        return $values['source'] === QualityObjective::MANUAL ? $values : [...$values, 'unit' => QualityIndicators::CATALOGUE[$values['source']][1] ?: null];
    }

    /** @return array<string, mixed> */
    private function card(QualityObjective $objective): array
    {
        return [
            ...$objective->only(['id', 'title', 'source', 'unit', 'direction', 'target', 'frequency', 'owner_id', 'status']), 'owner' => $objective->owner?->name,
            'starts_on' => $objective->starts_on->toDateString(), 'ends_on' => $objective->ends_on?->toDateString(),
        ];
    }

    /** @return list<array{key: string, label: string, unit: string, direction: string, detail: string}> */
    private function catalogue(): array
    {
        return array_map(fn (string $key, array $row): array => ['key' => $key, 'label' => $row[0], 'unit' => $row[1], 'direction' => $row[2], 'detail' => $row[3]],
            array_keys(QualityIndicators::CATALOGUE), QualityIndicators::CATALOGUE);
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can(QualityObjective::MANAGE) && ! $request->session()->has('impersonate');
    }
}
