<?php

namespace App\Http\Controllers;

use App\Actions\RecordRiskTreatment;
use App\Http\Requests\QualityRiskRequest;
use App\Http\Requests\RiskTreatmentRequest;
use App\Models\QualityRisk;
use App\Models\QualityRiskRating;
use App\Services\ImprovementRegister;
use App\Services\ManagementReviewDecisions;
use App\Services\NonConformityEvidence;
use App\Services\RiskConnections;
use App\Services\RiskRegister;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\QualityRiskNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class QualityRiskController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly RiskRegister $register,
        private readonly RiskConnections $connections,
        private readonly RecordRiskTreatment $work,
        private readonly QualityRiskNotifier $notifier,
    ) {}

    public function index(Request $request): Response
    {
        $reader = $request->user();
        abort_unless($reader->canAny(QualityRisk::READ), 403);
        $lab = $this->access->activeLabId();
        $manage = $this->canManage($request);
        $params = $request->validate([
            'audit_check' => ['nullable', 'integer', 'min:1'],
            'source_type' => ['nullable', 'required_with:source_id', Rule::in(array_keys(RiskConnections::TYPES))],
            'source_id' => ['nullable', 'required_with:source_type', 'integer', 'min:1'],
            'queue' => ['nullable', Rule::in(RiskRegister::QUEUES)], 'q' => ['nullable', 'string', 'max:150'],
            'kind' => ['nullable', Rule::in(array_keys(QualityRisk::KINDS))],
        ]);
        $type = isset($params['audit_check']) ? 'audit_check' : ($params['source_type'] ?? null);
        $id = (int) ($params['audit_check'] ?? $params['source_id'] ?? 0);
        $queue = $params['queue'] ?? 'all';
        $rows = $this->register->rows($reader, $lab);
        $filtered = $this->register->filter($rows, $queue, $params['q'] ?? null);

        return Inertia::render('QMS/Risks', [
            'canManage' => $manage, 'labId' => $lab, 'today' => today()->toDateString(),
            'filters' => Arr::only($params, ['queue', 'q', 'kind']),
            'risks' => fn () => $filtered->when(isset($params['kind']), fn ($items) => $items->where('kind', $params['kind']))->values(),
            'groupCounts' => fn () => $filtered->countBy(fn (array $row): string => $row['status'] === 'closed' ? 'closed' : $row['kind']),
            'counts' => fn () => collect(RiskRegister::QUEUES)->mapWithKeys(fn (string $key): array => [$key => $this->register->filter($rows, $key)->count()]),
            ...$this->words(),
            ...($manage ? [
                'people' => fn () => $this->register->people($lab)->values(),
                'draft' => fn () => $type ? $this->connections->draft($reader, $lab, $type, $id) : null,
                'linked' => fn () => $type ? $this->register->related($reader, $lab, $type, [$id]) : [],
            ] : []),
        ]);
    }

    public function show(Request $request, int $risk): Response
    {
        $reader = $request->user();
        abort_unless($reader->canAny(QualityRisk::READ), 403);
        $lab = $this->access->activeLabId();
        $manage = $this->canManage($request);
        $record = $this->register->query($lab, true)->findOrFail($risk);

        return Inertia::render('QMS/Risk', [
            'canManage' => $manage, 'canWork' => ! $request->session()->has('impersonate'),
            'canOpenCase' => $manage && $reader->can('view_occurrences') && $reader->can('add_occurrences'),
            'risk' => fn (): array => $this->register->present($reader, $lab, collect([$record]), true)->first(),
            'ratings' => fn (): array => $this->ratings($record),
            'history' => fn (): array => $record->recentHistory(), 'today' => today()->toDateString(),
            'linkedImprovements' => fn () => $record->kind === 'opportunity' ? app(ImprovementRegister::class)->related($reader, $lab, 'risk', [$risk]) : [],
            'reviewDecisions' => fn () => app(ManagementReviewDecisions::class)->forSource($reader, $lab, 'risk', [$risk]),
            ...$this->words(),
            ...($manage ? [
                'people' => fn () => $this->register->people($lab)->values(),
                'sourceTypes' => fn () => $this->connections->available($reader),
                'sourceChoices' => Inertia::optional(function () use ($request, $reader, $lab): array {
                    $params = $request->validate(['origin' => ['required', Rule::in(array_keys(RiskConnections::TYPES))], 'term' => ['nullable', 'string', 'max:150']]);

                    return $this->connections->search($reader, $lab, $params['origin'], $params['term'] ?? null);
                }),
            ] : []),
        ]);
    }

    public function store(QualityRiskRequest $request): RedirectResponse
    {
        $risk = $this->work->create($request);
        rescue(fn () => $this->notifier->send($risk, 'created'));

        return to_route('risks.show', $risk)->with('success', $risk->kind === 'opportunity' ? 'Oportunidade registada.' : 'Risco registado.');
    }

    public function update(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        return $this->change($request, $risk, 'updated');
    }

    public function rate(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        return $this->change($request, $risk, 'rated');
    }

    public function reopen(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        return $this->change($request, $risk, 'reopened');
    }

    public function treatment(RiskTreatmentRequest $request, int $risk): RedirectResponse
    {
        return $this->change($request, $risk, $request->validated('operation'));
    }

    private function change(QualityRiskRequest|RiskTreatmentRequest $request, int $risk, string $op): RedirectResponse
    {
        $record = $this->work->execute($request, $risk, $op);
        rescue(fn () => $this->notifier->send($record, $op));

        return to_route('risks.show', $record)->with('success', 'Registo actualizado.');
    }

    public function destroy(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        $this->work->archive($request, $risk);

        return to_route('risks.index')->with('success', 'Registo arquivado.');
    }

    public function download(Request $request, NonConformityEvidence $files, int $risk, int $media): StreamedResponse
    {
        abort_unless($request->user()->canAny(QualityRisk::READ), 403);
        $record = QualityRisk::query()->where('lab_id', $this->access->activeLabId())->findOrFail($risk);
        $manifest = collect($record->events)->flatMap(fn (array $event): array => $event['files'] ?? []);

        return $files->download($record, $manifest, $media);
    }

    public function exportPdf(Request $request): HttpResponse
    {
        abort_unless($request->user()->canAny(QualityRisk::READ), 403);
        $lab = $this->access->activeLabId();
        $items = $this->register->query($lab)->get();
        $rows = $this->register->present($request->user(), $lab, $items)->where('status', 'open')->keyBy('id');

        return PdfResponse::download(PDF::loadView('PDFs.risk-register', [
            'risks' => $items->filter(fn (QualityRisk $risk): bool => $rows->has($risk->id)),
            'rows' => $rows, 'settings' => app(GeneralSettings::class),
        ], [], ['format' => 'A4-L']), 'riscos-e-oportunidades-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $request, int $risk, ManagementReviewDecisions $decisions): HttpResponse
    {
        abort_unless($request->user()->canAny(QualityRisk::READ), 403);
        $lab = $this->access->activeLabId();
        $item = $this->register->query($lab, true)->findOrFail($risk);

        return PdfResponse::download(PDF::loadView('PDFs.quality-risk', [
            'risk' => $this->register->present($request->user(), $lab, collect([$item]), true)->first(),
            'ratings' => $this->ratings($item), 'decisions' => $decisions->forSource($request->user(), $lab, 'risk', [$risk]),
        ]), $item->reference().'-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** @return list<array<string,mixed>> */
    private function ratings(QualityRisk $record): array
    {
        return $record->ratings->map(fn (QualityRiskRating $rating): array => [
            ...$rating->only(['id', 'likelihood', 'impact', 'note']), 'level' => QualityRisk::level($rating->likelihood, $rating->impact),
            'by' => $rating->ratedBy?->name, 'at' => $rating->rated_at->toIso8601String(),
        ])->all();
    }

    /** @return array<string,mixed> */
    private function words(): array
    {
        return ['areas' => QualityRisk::AREAS, 'kinds' => QualityRisk::KINDS, 'treatments' => QualityRisk::TREATMENTS, 'outcomes' => QualityRisk::OUTCOMES];
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can(QualityRisk::MANAGE) && ! $request->session()->has('impersonate');
    }
}
