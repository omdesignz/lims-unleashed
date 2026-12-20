<?php

namespace App\Http\Controllers;

use App\Http\Requests\InternalAuditRequest;
use App\Models\AuditCheck;
use App\Models\Department;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\QualityRisk;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\AuditChecklist;
use App\Support\PdfResponse;
use App\Support\QualityRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class InternalAuditController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
    ) {}

    /** The programme of one year: what is planned, what was covered and what is still open. */
    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(InternalAudit::READ), 403);
        $labId = $this->access->activeLabId();
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? today()->year);
        $mine = fn (): Builder => InternalAudit::query()->where('lab_id', $labId);

        $audits = $mine()->where('planned_from', '<=', "{$year}-12-31")->where('planned_until', '>=', "{$year}-01-01")
            ->with(['leadAuditor:id,name', 'department:id,name', 'checks'])->orderBy('planned_from')->orderBy('id')->get();
        // What was found stays on the page until it is dealt with, whichever year it comes from.
        $open = AuditCheck::query()->where('lab_id', $labId)->where('verdict', 'nonconform')->whereHas('audit', fn (Builder $query) => $query->where('status', '!=', InternalAudit::CANCELLED))
            ->with('audit')->orderByDesc('answered_at')->limit(200)->get();
        $linked = $this->nonConformities($labId, $open);
        $open = $open->reject(fn (AuditCheck $check): bool => ($linked[$check->id]['status'] ?? null) === 'closed');
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/Audits', [
            'canManage' => $canManage,
            'labId' => $labId,
            'today' => today()->toDateString(),
            'year' => $year,
            'years' => $mine()->selectRaw('extract(year from planned_from)::int as year')->distinct()->pluck('year')->push(today()->year, $year)->unique()->sortDesc()->values(),
            'audits' => $audits->map($this->card(...)),
            'coverage' => AuditChecklist::coverage(AuditCheck::query()->whereIn('audit_id', $audits->where('status', '!=', InternalAudit::CANCELLED)->modelKeys())->with('audit')->get()),
            'findings' => $open->take(30)->map(fn (AuditCheck $check): array => [
                ...$check->only(['id', 'clause', 'question', 'evidence']), 'reference' => $check->reference(),
                'audit' => ['id' => $check->audit_id, 'title' => $check->audit->title], 'non_conformity' => $linked[$check->id] ?? null,
            ])->values(),
            'counts' => ['late' => $mine()->whereIn('status', InternalAudit::OPEN)->get()->filter->isLate()->count(), 'findings' => $open->count()],
            'clauses' => AuditChecklist::options(),
            'kinds' => InternalAudit::KINDS,
            ...($canManage ? $this->choices($labId) : []),
        ]);
    }

    public function show(Request $request, int $audit): Response
    {
        $audit = $this->find($request, $audit);
        $linked = $this->nonConformities($audit->lab_id, $audit->checks);
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/Audit', [
            'canManage' => $canManage,
            'audit' => [
                ...$this->card($audit), ...$audit->only(['lab_id', 'scope', 'criteria', 'department_id', 'lead_auditor_id', 'auditor_ids', 'auditee_id', 'external_auditor', 'strengths', 'conclusion']),
                'revision' => $audit->revision(), 'auditors' => $this->names($audit->auditor_ids ?? []), 'auditee' => $audit->auditee?->name,
                'started_at' => $audit->started_at?->toIso8601String(), 'closed_at' => $audit->closed_at?->toIso8601String(), 'closed_by' => $audit->closedBy?->name,
            ],
            'checks' => $audit->checks->map(fn (AuditCheck $check): array => [
                ...$check->only(['id', 'position', 'clause', 'question', 'verdict', 'evidence', 'non_conformity_id']),
                'reference' => $check->reference(), 'revision' => $check->revision(), 'family' => AuditChecklist::family($check->clause),
                'non_conformity' => $linked[$check->id] ?? null,
            ]),
            'history' => $audit->recentHistory(),
            'verdicts' => AuditCheck::VERDICTS,
            'kinds' => InternalAudit::KINDS,
            'clauses' => AuditChecklist::options(),
            'canOpenNonConformity' => $request->user()->can('add_occurrences'),
            'canOpenRisk' => $request->user()->can(QualityRisk::MANAGE),
            ...($canManage ? [
                ...$this->choices($audit->lab_id),
                'nonConformities' => VAPNonConformity::query()->where('lab_id', $audit->lab_id)->latest('id')->limit(200)->get(['id', 'nc_number', 'title'])
                    ->map(fn (VAPNonConformity $record): array => ['id' => $record->id, 'name' => $record->title, 'code' => $record->nc_number]),
            ] : []),
        ]);
    }

    public function store(InternalAuditRequest $request): RedirectResponse
    {
        $audit = DB::transaction(function () use ($request): InternalAudit {
            $audit = $this->records->create($request, InternalAudit::class, [...Arr::except($request->values(), 'clauses'), 'created_by_id' => $request->user()->id], 'Planeou a auditoria');
            $this->ask($request, $audit, AuditChecklist::questions($request->validated('clauses') ?? []));

            return $audit;
        });

        return to_route('internal-audits.show', $audit)->with('success', 'Auditoria planeada.');
    }

    public function update(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'updated', 'Alterou a auditoria', function (InternalAudit $audit) use ($request): void {
            $this->ensureOpen($audit);
            $audit->fill($request->values());
        });

        return back()->with('success', 'Auditoria guardada.');
    }

    public function start(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'started', 'Iniciou a auditoria', function (InternalAudit $audit): void {
            $this->ensureOpen($audit);
            if ($audit->lead_auditor_id === null && blank($audit->external_auditor)) {
                throw ValidationException::withMessages(['audit' => 'Indique primeiro quem faz a auditoria.']);
            }
            $audit->fill(['status' => InternalAudit::RUNNING, 'started_at' => $audit->started_at ?? now()]);
        });

        return back()->with('success', 'Auditoria iniciada.');
    }

    public function close(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'closed', 'Encerrou a auditoria', function (InternalAudit $audit) use ($request): void {
            $this->ensureOpen($audit);
            $checks = $audit->checks()->get();
            $linked = $this->nonConformities($audit->lab_id, $checks);
            $unanswered = $checks->whereNull('verdict')->count();
            $loose = $checks->where('verdict', 'nonconform')->reject(fn (AuditCheck $check): bool => isset($linked[$check->id]));
            match (true) {
                $checks->isEmpty() => throw ValidationException::withMessages(['audit' => 'A auditoria não tem nenhuma questão respondida.']),
                $unanswered > 0 => throw ValidationException::withMessages(['audit' => $unanswered === 1 ? 'Falta responder a uma questão.' : "Faltam responder {$unanswered} questões."]),
                $loose->isNotEmpty() => throw ValidationException::withMessages(['audit' => 'Abra ou ligue uma não conformidade para: '.$loose->map->reference()->implode(', ').'.']),
                default => null,
            };
            $audit->fill([...$request->values(), 'status' => InternalAudit::CLOSED, 'started_at' => $audit->started_at ?? now(), 'closed_at' => now(), 'closed_by_id' => $request->user()->id]);
        });

        return back()->with('success', 'Auditoria encerrada.');
    }

    public function cancel(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'cancelled', 'Cancelou a auditoria: '.$request->validated('reason'), function (InternalAudit $audit): void {
            $this->ensureOpen($audit);
            $audit->status = InternalAudit::CANCELLED;
        });

        return back()->with('success', 'Auditoria cancelada.');
    }

    /** A closed or cancelled audit goes back to where it was, and the history says so. */
    public function reopen(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'reopened', 'Reabriu a auditoria', function (InternalAudit $audit): void {
            abort_if(in_array($audit->status, InternalAudit::OPEN, true), 409);
            $audit->fill(['status' => $audit->started_at ? InternalAudit::RUNNING : InternalAudit::PLANNED, 'closed_at' => null, 'closed_by_id' => null]);
        });

        return back()->with('success', 'Auditoria reaberta.');
    }

    /** Only what never started leaves the programme; the rest is cancelled, and stays. */
    public function destroy(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->archive($request, InternalAudit::class, $audit, 'Retirou a auditoria do programa', function (InternalAudit $audit): void {
            if ($audit->status !== InternalAudit::PLANNED) {
                throw ValidationException::withMessages(['audit' => 'A auditoria já começou. Cancele-a para ficar registado porquê.']);
            }
        });

        return to_route('internal-audits.index')->with('success', 'Auditoria retirada do programa.');
    }

    public function starter(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $added = DB::transaction(function () use ($request, $audit): int {
            $audit = $this->lockOpen($audit);
            $known = $audit->checks()->pluck('question')->all();

            return $this->ask($request, $audit, array_filter(AuditChecklist::questions($request->validated('clauses')), fn (array $check): bool => ! in_array($check['question'], $known, true)));
        });

        return back()->with('success', $added === 1 ? '1 questão acrescentada.' : $added.' questões acrescentadas.');
    }

    public function storeCheck(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit): void {
            $audit = $this->lockOpen($audit);
            $this->records->create($request, AuditCheck::class, [...$request->values(), ...$this->answer($request, null), 'audit_id' => $audit->id, 'position' => $this->nextPosition($audit)], 'Acrescentou uma questão à auditoria');
            $this->begin($request, $audit);
        });

        return back()->with('success', 'Questão guardada.');
    }

    public function updateCheck(InternalAuditRequest $request, int $audit, int $check): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit, $check): void {
            $audit = $this->lockOpen($audit);
            $this->records->change($request, AuditCheck::class, $check, 'updated', 'Respondeu a uma questão da auditoria', function (AuditCheck $check) use ($request, $audit): void {
                abort_unless($check->audit_id === $audit->id, 404);
                $answer = $this->answer($request, $check);
                $check->fill([...$request->values(), ...$answer]);
            });
            $this->begin($request, $audit);
        });

        return back()->with('success', 'Questão guardada.');
    }

    public function destroyCheck(InternalAuditRequest $request, int $audit, int $check): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit, $check): void {
            $audit = $this->lockOpen($audit);
            $this->records->archive($request, AuditCheck::class, $check, 'Retirou uma questão da auditoria', fn (AuditCheck $check) => abort_unless($check->audit_id === $audit->id, 404));
        });

        return back()->with('success', 'Questão retirada.');
    }

    public function exportPdf(Request $request, int $audit): HttpResponse
    {
        $audit = $this->find($request, $audit);

        return PdfResponse::download(PDF::loadView('PDFs.internal-audit', [
            'audit' => $audit, 'linked' => $this->nonConformities($audit->lab_id, $audit->checks), 'auditors' => $this->names($audit->auditor_ids ?? []), 'settings' => app(GeneralSettings::class),
        ]), 'auditoria-'.$audit->reference().'-'.now()->format('Ymd-His').'.pdf');
    }

    /** @param iterable<array{clause: string, question: string}> $questions */
    private function ask(InternalAuditRequest $request, InternalAudit $audit, iterable $questions): int
    {
        $position = $this->nextPosition($audit);
        $added = 0;
        foreach ($questions as $question) {
            $this->records->create($request, AuditCheck::class, [...$question, 'audit_id' => $audit->id, 'position' => $position + $added++], 'Acrescentou uma questão à auditoria');
        }

        return $added;
    }

    /** Numbers are never reused, so a reference quoted elsewhere keeps pointing to the same question. */
    private function nextPosition(InternalAudit $audit): int
    {
        return (int) AuditCheck::withTrashed()->where('audit_id', $audit->id)->max('position') + 1;
    }

    /** @return array<string, mixed> Who answered and when, if the answer changed. */
    private function answer(InternalAuditRequest $request, ?AuditCheck $check): array
    {
        $verdict = $request->validated('verdict');
        if ($verdict === null) {
            return ['answered_by_id' => null, 'answered_at' => null];
        }

        return $check?->verdict === $verdict && $check->evidence === $request->validated('evidence') ? [] : ['answered_by_id' => $request->user()->id, 'answered_at' => now()];
    }

    /** The first answer starts the audit. */
    private function begin(InternalAuditRequest $request, InternalAudit $audit): void
    {
        if ($audit->status !== InternalAudit::PLANNED || $request->validated('verdict') === null) {
            return;
        }
        $before = $audit->getRawOriginal();
        $audit->update(['status' => InternalAudit::RUNNING, 'started_at' => now()]);
        ISOActivityLog::recordQualityChange($audit->refresh(), $request->user(), 'started', 'Iniciou a auditoria', $before);
    }

    private function lockOpen(int $id): InternalAudit
    {
        $audit = InternalAudit::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
        $this->ensureOpen($audit);

        return $audit;
    }

    private function ensureOpen(InternalAudit $audit): void
    {
        if (! in_array($audit->status, InternalAudit::OPEN, true)) {
            throw ValidationException::withMessages(['audit' => $audit->status === InternalAudit::CLOSED ? 'A auditoria está encerrada. Reabra-a para a alterar.' : 'A auditoria foi cancelada.']);
        }
    }

    /**
     * The non-conformity of each finding: the one chosen, or the one whose text quotes its reference.
     *
     * @param  Collection<int, AuditCheck>  $checks
     * @return array<int, array<string, mixed>>
     */
    private function nonConformities(int $labId, Collection $checks): array
    {
        $checks = $checks->filter(fn (AuditCheck $check): bool => $check->verdict === 'nonconform' || $check->non_conformity_id !== null);
        if ($checks->isEmpty()) {
            return [];
        }
        $audits = $checks->map(fn (AuditCheck $check): string => explode('.', $check->reference())[0].'.')->unique();
        $records = VAPNonConformity::query()->where('lab_id', $labId)->where(fn (Builder $query) => $query->whereKey($checks->pluck('non_conformity_id')->filter()->all())
            ->orWhere(fn (Builder $quoting) => $audits->each(fn (string $audit) => $quoting->orWhere('description', 'like', '%'.$audit.'%'))))
            ->latest('id')->get(['id', 'nc_number', 'title', 'status', 'verified_at', 'description']);

        return $checks->mapWithKeys(function (AuditCheck $check) use ($records): array {
            $found = $check->non_conformity_id !== null ? $records->find($check->non_conformity_id)
                : $records->first(fn (VAPNonConformity $record): bool => (bool) preg_match('/'.preg_quote($check->reference(), '/').'(?!\d)/', (string) $record->description));

            return [$check->id => $found === null ? null : [...$found->only(['id', 'nc_number', 'title', 'status']), 'is_verified' => $found->verified_at !== null]];
        })->filter()->all();
    }

    /** @return array<string, mixed> */
    private function card(InternalAudit $audit): array
    {
        return [
            ...$audit->only(['id', 'title', 'kind', 'status']), 'reference' => $audit->reference(), 'late' => $audit->isLate(),
            'planned_from' => $audit->planned_from->toDateString(), 'planned_until' => $audit->planned_until->toDateString(),
            'lead' => $audit->leadAuditor?->name ?? $audit->external_auditor, 'department' => $audit->department?->name,
            'answered' => $audit->checks->whereNotNull('verdict')->count(), 'questions' => $audit->checks->count(),
            'tally' => $audit->checks->whereNotNull('verdict')->countBy('verdict'),
        ];
    }

    /** @return array<string, mixed> */
    private function choices(int $labId): array
    {
        return [
            'people' => $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name']),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function names(array $ids): array
    {
        return User::query()->whereKey($ids)->orderBy('name')->pluck('name')->all();
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can(InternalAudit::MANAGE) && ! $request->session()->has('impersonate');
    }

    private function find(Request $request, int $id): InternalAudit
    {
        abort_unless($request->user()->canAny(InternalAudit::READ), 403);

        return InternalAudit::query()->where('lab_id', $this->access->activeLabId())
            ->with(['checks', 'leadAuditor:id,name', 'auditee:id,name', 'department:id,name', 'closedBy:id,name', 'lab:id,name'])->findOrFail($id);
    }
}
