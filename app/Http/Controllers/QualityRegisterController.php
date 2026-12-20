<?php

namespace App\Http\Controllers;

use App\Http\Requests\QualityRegisterRequest;
use App\Models\ControlChart;
use App\Models\Department;
use App\Models\ISOActivityLog;
use App\Models\Parameter;
use App\Models\ResponsibilityMatrixEntry;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\ResponsibilityCoverage;
use App\Support\UncertaintyBudgetCalculation;
use App\Support\UncertaintyEvidence;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class QualityRegisterController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access, private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function index(Request $request): Response
    {
        $assignments = $request->routeIs('responsibility-matrix.*');
        $model = $assignments ? ResponsibilityMatrixEntry::class : UncertaintySource::class;
        abort_unless($request->user()->canAny($model::READ), 403);
        $labId = $this->access->activeLabId();
        $canManage = $request->user()->can($model::MANAGE) && ! $request->session()->has('impersonate');

        return Inertia::render($assignments ? 'QMS/Responsibilities' : 'QMS/Uncertainty', [
            'canManage' => $canManage,
            'today' => today()->toDateString(),
            ...($canManage ? ['departments' => Department::query()->orderBy('name')->get(['id', 'name'])] : []),
            ...($assignments ? $this->matrix($labId, $canManage) : $this->uncertainty($labId, $canManage)),
        ]);
    }

    public function save(QualityRegisterRequest $request, ?int $id = null): RedirectResponse
    {
        $model = $request->routeIs('responsibility-matrix.*') ? ResponsibilityMatrixEntry::class : UncertaintySource::class;
        $labId = $this->access->activeLabId();
        $event = $request->isMethod('delete') ? 'archived' : ($id ? 'updated' : 'created');

        DB::transaction(function () use ($request, $id, $model, $labId, $event): void {
            $record = $id === null ? new $model(['lab_id' => $labId])
                : $model::where('lab_id', $labId)->lockForUpdate()->findOrFail($id);
            if ($id !== null && $request->has('revision') && $request->validated('revision') !== $record->revision()) {
                throw ValidationException::withMessages(['revision' => 'O registo mudou entretanto. Reabra a versão actual antes de continuar.']);
            }

            $before = $record->getRawOriginal();
            if ($event === 'archived') {
                abort_unless($record->delete(), 409);
            } else {
                $record->fill($request->safe()->except(['lab_id', 'context_lab_id', 'revision']));
                if ($record->exists && ! $record->isDirty()) {
                    return;
                }
                abort_unless($record->save(), 409);
                $record->refresh();
            }

            $label = $model === ResponsibilityMatrixEntry::class ? 'uma responsabilidade' : 'uma fonte de incerteza';
            $verb = match ($event) {
                'created' => 'Registou',
                'archived' => 'Arquivou',
                'updated' => 'Actualizou',
            };
            ISOActivityLog::recordQualityChange($record, $request->user(), $event, $verb.' '.$label, $before);

            if ($record instanceof UncertaintySource) {
                $touched = array_filter(array_unique([$before['budget_id'] ?? null, $record->budget_id]));
                UncertaintyBudget::query()->where('lab_id', $labId)->whereKey($touched)->lockForUpdate()->get()
                    ->each(fn (UncertaintyBudget $budget) => $budget->reopen($request->user()));
            }
        });

        return back()->with('success', $event === 'archived' ? 'Registo arquivado.' : 'Registo guardado.');
    }

    /** Adds the activities the standard expects and the matrix still lacks, with nobody in them yet. */
    public function starter(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can(ResponsibilityMatrixEntry::MANAGE) && ! $request->session()->has('impersonate'), 403);
        $labId = $this->access->activeLabId();
        $chosen = $request->validate([
            'context_lab_id' => ['required', 'integer', Rule::in([$labId])],
            'clauses' => ['required', 'array', 'min:1'],
            'clauses.*' => ['string', Rule::in(array_map(strval(...), array_keys(ResponsibilityCoverage::CATALOGUE)))],
        ])['clauses'];

        $added = DB::transaction(function () use ($request, $labId, $chosen): int {
            $missing = collect(ResponsibilityCoverage::missing(ResponsibilityMatrixEntry::query()->where('lab_id', $labId)->lockForUpdate()->get()))->whereInStrict('clause', $chosen);
            foreach ($missing as $activity) {
                $entry = ResponsibilityMatrixEntry::query()->create([
                    'lab_id' => $labId, 'clause' => $activity['clause'], 'process_area' => $activity['process_area'],
                    'activity' => $activity['activity'], 'evidence_requirement' => $activity['evidence'], 'is_active' => true,
                ])->refresh();
                ISOActivityLog::recordQualityChange($entry, $request->user(), 'created', 'Registou uma responsabilidade', []);
            }

            return $missing->count();
        });

        return back()->with('success', $added === 1 ? '1 actividade acrescentada.' : $added.' actividades acrescentadas.');
    }

    public function exportPdf(Request $request): HttpResponse
    {
        abort_unless($request->user()->canAny(ResponsibilityMatrixEntry::READ), 403);
        $labId = $this->access->activeLabId();
        $entries = $this->entries($labId)->filter(fn (ResponsibilityMatrixEntry $entry): bool => $entry->state() === 'live');

        return PdfResponse::download(PDF::loadView('PDFs.responsibility-matrix', [
            'entries' => $entries,
            'names' => $this->names($entries),
            'settings' => app(GeneralSettings::class),
        ], [], ['format' => 'A4-L']), 'matriz-de-responsabilidades-'.now()->format('Ymd-His').'.pdf');
    }

    /** @return array<string, mixed> */
    private function matrix(int $labId, bool $canManage): array
    {
        $entries = $this->entries($labId);
        $members = $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name']);
        $memberIds = $members->modelKeys();

        return [
            'entries' => $entries->sortByDesc('id')->values()->map(fn (ResponsibilityMatrixEntry $entry): array => [
                ...$entry->toArray(), 'revision' => $entry->revision(), 'state' => $entry->state(), 'issues' => ResponsibilityCoverage::issues($entry, $memberIds),
            ]),
            'people' => collect($this->names($entries))->map(fn (string $name, int $id): array => ['id' => $id, 'name' => $name, 'member' => in_array($id, $memberIds, true)])->values(),
            'missing' => ResponsibilityCoverage::missing($entries),
            'catalogueSize' => count(ResponsibilityCoverage::CATALOGUE),
            ...($canManage ? ['users' => $members->map->only(['id', 'name'])] : []),
        ];
    }

    /** @return Collection<int, ResponsibilityMatrixEntry> */
    private function entries(int $labId): Collection
    {
        return ResponsibilityMatrixEntry::query()->where('lab_id', $labId)
            ->with(['department:id,name', 'responsibleUser:id,name', 'accountableUser:id,name', 'deputyUser:id,name'])
            ->orderBy('process_area')->orderBy('activity')->orderBy('id')->get();
    }

    /**
     * @param  iterable<ResponsibilityMatrixEntry>  $entries
     * @return array<int, string> names by user id, everyone the matrix mentions
     */
    private function names(iterable $entries): array
    {
        $ids = collect($entries)->flatMap(fn (ResponsibilityMatrixEntry $entry): array => $entry->peopleIds())->unique();

        return User::query()->withTrashed()->whereKey($ids)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> */
    private function uncertainty(int $labId, bool $canManage): array
    {
        $sources = UncertaintySource::query()->where('lab_id', $labId)
            ->with(['department:id,name', 'parameter:id,name,code', 'inventoryItem' => fn (BelongsTo $item) => $item->where('lab_id', $labId)->select('id', 'name', 'code')])
            ->latest()->orderByDesc('id')->get();
        $budgets = UncertaintyBudget::query()->where('lab_id', $labId)->with(['parameter:id,name,code', 'sources', 'approvedBy:id,name'])->latest('updated_at')->orderByDesc('id')->get();
        $budgeted = $budgets->pluck('parameter_id')->filter()->all();

        return [
            'sources' => $sources->map(fn (UncertaintySource $source): array => [...$source->toArray(), 'revision' => $source->revision()]),
            'budgets' => $budgets->map(fn (UncertaintyBudget $budget): array => $budget->card()),
            // Controlled parameters answer for results every day; without a budget those results have no uncertainty.
            'uncovered' => Parameter::query()->whereKeyNot($budgeted)
                ->whereIn('id', ControlChart::query()->where('lab_id', $labId)->where('status', 'active')->whereNotNull('parameter_id')->select('parameter_id'))
                ->orderBy('name')->get(['id', 'name', 'code']),
            'sourceTypes' => UncertaintySource::TYPES,
            'distributions' => UncertaintyBudgetCalculation::DISTRIBUTIONS,
            'expressions' => UncertaintyBudget::EXPRESSIONS,
            ...($canManage ? [
                'parameters' => Parameter::query()->orderBy('name')->get(['id', 'name', 'code']),
                'inventoryItems' => UncertaintyEvidence::equipment($labId),
            ] : []),
        ];
    }
}
