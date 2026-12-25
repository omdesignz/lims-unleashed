<?php

namespace App\Http\Controllers;

use App\Actions\RecordImprovement;
use App\Http\Requests\QualityImprovementRequest;
use App\Models\QualityImprovement;
use App\Models\QualityRisk;
use App\Models\User;
use App\Services\DocumentQualityLinks;
use App\Services\ImprovementRegister;
use App\Services\ImprovementSources;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\SampleLaboratoryAccess;
use App\Support\ImprovementNotifier;
use App\Support\PdfResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class QualityImprovementController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly ImprovementRegister $register,
        private readonly ImprovementSources $sources,
    ) {}

    private function reader(Request $request, int $lab): User
    {
        $reader = $this->ownership->eligibleUsers($lab)->find($request->user()->id);
        abort_unless($reader?->canAny(QualityImprovement::READ), 403);

        return $reader;
    }

    /** @return array<string,mixed> */
    private function shared(Request $request, User $reader, int $lab): array
    {
        $write = ! $request->session()->has('impersonate');

        return [
            'labId' => $lab, 'today' => today()->toDateString(), 'nextWeek' => today()->addWeek()->toDateString(),
            'operatorId' => $reader->id, 'canWork' => $write, 'canManage' => $write && $reader->can(QualityImprovement::MANAGE),
            'areas' => QualityRisk::AREAS, 'priorities' => QualityImprovement::PRIORITIES,
            'sourceTypes' => ImprovementSources::available($reader),
            'sourceChoices' => Inertia::optional(function () use ($request, $reader, $lab): array {
                $filters = $request->validate([
                    'lookup' => ['required', Rule::in(array_keys(ImprovementSources::TYPES))], 'term' => ['nullable', 'string', 'max:150'],
                ]);

                return $this->sources->search($reader, $lab, $filters['lookup'], $filters['term'] ?? null);
            }),
        ];
    }

    public function index(Request $request): Response
    {
        $lab = $this->access->activeLabId();
        $reader = $this->reader($request, $lab);
        $filters = $request->validate([
            'queue' => ['nullable', Rule::in([...ImprovementRegister::QUEUES, 'suggestions'])], 'q' => ['nullable', 'string', 'max:150'],
            'origin' => ['nullable', Rule::in(array_keys(ImprovementSources::available($reader)))],
            'area' => ['nullable', Rule::in(array_keys(QualityRisk::AREAS))], 'priority' => ['nullable', Rule::in(array_keys(QualityImprovement::PRIORITIES))],
            'source_type' => ['nullable', 'required_with:source_id', Rule::in(array_keys(ImprovementSources::TYPES))],
            'source_id' => ['nullable', 'required_with:source_type', 'integer', 'min:1'],
            'period_start' => ['nullable', 'date_format:Y-m-d', 'required_if:source_type,quality_objective', 'prohibited_unless:source_type,quality_objective'],
        ]);
        $source = null;
        if (isset($filters['source_type'])) {
            abort_if($request->session()->has('impersonate'), 403);
            $source = $this->sources->source($reader, $lab, $filters['source_type'], $filters['source_id'], $filters['period_start'] ?? null);
            abort_unless($source, 404);
        }
        $rows = fn (): Collection => once(fn (): Collection => $this->register->rows($reader, $lab));
        $ideas = ($filters['queue'] ?? '') === 'suggestions';
        $selection = Arr::only($filters, ['queue', 'q', 'origin', 'area', 'priority']);

        return Inertia::render('QMS/Improvements', [
            ...$this->shared($request, $reader, $lab),
            'filters' => $selection,
            'improvements' => function () use ($rows, $ideas, $selection): LengthAwarePaginator {
                $visible = $ideas ? collect() : $this->register->filter($rows(), $selection);
                $page = LengthAwarePaginator::resolveCurrentPage();

                return new LengthAwarePaginator($visible->forPage($page, 15)->values(), $visible->count(), 15, $page, [
                    'path' => route('improvements.index'), 'query' => $selection,
                ]);
            },
            'counts' => fn (): Collection => collect(ImprovementRegister::QUEUES)->mapWithKeys(fn (string $key): array => [$key => $this->register->filter($rows(), ['queue' => $key])->count()]),
            'results' => function () use ($rows): array {
                $checks = $rows()->filter(fn (array $row): bool => $row['stage'] === 'effective' || $row['latest_check'] === 'ineffective');

                return ['checked' => $checks->count(), 'effective' => $rows()->where('stage', 'effective')->count()];
            },
            'suggestions' => fn () => $ideas ? $this->sources->suggestions($reader, $lab) : [],
            'source' => $source,
            'related' => fn () => $source ? collect($this->register->related($reader, $lab, $source['type'], [$source['id']]))
                ->where('period_start', $source['period_start'])->values() : [],
            'attachable' => fn () => $source && $reader->can(QualityImprovement::MANAGE)
                ? $rows()->whereIn('stage', ['proposed', 'rework'])->map(fn (array $row): array => Arr::only($row, ['id', 'reference', 'title', 'revision']))->values() : [],
        ]);
    }

    public function show(Request $request, int $improvement): Response
    {
        $lab = $this->access->activeLabId();
        $reader = $this->reader($request, $lab);
        $item = $this->register->query($reader, $lab)->findOrFail($improvement);
        $people = fn (): Collection => once(fn (): Collection => $this->register->people($item->lab_id));
        $row = fn (): array => once(fn (): array => $this->register->one($reader, $item, $people()));

        return Inertia::render('QMS/Improvement', [
            ...$this->shared($request, $reader, $lab), 'improvement' => $row,
            'qualityDocuments' => fn () => app(DocumentQualityLinks::class)->panel($reader, $lab, 'improvement', $item->id),
            'people' => fn () => $reader->can(QualityImprovement::MANAGE)
                ? ImprovementRegister::eligible($people(), $item->accessTypes($row()['links']))->map(fn (array $member): array => Arr::only($member, ['id', 'name']))->values() : [],
        ]);
    }

    public function store(QualityImprovementRequest $request, RecordImprovement $work, ImprovementNotifier $notifier): RedirectResponse
    {
        $item = $work->create($request);
        rescue(fn () => $notifier->send($item));

        return to_route('improvements.show', $item)->with('success', 'Proposta de melhoria registada.');
    }

    public function work(QualityImprovementRequest $request, int $improvement, RecordImprovement $work, ImprovementNotifier $notifier): RedirectResponse
    {
        $item = $work->execute($request, $improvement);
        rescue(fn () => $notifier->send($item));

        return to_route('improvements.show', $item)->with('success', match ($request->validated('operation')) {
            'plan' => 'Plano aprovado. As acções já têm responsáveis e prazos.',
            'complete' => $item->status === 'verifying' ? 'Acções concluídas. Aguarda verificação independente.' : 'Execução da acção registada.',
            'verify' => $item->status === 'effective' ? 'Eficácia confirmada e melhoria consolidada.' : 'Melhoria devolvida para revisão do plano.',
            default => 'Melhoria actualizada.',
        });
    }

    public function download(Request $request, int $improvement, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $lab = $this->access->activeLabId();
        $item = ImprovementSources::visible($this->reader($request, $lab), $lab)->findOrFail($improvement);

        return $files->download($item, collect($item->events)->flatMap(fn (array $event): array => $event['files'] ?? []), $media);
    }

    public function report(Request $request, int $improvement): HttpResponse
    {
        $lab = $this->access->activeLabId();
        $reader = $this->reader($request, $lab);
        $item = $this->register->query($reader, $lab)->findOrFail($improvement);

        return PdfResponse::download(PDF::loadView('PDFs.quality-improvement', [
            'item' => $this->register->one($reader, $item, $this->register->people($lab)), 'laboratory' => $item->lab->name,
        ]), $item->reference().'-v'.$item->workflow_revision.'.pdf')->header('Cache-Control', 'private, no-store');
    }
}
