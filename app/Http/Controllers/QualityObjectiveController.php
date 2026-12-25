<?php

namespace App\Http\Controllers;

use App\Actions\RecordObjectiveProgress;
use App\Http\Requests\ObjectiveFollowUpRequest;
use App\Http\Requests\QualityObjectiveRequest;
use App\Http\Requests\QualityRecordRequest;
use App\Models\QualityObjective;
use App\Services\ImprovementRegister;
use App\Services\ManagementReviewDecisions;
use App\Services\NonConformityEvidence;
use App\Services\ObjectiveConnections;
use App\Services\ObjectiveRegister;
use App\Services\RiskConnections;
use App\Services\RiskRegister;
use App\Services\SampleLaboratoryAccess;
use App\Services\SatisfactionRegister;
use App\Support\PdfResponse;
use App\Support\QualityIndicators;
use App\Support\QualityObjectiveNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class QualityObjectiveController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly ObjectiveRegister $register,
        private readonly RecordObjectiveProgress $progress,
        private readonly QualityObjectiveNotifier $notifier,
        private readonly RiskRegister $risks,
        private readonly ManagementReviewDecisions $decisions,
    ) {}

    public function index(Request $request): Response
    {
        $reader = $request->user();
        abort_unless($reader->canAny(QualityObjective::READ), 403);
        $lab = $this->access->activeLabId();
        $manage = $this->canManage($request);
        $filters = $request->validate(['queue' => ['nullable', Rule::in(ObjectiveRegister::QUEUES)], 'q' => ['nullable', 'string', 'max:150']]);
        $rows = $this->register->rows($reader, $lab);
        $canWork = ! $request->session()->has('impersonate');
        $visible = $this->register->filter($rows, $filters['queue'] ?? 'all', $filters['q'] ?? null);
        $active = $rows->where('status', 'active');

        return Inertia::render('QMS/Objectives', [
            'canManage' => $manage, 'labId' => $lab, 'today' => today()->toDateString(),
            'objectives' => $visible->map(function (array $row) use ($canWork): array {
                if (! $canWork) {
                    $row['next_reading'] = null;
                }
                $row['track'] = array_slice($row['track'], -12);

                return $row;
            })->values(),
            'filters' => $filters,
            'counts' => collect(ObjectiveRegister::QUEUES)->mapWithKeys(fn (string $key): array => [$key => $this->register->filter($rows, $key)->count()]),
            'summary' => [
                'active' => $active->count(), 'measured' => $active->whereNotNull('last')->count(),
                'met' => $active->where('last.met', true)->count(), 'missing' => $rows->sum('missing'),
                'pending' => $rows->sum('pending'), 'verify' => $rows->sum('verify'),
                'in_use' => $active->pluck('source')->unique()->values(),
            ],
            'startWith' => $manage && in_array($request->query('indicator'), SatisfactionRegister::INDICATORS, true) ? $request->query('indicator') : null,
            'indicators' => $this->catalogue(),
            ...($manage ? ['people' => fn () => $this->register->people($lab)->values()] : []),
        ]);
    }

    public function show(Request $request, int $objective): Response
    {
        $reader = $request->user();
        abort_unless($reader->canAny(QualityObjective::READ), 403);
        $lab = $this->access->activeLabId();
        $item = $this->register->query($lab)->findOrFail($objective);
        $row = $this->register->one($reader, $item);
        $row['can_view_ratings'] = $reader->can('view_ratings') && in_array($item->source, SatisfactionRegister::INDICATORS, true);
        $row['can_view_deadlines'] = QualityIndicators::canViewDeadlines($reader, $item->source);
        $manage = $this->canManage($request);

        return Inertia::render('QMS/Objective', [
            'canManage' => $manage, 'canWork' => ! $request->session()->has('impersonate'),
            'canLink' => $manage && $reader->can('view_occurrences'),
            'canOpenCase' => $manage && $reader->can('view_occurrences') && $reader->can('add_occurrences'),
            'objective' => Arr::except($row, ['track', 'next_reading']), 'track' => $row['track'],
            'period' => $request->query('period') && is_string($request->query('period')) ? $request->query('period') : null,
            'today' => today()->toDateString(), 'indicators' => $this->catalogue(), 'history' => fn () => $item->recentHistory(),
            'linkedImprovements' => fn () => app(ImprovementRegister::class)->related($reader, $lab, 'quality_objective', [$item->id]),
            'linkedRisks' => fn () => $this->risks->related($reader, $lab, 'quality_objective', [$item->id]),
            'reviewDecisions' => fn () => $this->decisions->forSource($reader, $lab, 'quality_objective', [$item->id], includeProposals: true),
            ...($manage ? [
                'people' => fn () => $this->register->people($lab)->values(),
                'sourceChoices' => Inertia::optional(function () use ($request, $reader, $lab): array {
                    $params = $request->validate(['origin' => ['required', Rule::in(ObjectiveConnections::TYPES)], 'term' => ['nullable', 'string', 'max:150']]);

                    return app(RiskConnections::class)->search($reader, $lab, $params['origin'], $params['term'] ?? null);
                }),
            ] : []),
        ]);
    }

    public function deadlines(Request $request, QualityIndicators $indicators, int $objective, string $start): JsonResponse
    {
        $reader = $request->user();
        abort_unless($reader->canAny(QualityObjective::READ), 403);
        $lab = $this->access->activeLabId();
        $item = QualityObjective::query()->where('lab_id', $lab)->findOrFail($objective);
        $period = collect($item->periods())->first(fn (array $period): bool => $period['start']->toDateString() === $start);
        abort_unless($period, 404);

        return response()->json($indicators->deadlines($reader, $item->source, $lab, $period))->header('Cache-Control', 'private, no-store');
    }

    public function store(QualityObjectiveRequest $request): RedirectResponse
    {
        $objective = $this->progress->create($request);
        rescue(fn () => $this->notifier->send($objective, 'created'));

        return to_route('quality-objectives.show', $objective)->with('success', 'Objectivo definido.');
    }

    public function update(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        return $this->change($request, $objective, 'updated', 'Objectivo guardado.');
    }

    public function measure(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        return $this->change($request, $objective, 'measure', 'Período guardado.');
    }

    public function followUp(ObjectiveFollowUpRequest $request, int $objective): RedirectResponse
    {
        return $this->change($request, $objective, $request->validated('operation'), 'Seguimento do desvio actualizado.');
    }

    public function close(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        return $this->change($request, $objective, 'close', 'Objectivo encerrado.');
    }

    public function reopen(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        return $this->change($request, $objective, 'reopen', 'Objectivo reaberto.');
    }

    private function change(QualityRecordRequest $request, int $objective, string $operation, string $success): RedirectResponse
    {
        $record = $this->progress->execute($request, $objective, $operation);
        rescue(fn () => $this->notifier->send($record, $operation));

        return back()->with('success', $success);
    }

    public function destroy(QualityObjectiveRequest $request, int $objective): RedirectResponse
    {
        $this->progress->archive($request, $objective);

        return to_route('quality-objectives.index')->with('success', 'Objectivo arquivado.');
    }

    public function download(Request $request, NonConformityEvidence $files, int $objective, int $media): StreamedResponse
    {
        abort_unless($request->user()->canAny(QualityObjective::READ), 403);
        $record = QualityObjective::query()->where('lab_id', $this->access->activeLabId())->findOrFail($objective);
        $manifest = collect($record->events)->flatMap(fn (array $event): array => $event['files'] ?? []);

        return $files->download($record, $manifest, $media);
    }

    public function report(Request $request, int $objective): HttpResponse
    {
        $reader = $request->user();
        abort_unless($reader->canAny(QualityObjective::READ), 403);
        $lab = $this->access->activeLabId();
        $item = $this->register->query($lab)->findOrFail($objective);

        return PdfResponse::download(PDF::loadView('PDFs.quality-objective', [
            'row' => $this->register->one($reader, $item),
            'risks' => $this->risks->related($reader, $lab, 'quality_objective', [$objective]),
            'decisions' => $this->decisions->forSource($reader, $lab, 'quality_objective', [$objective]),
        ]), $item->reference().'-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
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
