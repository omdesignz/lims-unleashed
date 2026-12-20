<?php

namespace App\Http\Controllers;

use App\Http\Requests\UncertaintyBudgetRequest;
use App\Models\Department;
use App\Models\ISOActivityLog;
use App\Models\Parameter;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\UncertaintyBudgetCalculation;
use App\Support\UncertaintyEvidence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class UncertaintyBudgetController extends Controller
{
    /** Changing one of these changes what was approved. */
    private const FIGURES = ['parameter_id', 'method', 'matrix', 'unit', 'level', 'range_min', 'range_max', 'expression', 'target_uncertainty'];

    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function show(Request $request, int $budget, UncertaintyEvidence $evidence): Response
    {
        $budget = $this->find($request, $budget);
        $canManage = $request->user()->can(UncertaintyBudget::MANAGE) && ! $request->session()->has('impersonate');

        return Inertia::render('QMS/UncertaintyBudget', [
            'canManage' => $canManage,
            'budget' => [
                ...$budget->card(), 'lab_id' => $budget->lab_id, 'parameter_id' => $budget->parameter_id, 'revision' => $budget->revision(),
                'range_min' => $budget->range_min, 'range_max' => $budget->range_max, 'notes' => $budget->notes,
            ],
            'components' => $budget->evaluate()['components'],
            'sources' => $budget->sources->map(fn (UncertaintySource $source): array => [...$source->toArray(), 'revision' => $source->revision()]),
            'evidence' => $evidence->for($budget),
            'history' => $budget->recentHistory(),
            'sourceTypes' => UncertaintySource::TYPES,
            'distributions' => UncertaintyBudgetCalculation::DISTRIBUTIONS,
            'expressions' => UncertaintyBudget::EXPRESSIONS,
            ...($canManage ? [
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
            $budget = UncertaintyBudget::query()->create([
                ...$request->safe()->except(['context_lab_id', 'revision']), 'lab_id' => $this->access->activeLabId(), 'created_by_id' => $request->user()->id,
            ])->refresh();
            ISOActivityLog::recordQualityChange($budget, $request->user(), 'created', 'Abriu o orçamento de incerteza', []);

            return $budget;
        });

        return to_route('uncertainty-budgets.show', $budget)->with('success', 'Orçamento aberto. Acrescente as fontes.');
    }

    public function update(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        $this->change($request, $budget, 'updated', 'Alterou o orçamento', function (UncertaintyBudget $budget) use ($request): void {
            $budget->fill($request->safe()->except(['context_lab_id', 'revision']));
            if ($budget->status === UncertaintyBudget::APPROVED && $budget->isDirty(self::FIGURES)) {
                $budget->status = UncertaintyBudget::DRAFT;
            }
        });

        return back()->with('success', 'Orçamento guardado.');
    }

    public function approve(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        $this->change($request, $budget, 'approved', 'Aprovou o orçamento', function (UncertaintyBudget $budget) use ($request): void {
            $result = $budget->evaluate();
            if ($result['reported'] === null) {
                throw ValidationException::withMessages(['approval' => $budget->expression === 'relative' && $result['absolute'] !== null
                    ? 'Indique o nível a que o orçamento foi calculado para dar a incerteza em percentagem.'
                    : 'O orçamento ainda não chega a uma incerteza.']);
            }
            if ($result['missing'] > 0) {
                throw ValidationException::withMessages(['approval' => 'Há fontes activas sem valor. Quantifique-as ou desactive-as.']);
            }
            if ($result['meets_target'] === false && blank($budget->notes)) {
                throw ValidationException::withMessages(['approval' => 'A incerteza passa o máximo admitido. Escreva nas notas porque se aceita.']);
            }
            $budget->fill([
                'status' => UncertaintyBudget::APPROVED, 'approved_at' => now(), 'approved_by_id' => $request->user()->id,
                'approved_result' => [
                    ...Arr::only($result, ['absolute', 'relative', 'coverage_factor', 'degrees_of_freedom', 'combined', 'basis']),
                    ...$budget->only(['level', 'unit', 'expression', 'range_min', 'range_max']), 'sources' => count($result['components']),
                ],
            ]);
        });

        return back()->with('success', 'Orçamento aprovado.');
    }

    /** The same sources at another level or in another matrix, ready to be changed. */
    public function duplicate(UncertaintyBudgetRequest $request, int $budget): RedirectResponse
    {
        $copy = DB::transaction(function () use ($request, $budget): UncertaintyBudget {
            $original = $this->find($request, $budget);
            $copy = $original->replicate(['status', 'approved_by_id', 'approved_at', 'approved_result', 'review_due_at'])
                ->fill(['title' => mb_substr($original->title, 0, 190).' (cópia)', 'created_by_id' => $request->user()->id]);
            $copy->save();
            ISOActivityLog::recordQualityChange($copy->refresh(), $request->user(), 'created', 'Copiou o orçamento '.$original->reference(), []);
            foreach ($original->sources as $source) {
                $twin = $source->replicate()->fill(['budget_id' => $copy->id]);
                $twin->save();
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
            foreach ($budget->sources()->lockForUpdate()->get() as $source) {
                $before = $source->getRawOriginal();
                $source->update(['budget_id' => null]);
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
        $budget = $this->find($request, $budget);

        return PdfResponse::download(PDF::loadView('PDFs.uncertainty-budget', [
            'budget' => $budget, 'result' => $budget->evaluate(), 'settings' => app(GeneralSettings::class),
        ]), 'orcamento-de-incerteza-'.$budget->id.'-'.now()->format('Ymd-His').'.pdf');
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
            ISOActivityLog::recordQualityChange($budget->refresh(), $request->user(), $event, $description, $before);
        });
    }

    private function locked(UncertaintyBudgetRequest $request, int $id): UncertaintyBudget
    {
        $budget = UncertaintyBudget::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
        if ($request->validated('revision') !== $budget->revision()) {
            throw ValidationException::withMessages(['revision' => 'O orçamento mudou entretanto. Reabra a versão actual antes de continuar.']);
        }

        return $budget;
    }

    private function find(Request $request, int $id): UncertaintyBudget
    {
        abort_unless($request->user()->canAny(UncertaintyBudget::READ), 403);

        return UncertaintyBudget::query()->where('lab_id', $this->access->activeLabId())
            ->with(['parameter:id,name,code', 'sources.inventoryItem:id,name,code', 'sources.parameter:id,name,code', 'approvedBy:id,name', 'lab:id,name'])->findOrFail($id);
    }
}
