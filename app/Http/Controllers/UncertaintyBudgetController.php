<?php

namespace App\Http\Controllers;

use App\Http\Requests\UncertaintyBudgetRequest;
use App\Http\Requests\UncertaintyControlRequest;
use App\Models\Department;
use App\Models\ISOActivityLog;
use App\Models\MethodValidation;
use App\Models\Parameter;
use App\Models\Profile;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\MethodValidationControls;
use App\Services\MethodValidationEvidence;
use App\Services\SampleLaboratoryAccess;
use App\Services\UncertaintyBudgetWorkflow;
use App\Services\UncertaintyControls;
use App\Settings\GeneralSettings;
use App\Support\LaboratoryDataExportQuery;
use App\Support\PdfResponse;
use App\Support\UncertaintyBudgetCalculation;
use App\Support\UncertaintyEvidence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class UncertaintyBudgetController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowMutationAccess $accessToWrite,
        private readonly UncertaintyBudgetWorkflow $workflow,
    ) {}

    public function show(Request $request, int $budget, UncertaintyEvidence $evidence): Response
    {
        $budget = $this->find($request, $budget);
        $canManage = $request->user()->can(UncertaintyBudget::MANAGE) && ! $request->session()->has('impersonate');

        $study = $request->integer('study') && $request->user()->canAny(MethodValidation::READ)
            ? MethodValidation::where('lab_id', $budget->lab_id)->find($request->integer('study'), ['id', 'title', 'status']) : null;

        $results = $request->user()->can('view_results') ? $this->resultCounts($budget) : null;

        return Inertia::render('QMS/UncertaintyBudget', [
            'originStudy' => $study ? [
                'reference' => $study->reference(), 'title' => $study->title, 'running' => $study->takingResults(),
                'url' => route('method-validations.show', ['validation' => $study->id, 'budget' => $budget->id]).'#method-uncertainty',
            ] : null,
            'canManage' => $canManage,
            'canControls' => $canManage && MethodValidationControls::readable($request->user()),
            'canInspect' => UncertaintyBudgetWorkflow::canInspect($budget, $request->user()),
            'independent' => $canManage && $this->workflow->independent($budget, $request->user()),
            'submittedByMe' => ($budget->submission['id'] ?? null) === $request->user()->id,
            'earliestReview' => today()->addDay()->toDateString(),
            'versions' => $this->workflow->history($budget),
            'resultCount' => $results === null ? null : array_sum($results), 'resultsByVersion' => $results,
            'budget' => [
                ...$budget->card(), 'lab_id' => $budget->lab_id, 'parameter_id' => $budget->parameter_id, 'revision' => $budget->revision(),
                ...$budget->only(['range_min', 'range_max', 'notes', 'fixed_factor', 'factor_reason', 'submission', 'feedback', 'withdrawal']),
            ],
            'components' => $budget->evaluate()['components'],
            'sources' => $budget->sources->map(fn (UncertaintySource $source): array => [
                ...$source->toArray(), 'revision' => $source->revision(),
                'control' => UncertaintyControls::card($source, $request->user()),
                'method_url' => $source->method_snapshot && $request->user()->canAny(MethodValidation::READ)
                    ? route('method-validations.show', $source->method_snapshot['method']) : null,
            ]),
            'evidence' => $evidence->for($budget, $request->user()),
            'methods' => MethodValidationEvidence::related($request->user(), $budget->lab_id, 'budget', $budget->id),
            'history' => $budget->recentHistory(),
            'sourceTypes' => UncertaintySource::TYPES,
            'distributions' => UncertaintyBudgetCalculation::DISTRIBUTIONS,
            'expressions' => UncertaintyBudget::EXPRESSIONS,
            ...($canManage ? [
                'sourcePrompts' => $this->availablePrompts($budget),
                'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
                'parameters' => Parameter::query()->orderBy('name')->get(['id', 'name', 'code']),
                'inventoryItems' => UncertaintyEvidence::equipment($budget->lab_id),
                'loose' => UncertaintySource::query()->where('lab_id', $budget->lab_id)->whereNull('budget_id')->where('is_active', true)
                    ->where(fn ($query) => $query->whereNull('parameter_id')->orWhere('parameter_id', $budget->parameter_id))
                    ->orderBy('title')->get()->map(fn (UncertaintySource $source): array => [...$source->toArray(), 'revision' => $source->revision()]),
            ] : []),
        ]);
    }

    public function store(UncertaintyBudgetRequest $request): RedirectResponse
    {
        $budget = DB::transaction(function () use ($request): UncertaintyBudget {
            $this->accessToWrite->operator($request->user()->id, $this->access->activeLabId(), UncertaintyBudget::MANAGE);
            $budget = UncertaintyBudget::query()->create([
                ...$request->safe()->except(['context_lab_id', 'revision', 'origin_study']), 'lab_id' => $this->access->activeLabId(), 'created_by_id' => $request->user()->id,
            ])->refresh();
            ISOActivityLog::recordQualityChange($budget, $request->user(), 'created', 'Abriu o orçamento de incerteza', []);

            return $budget;
        });

        return to_route('uncertainty-budgets.show', array_filter(['budget' => $budget, 'study' => $request->validated('origin_study')]))->with('success', 'Orçamento aberto. Acrescente as fontes.');
    }

    public function update(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        $this->change($request, $budget, 'updated', 'Alterou o orçamento', function (UncertaintyBudget $budget) use ($request): void {
            $this->editable($budget);
            $previous = $budget->unit;
            $budget->fill($request->safe()->except(['context_lab_id', 'revision']));
            if ($previous && ! UncertaintyBudgetCalculation::sameUnit($previous, $budget->unit)) {
                $sources = $budget->sources()->where('lab_id', $budget->lab_id)->whereNull('input_unit')
                    ->where('is_relative', false)->whereNotNull('value')->lockForUpdate()->get();
                foreach ($sources as $source) {
                    $before = $source->getRawOriginal();
                    abort_unless($source->forceFill(['input_unit' => $previous, 'output_unit' => $previous])->save(), 409);
                    ISOActivityLog::recordQualityChange($source->refresh(), $request->user(), 'updated', 'Conservou a unidade da estimativa anterior', $before);
                }
                if ($sources->isNotEmpty()) {
                    $budget->sources_version++;
                }
            }
            if ($budget->status === UncertaintyBudget::APPROVED && $budget->isDirty([...UncertaintyBudget::SCOPE, 'review_due_at'])) {
                $budget->status = UncertaintyBudget::DRAFT;
            }
        });

        return back()->with('success', 'Orçamento guardado.');
    }

    public function profiles(Request $request, int $parameter): JsonResponse
    {
        abort_unless(! $request->session()->has('impersonate') && $request->user()->can(UncertaintyBudget::MANAGE), 403);
        abort_unless($request->integer('context_lab_id') === $this->access->activeLabId(), 409);
        $profiles = Parameter::findOrFail($parameter)->profiles()->with('matrixes:id,code,description')
            ->orderBy('profiles.name')->get(['profiles.id', 'profiles.name', 'profiles.code']);

        return response()->json($profiles->map(fn (Profile $profile): array => [
            ...$profile->only(['id', 'name', 'code']), 'unit' => $profile->pivot->unit_label,
            'factor' => $profile->pivot->uncertainty_coverage_factor,
            'methods' => array_values(array_unique(array_filter([$profile->pivot->standard_label, $profile->pivot->protocol_label, $profile->pivot->nwp_label]))),
            'matrices' => $profile->matrixes->map->only(['code', 'description']),
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function controls(UncertaintyControlRequest $request, int $budget, UncertaintyControls $controls): JsonResponse
    {
        $scope = UncertaintyBudget::where('lab_id', $this->access->activeLabId())->findOrFail($budget);

        return response()->json($controls->choices($scope, $request->user(), $request->validated('search') ?? '', $request->integer('entry') ?: null));
    }

    /** @return array<string,array{title:string,hint:string,type:string}> */
    private function availablePrompts(UncertaintyBudget $budget): array
    {
        $titles = $budget->sources->where('is_active', true)
            ->map(fn (UncertaintySource $source): string => Str::lower(Str::squish($source->title)));

        return array_filter(UncertaintySource::PROMPTS, fn (array $prompt): bool => ! $titles->contains(Str::lower($prompt['title'])));
    }

    public function planSources(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        DB::transaction(function () use ($request, $budget): void {
            $budget = $this->locked($request, $budget);
            $this->editable($budget);
            $budget->load(['sources' => fn ($query) => $query->where('lab_id', $budget->lab_id)->lockForUpdate()]);
            $available = $this->availablePrompts($budget);
            $keys = $request->validated('sources');
            if (array_diff($keys, array_keys($available))) {
                throw ValidationException::withMessages(['sources' => 'Uma destas fontes já consta do orçamento. Confira a lista.']);
            }
            foreach ($keys as $key) {
                $source = $budget->sources()->make([
                    'lab_id' => $budget->lab_id, 'parameter_id' => $budget->parameter_id, 'is_active' => true,
                    'title' => $available[$key]['title'], 'source_type' => $available[$key]['type'],
                ]);
                abort_unless($source->save(), 409);
                ISOActivityLog::recordQualityChange($source->refresh(), $request->user(), 'created', 'Identificou uma fonte de incerteza', []);
            }
            $budget->sourcesChanged($request->user());
            $this->accessToWrite->operator($request->user()->id, $budget->lab_id, UncertaintyBudget::MANAGE);
        });

        return back()->with('success', 'Fontes identificadas. Registe agora as estimativas.');
    }

    public function submit(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        return $this->decision($request, $budget, 'submit', 'Submeteu o orçamento para revisão', 'Orçamento submetido para revisão.');
    }

    public function returnForCorrection(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        return $this->decision($request, $budget, 'return', 'Devolveu o orçamento para correcção', 'Orçamento devolvido para correcção.');
    }

    public function approve(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        return $this->decision($request, $budget, 'approved', 'Aprovou o orçamento', 'Orçamento aprovado.');
    }

    public function withdraw(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        return $this->decision($request, $budget, 'withdraw', 'Suspendeu a utilização do orçamento', 'Orçamento suspenso para novos resultados.');
    }

    private function decision(UncertaintyBudgetRequest $request, int $id, string $event, string $description, string $message): RedirectResponse
    {
        $this->change($request, $id, $event, $description, function (UncertaintyBudget $budget) use ($request, $event): void {
            $budget->load(['sources' => fn ($rows) => $rows->where('lab_id', $budget->lab_id)->lockForUpdate(), 'parameter:id,name,code,active']);
            $actor = $this->accessToWrite->operator($request->user()->id, $budget->lab_id, UncertaintyBudget::MANAGE);
            $this->workflow->decide($budget, $actor, $event, $request->validated());
        });

        return back()->with('success', $message);
    }

    /** The same sources at another level or in another matrix, ready to be changed. */
    public function duplicate(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        $copy = DB::transaction(function () use ($request, $budget): UncertaintyBudget {
            $original = $this->locked($request, $budget);
            $original->load(['sources' => fn ($rows) => $rows->where('lab_id', $original->lab_id)->lockForUpdate()]);
            abort_unless(UncertaintyBudgetWorkflow::canInspect($original, $request->user()), 403);
            $copy = $original->replicate(['status', 'approved_by_id', 'approved_at', 'approved_result', 'approved_studies', 'review_due_at', 'approval_version', 'sources_version', 'submission', 'feedback', 'approval', 'withdrawal'])
                ->fill(['title' => mb_substr($original->title, 0, 190).' (cópia)', 'created_by_id' => $request->user()->id]);
            abort_unless($copy->save(), 409);
            ISOActivityLog::recordQualityChange($copy->refresh(), $request->user(), 'created', 'Copiou o orçamento '.$original->reference(), []);
            foreach ($original->sources as $source) {
                $twin = $source->replicate()->fill(['budget_id' => $copy->id]);
                abort_unless($twin->save(), 409);
                ISOActivityLog::recordQualityChange($twin->refresh(), $request->user(), 'created', 'Registou uma fonte de incerteza', []);
            }

            return $copy;
        });

        return to_route('uncertainty-budgets.show', $copy)->with('success', 'Cópia criada. Altere o nível ou a matriz.');
    }

    public function destroy(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        DB::transaction(function () use ($request, $budget): void {
            $budget = $this->locked($request, $budget);
            $this->editable($budget);
            foreach ($budget->sources()->where('lab_id', $budget->lab_id)->lockForUpdate()->get() as $source) {
                $before = $source->getRawOriginal();
                abort_unless($source->update(['budget_id' => null]), 409);
                ISOActivityLog::recordQualityChange($source->refresh(), $request->user(), 'updated', 'Actualizou uma fonte de incerteza', $before);
            }
            $before = $budget->getRawOriginal();
            abort_unless($budget->delete(), 409);
            ISOActivityLog::recordQualityChange($budget, $request->user(), 'archived', 'Arquivou o orçamento', $before);
        });

        return to_route('uncertainty-sources.index')->with('success', 'Orçamento arquivado. As fontes ficaram no registo.');
    }

    public function exportPdf(Request $request, int $budget): HttpResponse
    {
        $version = $request->has('version') ? $request->integer('version') : null;
        abort_if($version !== null && ($version < 1 || (string) $version !== $request->query('version')), 404);
        $budget = $this->find($request, $budget, archived: $version !== null);
        $document = $this->workflow->document($budget, $version);

        return PdfResponse::download(PDF::loadView('PDFs.uncertainty-budget', [
            ...$document, 'settings' => app(GeneralSettings::class),
        ]), 'orcamento-de-incerteza-'.$budget->id.'-v'.$document['documentRevision'].'-'.now()->format('Ymd-His').'.pdf');
    }

    /** @param callable(UncertaintyBudget): void $apply */
    private function change(UncertaintyBudgetRequest $request, int $id, string $event, string $description, callable $apply): void
    {
        DB::transaction(function () use ($request, $id, $event, $description, $apply): void {
            $budget = $this->locked($request, $id);
            $before = $budget->getRawOriginal();
            $apply($budget);
            if (! $budget->isDirty()) {
                return;
            }
            abort_unless($budget->save(), 409);
            ISOActivityLog::recordQualityChange($budget->refresh(), $request->user(), $event, $description, $before, $request->validated('reason'));
            $this->accessToWrite->operator($request->user()->id, $budget->lab_id, UncertaintyBudget::MANAGE);
        });
    }

    private function locked(UncertaintyBudgetRequest $request, int $id): UncertaintyBudget
    {
        $this->accessToWrite->operator($request->user()->id, $this->access->activeLabId(), UncertaintyBudget::MANAGE);
        $budget = UncertaintyBudget::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
        if ($request->validated('revision') !== $budget->revision()) {
            throw ValidationException::withMessages(['revision' => 'O orçamento mudou entretanto. Reabra a versão actual antes de continuar.']);
        }

        return $budget;
    }

    private function editable(UncertaintyBudget $budget): void
    {
        if ($budget->status === UncertaintyBudget::SUBMITTED) {
            throw ValidationException::withMessages(['workflow' => 'Devolva o orçamento para correcção antes de o alterar.']);
        }
    }

    /** @return array<int,int> Number of visible audit rows for each retained budget version. */
    private function resultCounts(UncertaintyBudget $budget): array
    {
        return app(LaboratoryDataExportQuery::class)->auditedResults(['budget_id' => $budget->id])
            ->reorder()->select('results.uncertainty_snapshot->version as edition')->selectRaw('count(*) as total')
            ->groupBy('results.uncertainty_snapshot->version')->pluck('total', 'edition')->all();
    }

    private function find(Request $request, int $id, bool $archived = false): UncertaintyBudget
    {
        abort_unless($request->user()->canAny(UncertaintyBudget::READ), 403);

        $lab = $this->access->activeLabId();

        return UncertaintyBudget::query()->withTrashed($archived)->where('lab_id', $lab)
            ->with([
                'parameter:id,name,code,active', 'approvedBy:id,name', 'lab:id,name',
                'sources' => fn ($rows) => $rows->where('lab_id', $lab),
                'sources.parameter:id,name,code',
                'sources.inventoryItem' => fn ($items) => $items->where('lab_id', $lab)->select('id', 'name', 'code'),
            ])->findOrFail($id);
    }
}
