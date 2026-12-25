<?php

namespace App\Http\Controllers;

use App\Actions\RecordAuditFollowUp;
use App\Http\Requests\AuditFollowUpRequest;
use App\Http\Requests\InternalAuditRequest;
use App\Models\AuditCheck;
use App\Models\Department;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\QualityRisk;
use App\Models\User;
use App\Services\AuditFindings;
use App\Services\CompetenceSources;
use App\Services\DocumentQualityLinks;
use App\Services\EquipmentLinks;
use App\Services\ImprovementRegister;
use App\Services\ImprovementSources;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ManagementReviewDecisions;
use App\Services\NonConformityEvidence;
use App\Services\RiskRegister;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\AuditChecklist;
use App\Support\AuditFindingStatus;
use App\Support\PdfResponse;
use App\Support\QualityModuleNotifier;
use App\Support\QualityRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InternalAuditController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
        private readonly AuditFindings $findings,
        private readonly QualityModuleNotifier $notifications,
        private readonly NonConformityEvidence $evidence,
        private readonly LaboratoryWorkflowMutationAccess $mutations,
    ) {}

    /** The programme follows its calendar year; the follow-up queue spans every year. */
    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(InternalAudit::READ), 403);
        $labId = $this->access->activeLabId();
        $filters = $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'queue' => ['nullable', 'in:all,mine,late,link,review,unassigned,actions'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'q' => ['nullable', 'string', 'max:150'],
        ]);
        $year = (int) ($filters['year'] ?? today()->year);
        $mine = fn (): Builder => InternalAudit::query()->where('lab_id', $labId);
        $audits = $mine()->where('planned_from', '<=', "{$year}-12-31")->where('planned_until', '>=', "{$year}-01-01")
            ->with(['leadAuditor:id,name', 'auditee:id,name', 'department:id,name', 'checks' => fn ($query) => $query->where('lab_id', $labId)
                ->select('id', 'audit_id', 'position', 'clause', 'verdict')])->orderBy('planned_from')->orderBy('id')->get();
        $checks = $audits->where('status', '!=', InternalAudit::CANCELLED)
            ->flatMap(fn (InternalAudit $audit) => $audit->checks->each(fn (AuditCheck $check) => $check->setRelation('audit', $audit)));
        $team = User::query()->whereKey($audits->flatMap(fn (InternalAudit $audit): array => $audit->auditor_ids ?? [])->unique()->all())->pluck('name', 'id');
        $canManage = $this->canManage($request);
        $pending = $this->findings->pending($labId, $request->user());
        $queue = $filters['queue'] ?? 'all';
        $term = Str::lower($filters['q'] ?? '');
        $matches = [
            'mine' => fn (array $row): bool => $row['follow_up']['mine'],
            'late' => fn (array $row): bool => $row['follow_up']['late'],
            'link' => fn (array $row): bool => in_array($row['follow_up']['stage'], ['link', 'confirm'], true),
            'review' => fn (array $row): bool => $row['follow_up']['stage'] === 'review',
            'unassigned' => fn (array $row): bool => ! $row['follow_up']['owner_id'],
            'actions' => fn (array $row): bool => in_array($row['follow_up']['stage'], ['investigate', 'implement', 'resolve', 'verify', 'close', 'rework', 'linked'], true),
        ];
        $results = $pending->when(isset($matches[$queue]), fn ($rows) => $rows->filter($matches[$queue]))
            ->when($term !== '', fn ($rows) => $rows->filter(fn (array $row): bool => str_contains(Str::lower(implode(' ', [
                $row['reference'], $row['audit']['title'], $row['question'], $row['clause'], $row['evidence'],
                $row['follow_up']['owner'], $row['follow_up']['next_owner'], $row['non_conformity']['nc_number'] ?? '', $row['non_conformity']['owner'] ?? '',
            ])), $term)));
        $pages = max(1, (int) ceil($results->count() / 20));
        $page = min($pages, (int) ($filters['page'] ?? 1));
        $byAudit = $pending->countBy('audit.id');

        return Inertia::render('QMS/Audits', [
            'canManage' => $canManage, 'labId' => $labId,
            'today' => today()->toDateString(), 'year' => $year,
            'years' => $mine()->selectRaw('extract(year from planned_from)::int as year')->distinct()->pluck('year')->push(today()->year, $year)->unique()->sortDesc()->values(),
            'audits' => $audits->map(fn (InternalAudit $audit): array => [
                ...$this->card($audit), 'pending' => $byAudit->get($audit->id, 0),
                'team' => $team->only($audit->auditor_ids ?? [])->values(), 'auditee' => $audit->auditee?->name,
                'mine' => in_array($request->user()->id, $audit->teamIds(), true) || $audit->auditee_id === $request->user()->id,
            ]),
            'coverage' => AuditChecklist::coverage($checks),
            'findings' => $results->forPage($page, 20)->values(),
            'followUp' => ['canViewCases' => $request->user()->can('view_occurrences'), 'active' => $request->filled('queue') || $term !== '', 'queue' => $queue, 'q' => $filters['q'] ?? '', 'page' => $page, 'pages' => $pages, 'total' => $results->count(),
                'counts' => ['all' => $pending->count(), ...array_map(fn (callable $filter): int => $pending->filter($filter)->count(), $matches)]],
            'counts' => [
                'late' => $audits->filter->isLate()->count(),
                'findings' => $pending->where('verdict', 'nonconform')->where('follow_up.case_closed', false)->count(),
            ],
            'clauses' => AuditChecklist::options(), 'kinds' => InternalAudit::KINDS,
            ...($canManage ? $this->choices($labId) : []),
        ]);
    }

    public function show(Request $request, int $audit): Response
    {
        $audit = $this->find($request, $audit);
        $canManage = $this->canManage($request);
        $canLink = $canManage && $request->user()->can('view_occurrences') && $audit->status !== InternalAudit::CANCELLED;
        $query = $request->validate(['finding' => ['nullable', 'integer', 'min:1'], 'candidate' => ['nullable', 'string', 'max:160']]);
        $selected = $audit->checks->find($query['finding'] ?? null);

        return Inertia::render('QMS/Audit', [
            'canManage' => $canManage,
            'representsArea' => $audit->auditee_id === $request->user()->id,
            'audit' => [
                ...$this->card($audit),
                ...$audit->only(['lab_id', 'scope', 'criteria', 'objectives', 'agenda', 'department_id', 'lead_auditor_id', 'auditor_ids', 'auditee_id', 'external_auditor', 'strengths', 'conclusion']),
                'revision' => $audit->revision(), 'auditors' => $this->names($audit->auditor_ids ?? []), 'auditee' => $audit->auditee?->name,
                'started_at' => $audit->started_at?->toIso8601String(), 'closed_at' => $audit->closed_at?->toIso8601String(), 'closed_by' => $audit->closedBy?->name,
            ],
            'checks' => fn () => $this->checklist($audit, $request),
            'linkedImprovements' => fn () => app(ImprovementRegister::class)->related($request->user(), $audit->lab_id, 'audit_check', $audit->checks->modelKeys()),
            'qualityDocuments' => fn () => app(DocumentQualityLinks::class)->panel($request->user(), $audit->lab_id, 'audit', $audit->id),
            'findingEquipment' => fn () => app(EquipmentLinks::class)->panels($request->user(), $audit->lab_id, 'audit_check', $audit->checks->modelKeys()),
            'findingTraining' => fn () => app(CompetenceSources::class)->panels($request->user(), $audit->lab_id, 'audit_check', $audit->checks->modelKeys()),
            'findingDocuments' => fn () => app(DocumentQualityLinks::class)->panels($request->user(), $audit->lab_id, 'audit_check', $audit->checks->modelKeys()),
            'linkedRisks' => fn () => app(RiskRegister::class)->related($request->user(), $audit->lab_id, 'audit_check', $audit->checks->modelKeys()),
            'reviewDecisions' => fn () => app(ManagementReviewDecisions::class)->forSource($request->user(), $audit->lab_id, 'audit_check', $audit->checks->modelKeys()),
            'selectedFinding' => $selected?->isFinding() ? $selected->id : null,
            'history' => fn () => $audit->recentHistory(),
            'previousReports' => fn () => $audit->previousReports(),
            'verdicts' => AuditCheck::VERDICTS, 'kinds' => InternalAudit::KINDS, 'clauses' => AuditChecklist::options(),
            'canLink' => $canLink, 'canOpenNonConformity' => $canLink && $request->user()->can('add_occurrences'),
            'canOpenRisk' => $request->user()->can(QualityRisk::MANAGE) && ! $request->session()->has('impersonate'),
            ...($canManage ? $this->choices($audit->lab_id) : []),
            'nonConformities' => $canLink ? fn () => $this->findings->candidates($audit->lab_id, $query['candidate'] ?? null) : [],
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function checklist(InternalAudit $audit, Request $request): Collection
    {
        $linked = $this->findings->linked($audit->lab_id, $audit->checks, true);
        $user = $request->user();

        $protected = [...EquipmentLinks::linkedIds($audit->lab_id, 'audit_check', $audit->checks->modelKeys()), ...DocumentQualityLinks::linkedIds($audit->lab_id, 'audit_check', $audit->checks->modelKeys()), ...CompetenceSources::linkedIds($audit->lab_id, 'audit_check', $audit->checks->modelKeys())];
        $improvements = DB::table('quality_improvement_links')->where('lab_id', $audit->lab_id)->where('source_type', 'audit_check')
            ->whereIn('source_id', $audit->checks->modelKeys())->pluck('source_id')->flip();

        return $audit->checks->map(function (AuditCheck $check) use ($linked, $user, $request, $improvements, $protected): array {
            $case = $linked[$check->id] ?? null;

            return [
                ...$check->only(['id', 'position', 'clause', 'question', 'verdict', 'evidence']),
                'files' => $check->fileLinks($check->evidence_files ?? []),
                'answered_by' => $check->answeredBy?->name, 'answered_at' => $check->answered_at?->toIso8601String(),
                'reference' => $check->reference(), 'revision' => $check->revision(), 'family' => AuditChecklist::family($check->clause),
                'protected' => $check->hasFollowUp() || $improvements->has($check->id) || in_array($check->id, $protected, true), 'can_note' => ! $request->session()->has('impersonate') && $check->follow_up_owner_id === $user->id,
                'non_conformity' => AuditFindingStatus::card($check, $case, $user, true),
                'follow_up' => $check->isFinding() ? AuditFindingStatus::describe($check, $case, $user, true) : null,
            ];
        });
    }

    public function followUp(AuditFollowUpRequest $request, int $audit, int $check, RecordAuditFollowUp $followUp): RedirectResponse
    {
        $finding = $followUp->execute($request, $audit, $check);
        if ($request->validated('operation') === 'plan') {
            rescue(fn () => $this->notifications->notifyAuditFollowUp($finding));
        }

        return to_route('internal-audits.show', [$audit, 'finding' => $check]);
    }

    public function store(InternalAuditRequest $request): RedirectResponse
    {
        $audit = DB::transaction(function () use ($request): InternalAudit {
            $questions = collect();
            $description = 'Planeou a auditoria';
            if ($request->filled('copy_from')) {
                $previous = InternalAudit::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()
                    ->with('checks')->findOrFail($request->integer('copy_from'));
                if ($previous->status === InternalAudit::CANCELLED || $previous->revision() !== $request->validated('copy_revision')) {
                    throw ValidationException::withMessages(['copy_from' => 'A lista original mudou. Reveja a auditoria antes de a repetir.']);
                }
                $questions = $previous->checks->map(fn (AuditCheck $check): array => $check->only(['clause', 'question']));
                $description .= ' a partir de '.$previous->reference();
            }
            $audit = $this->records->create($request, InternalAudit::class, [
                ...Arr::except($request->values(), ['clauses', 'copy_from', 'copy_revision']), 'created_by_id' => $request->user()->id,
            ], $description);
            $starter = collect(AuditChecklist::questions($request->validated('clauses') ?? []))->whereNotIn('question', $questions->pluck('question'));
            $this->ask($request, $audit, $questions->concat($starter));

            return $audit;
        });

        rescue(fn () => $this->notifications->notifyAuditTeam($audit));

        return to_route('internal-audits.show', $audit)->with('success', 'Auditoria planeada.');
    }

    public function update(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $scheduled = false;
        $audit = $this->records->change($request, InternalAudit::class, $audit, 'updated', 'Alterou a auditoria', function (InternalAudit $audit) use ($request, &$scheduled): void {
            $this->ensureOpen($audit);
            $audit->fill($request->values());
            if ($audit->isDirty('auditee_id') && $audit->auditee_id && $audit->checks()->where('answered_by_id', $audit->auditee_id)->exists()) {
                throw ValidationException::withMessages(['auditee_id' => 'Esta pessoa já avaliou questões nesta auditoria.']);
            }
            $scheduled = $audit->isDirty(['planned_from', 'planned_until', 'lead_auditor_id', 'auditor_ids']);
            if ($audit->status === InternalAudit::RUNNING) {
                $this->ensureLead($audit);
            }
        });

        if ($scheduled) {
            rescue(fn () => $this->notifications->notifyAuditTeam($audit));
        }

        return back()->with('success', 'Auditoria guardada.');
    }

    public function start(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'started', 'Iniciou a auditoria', function (InternalAudit $audit) use ($request): void {
            $this->ensureOpen($audit);
            $audit->ensureIndependent($request->user());
            $this->ensureLead($audit);
            $audit->fill(['status' => InternalAudit::RUNNING, 'started_at' => $audit->started_at ?? now()]);
        });

        return back();
    }

    public function close(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'closed', 'Encerrou a auditoria', function (InternalAudit $audit) use ($request): void {
            $this->ensureOpen($audit);
            $audit->ensureIndependent($request->user());
            $this->ensureLead($audit);
            $checks = $audit->checks()->where('lab_id', $audit->lab_id)->get();
            $linked = $this->findings->linked($audit->lab_id, $checks);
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

        return back();
    }

    public function cancel(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->change($request, InternalAudit::class, $audit, 'cancelled', 'Cancelou a auditoria: '.$request->validated('reason'), function (InternalAudit $audit): void {
            $this->ensureOpen($audit);
            if ($audit->checks()->whereIn('verdict', AuditCheck::FINDINGS)->exists()) {
                throw ValidationException::withMessages(['audit' => 'Há constatações registadas. Conclua o relatório para manter o seguimento.']);
            }
            $audit->status = InternalAudit::CANCELLED;
        });

        return back()->with('success', 'Auditoria cancelada.');
    }

    /** A closed or cancelled audit goes back to where it was, and the history says so. */
    public function reopen(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $description = 'Reabriu a auditoria'.($request->filled('reason') ? ' · '.$request->validated('reason') : '');
        $this->records->change($request, InternalAudit::class, $audit, 'reopened', $description, function (InternalAudit $audit) use ($request): void {
            abort_if(in_array($audit->status, InternalAudit::OPEN, true), 409);
            if ($audit->status === InternalAudit::CLOSED) {
                $audit->ensureIndependent($request->user());
                if (blank($request->validated('reason'))) {
                    throw ValidationException::withMessages(['reason' => 'Indique o motivo da revisão do relatório.']);
                }
            }
            $audit->fill(['status' => $audit->started_at ? InternalAudit::RUNNING : InternalAudit::PLANNED, 'closed_at' => null, 'closed_by_id' => null]);
        });

        return back()->with('success', 'Auditoria reaberta.');
    }

    /** Only what never started leaves the programme; the rest is cancelled, and stays. */
    public function destroy(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $this->records->archive($request, InternalAudit::class, $audit, 'Retirou a auditoria do programa', function (InternalAudit $audit): void {
            if (DocumentQualityLinks::linkedIds($audit->lab_id, 'audit', [$audit->id])) {
                throw ValidationException::withMessages(['audit' => 'Há documentos associados. Cancele a auditoria para preservar o histórico.']);
            }
            if ($audit->status !== InternalAudit::PLANNED) {
                throw ValidationException::withMessages(['audit' => 'A auditoria já começou. Cancele-a para ficar registado porquê.']);
            }
        });

        return to_route('internal-audits.index')->with('success', 'Auditoria retirada do programa.');
    }

    public function starter(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        $added = DB::transaction(function () use ($request, $audit): int {
            $audit = $this->lockOpen($request, $audit);
            $known = $audit->checks()->pluck('question')->all();

            return $this->ask($request, $audit, array_filter(AuditChecklist::questions($request->validated('clauses')), fn (array $check): bool => ! in_array($check['question'], $known, true)));
        });

        return back()->with('success', $added === 1 ? '1 questão acrescentada.' : $added.' questões acrescentadas.');
    }

    public function storeCheck(InternalAuditRequest $request, int $audit): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit): void {
            $audit = $this->lockOpen($request, $audit);
            $this->records->create($request, AuditCheck::class, [...Arr::except($request->values(), ['attachment_files', 'non_conformity_id']), ...$this->answer($request, null), 'audit_id' => $audit->id, 'position' => $this->nextPosition($audit)], 'Acrescentou uma questão à auditoria');
            $this->begin($request, $audit);
        });

        return back();
    }

    public function updateCheck(InternalAuditRequest $request, int $audit, int $check): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit, $check): void {
            $this->mutations->operator($request->user()->id, $request->integer('context_lab_id'), InternalAudit::MANAGE);
            $audit = $this->lockOpen($request, $audit);
            $this->records->change($request, AuditCheck::class, $check, 'updated', 'Respondeu a uma questão da auditoria', function (AuditCheck $check) use ($request, $audit): void {
                abort_unless($check->audit_id === $audit->id, 404);
                if ($check->hasFollowUp() || EquipmentLinks::linkedIds($audit->lab_id, 'audit_check', [$check->id]) || CompetenceSources::linkedIds($audit->lab_id, 'audit_check', [$check->id]) || DocumentQualityLinks::linkedIds($audit->lab_id, 'audit_check', [$check->id]) || ImprovementSources::linked($audit->lab_id, 'audit_check', $check->id)) {
                    throw ValidationException::withMessages(['audit' => 'A resposta já tem seguimento. Registe novos elementos no histórico da constatação.']);
                }
                $answer = $this->answer($request, $check);
                if ($check->evidence_files && (! $request->filled('verdict') || $check->question !== $request->validated('question') || $check->clause !== $request->validated('clause'))) {
                    throw ValidationException::withMessages(['audit' => 'A questão já tem documentos de suporte. Conserve o enunciado e a resposta.']);
                }
                $check->fill([...Arr::except($request->values(), ['attachment_files', 'non_conformity_id']), ...$answer]);
                $files = $this->evidence->add($check, $request->validated('attachment_files') ?? []);
                if ($files) {
                    $check->evidence_files = [...($check->evidence_files ?? []), ...$files];
                }
            });
            $this->begin($request, $audit);
            $this->mutations->operator($request->user()->id, $audit->lab_id, InternalAudit::MANAGE);
        });

        return back();
    }

    public function destroyCheck(InternalAuditRequest $request, int $audit, int $check): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit, $check): void {
            $audit = $this->lockOpen($request, $audit);
            $this->records->archive($request, AuditCheck::class, $check, 'Retirou uma questão da auditoria', function (AuditCheck $check) use ($audit): void {
                abort_unless($check->audit_id === $audit->id, 404);
                if ($check->verdict !== null || $check->evidence_files || $check->hasFollowUp()) {
                    throw ValidationException::withMessages(['audit' => 'Uma questão respondida faz parte do registo da auditoria.']);
                }
            });
        });

        return back()->with('success', 'Questão retirada.');
    }

    public function downloadEvidence(Request $request, int $audit, int $check, int $media): StreamedResponse
    {
        abort_unless($request->user()->canAny(InternalAudit::READ), 403);
        $labId = $this->access->activeLabId();
        $check = AuditCheck::query()->where('lab_id', $labId)->where('audit_id', $audit)
            ->whereHas('audit', fn (Builder $query) => $query->where('lab_id', $labId))->findOrFail($check);
        $manifest = collect($check->evidence_files)->concat(collect($check->follow_up_history)->flatMap(fn (array $event): array => $event['files'] ?? []));

        return $this->evidence->download($check, $manifest, $media);
    }

    public function exportPdf(Request $request, int $audit): HttpResponse
    {
        $audit = $this->find($request, $audit);

        return PdfResponse::download(PDF::loadView('PDFs.internal-audit', [
            'audit' => $audit, 'previousReports' => $audit->previousReports(), 'rows' => $this->checklist($audit, $request)->keyBy('id'), 'auditors' => $this->names($audit->auditor_ids ?? []), 'settings' => app(GeneralSettings::class),
        ]), 'auditoria-'.$audit->reference().'-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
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
        $this->ensureLead($audit);
        $before = $audit->getRawOriginal();
        $audit->update(['status' => InternalAudit::RUNNING, 'started_at' => now()]);
        ISOActivityLog::recordQualityChange($audit->refresh(), $request->user(), 'started', 'Iniciou a auditoria', $before);
    }

    private function lockOpen(InternalAuditRequest $request, int $id): InternalAudit
    {
        $audit = InternalAudit::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
        $this->ensureOpen($audit);
        $audit->ensureIndependent($request->user());

        return $audit;
    }

    private function ensureOpen(InternalAudit $audit): void
    {
        if (! in_array($audit->status, InternalAudit::OPEN, true)) {
            throw ValidationException::withMessages(['audit' => $audit->status === InternalAudit::CLOSED ? 'A auditoria está encerrada. Reabra-a para a alterar.' : 'A auditoria foi cancelada.']);
        }
    }

    private function ensureLead(InternalAudit $audit): void
    {
        if ($audit->kind === 'external' ? blank($audit->external_auditor) :
            ! $this->ownership->eligibleUsers($audit->lab_id)->whereKey($audit->lead_auditor_id)->exists()) {
            throw ValidationException::withMessages(['audit' => 'Indique primeiro quem faz a auditoria.']);
        }
    }

    /** @return array<string, mixed> */
    private function card(InternalAudit $audit): array
    {
        return [
            ...$audit->only(['id', 'title', 'kind', 'status']), 'reference' => $audit->reference(), 'late' => $audit->isLate(),
            'planned_from' => $audit->planned_from->toDateString(), 'planned_until' => $audit->planned_until->toDateString(),
            'lead' => $audit->kind === 'external' ? $audit->external_auditor : $audit->leadAuditor?->name, 'department' => $audit->department?->name,
            'answered' => $audit->checks->whereNotNull('verdict')->count(), 'questions' => $audit->checks->count(),
            'tally' => $audit->checks->whereNotNull('verdict')->countBy('verdict'),
        ];
    }

    /** @return array<string, mixed> */
    private function choices(int $labId): array
    {
        return [
            'people' => fn () => $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name']),
            'reviewers' => fn () => $this->ownership->eligibleUsers($labId)->with(['roles.permissions', 'permissions'])->orderBy('name')
                ->get(['id', 'name'])->filter(fn (User $user): bool => $user->canAny(InternalAudit::READ))->map(fn (User $user): array => $user->only('id', 'name'))->values(),
            'schedule' => fn () => InternalAudit::query()->where('lab_id', $labId)->whereIn('status', InternalAudit::OPEN)
                ->get(['id', 'title', 'planned_from', 'planned_until', 'lead_auditor_id', 'auditee_id', 'auditor_ids']),
            'departments' => fn () => Department::query()->orderBy('name')->get(['id', 'name']),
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
            ->with(['checks' => fn ($query) => $query->where('lab_id', $this->access->activeLabId())->with(['answeredBy:id,name', 'followUpOwner:id,name']), 'leadAuditor:id,name', 'auditee:id,name', 'department:id,name', 'closedBy:id,name', 'lab:id,name'])->findOrFail($id);
    }
}
