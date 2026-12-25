<?php

namespace App\Support;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\CompetencePlan;
use App\Models\ControlChart;
use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\EnvironmentalPlan;
use App\Models\InternalAudit;
use App\Models\InventoryItem;
use App\Models\InventorySupplierAssessment;
use App\Models\MaintenanceTask;
use App\Models\ManagementReview;
use App\Models\MethodValidation;
use App\Models\Occurrence;
use App\Models\ProficiencyTest;
use App\Models\QualityImprovement;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPNonConformity;
use App\Services\AuditFindings;
use App\Services\CalibrationTraceUsage;
use App\Services\DocumentQualityLinks;
use App\Services\ImprovementRegister;
use App\Services\InventoryLotRegister;
use App\Services\ManagementReviewDecisions;
use App\Services\MethodValidationRegister;
use App\Services\ObjectiveRegister;
use App\Services\ProficiencyCoverage;
use App\Services\ProficiencyFollowUp;
use App\Services\RiskRegister;
use App\Services\SatisfactionRegister;
use App\Services\SupplierConnections;
use App\Services\UncertaintyBudgetWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What the quality tools are waiting for, in one list, and how much each of them holds. Only what the reader may open. */
final class QualityAgenda
{
    /** How far ahead a date starts to matter. */
    private const DAYS = 45;

    public function __construct(private readonly ObjectiveRegister $objectiveRegister, private readonly NonConformityQuery $cases, private readonly AuditFindings $findings, private readonly ManagementReviewDecisions $decisions, private readonly RiskRegister $riskRegister) {}

    /** @return array{agenda:list<array<string,mixed>>,counts:array<string,int>} */
    public function workspace(User $user, int $labId): array
    {
        $open = $this->riskRegister->rows($user, $labId)->where('status', 'open');

        $improvements = app(ImprovementRegister::class)->rows($user, $labId)->where('open', true);

        $methods = $user->canAny(MethodValidation::READ) ? app(MethodValidationRegister::class)->cards($labId) : collect();

        $canReadBudgets = $user->canAny(UncertaintyBudget::READ);
        $budgets = $canReadBudgets ? $this->budgetReviews($labId) : collect();

        return ['agenda' => $this->items($user, $labId, $open, $improvements, $methods, $budgets), 'counts' => [
            'budgets' => $budgets->where('released', true)->count(),
            'validations' => $methods->where('stage', 'approved')->count(),
            ...$this->counts($labId, $open, $user), 'improvements' => $improvements->count(),
        ]];
    }

    /** @return list<array{tool: string, reference: ?string, title: string, note: string, due: ?string, url: string}> */
    public function items(User $user, int $labId, ?Collection $open = null, ?Collection $improvements = null, ?Collection $methods = null, ?Collection $budgets = null): array
    {
        $limit = today()->addDays(self::DAYS)->toDateString();

        return collect()
            ->concat($this->documents($user, $labId, $limit))
            ->concat($this->lots($user, $labId, $limit))
            ->concat($user->can('view_isuppliers') ? $this->suppliers($labId, $limit) : [])
            ->concat($user->can('view_calibrations') ? $this->references($labId, $limit) : [])
            ->concat($user->can('view_temperatures') ? $this->environment($labId) : [])
            ->concat($user->can('view_iequipments') ? $this->equipment($labId, $limit) : [])
            ->concat($user->can('view_maintenance_tasks') ? $this->maintenance($labId, $limit) : [])
            ->concat(CompetencePlan::query()->visibleTo($user, $labId)->inTraining()
                ->where(fn ($query) => $query->where('due_on', '<=', $limit)->orWhere(fn ($session) => $session
                    ->where('status', 'planned')->where('scheduled_on', '<=', $limit)))
                ->with('trainee:id,name')->orderByRaw("case when status = 'planned' then scheduled_on else due_on end")->orderBy('id')->limit(30)
                ->get(['id', 'user_id', 'status', 'scheduled_on', 'due_on', 'capability'])->map(fn (CompetencePlan $plan): array => $this->item(
                    'competence', $plan->reference(), $plan->label(), $plan->trainee?->name.' · '.CompetencePlan::STAGES[$plan->status],
                    ($plan->status === 'planned' ? $plan->scheduled_on : $plan->due_on)?->toDateString(), $plan->url()
                )))
            ->concat($user->canAny(InternalAudit::READ) ? $this->audits($labId, $limit) : [])
            ->concat($user->canAny(InternalAudit::READ) ? $this->followUp($user, $labId, $limit) : [])
            ->concat($user->canAny(QualityRisk::READ) ? $this->risks($open ?? $this->riskRegister->rows($user, $labId)->where('status', 'open'), $limit) : [])
            ->concat($user->canAny(QualityObjective::READ) ? $this->objectives($user, $labId) : [])
            ->concat($user->canAny(MethodValidation::READ) ? $this->validations($methods ?? app(MethodValidationRegister::class)->cards($labId), $limit) : [])
            ->concat($user->canAny(UncertaintyBudget::READ) ? ($budgets ?? $this->budgetReviews($labId))->pluck('item')->filter()->sortBy('due')->take(30) : [])
            ->concat($user->can('view_proficiency_tests') ? $this->rounds($labId, $limit) : [])
            ->concat($user->canAny(QualityImprovement::READ) ? ($improvements ?? app(ImprovementRegister::class)->rows($user, $labId))
                ->filter(fn (array $row): bool => $row['open'] && ($row['blocked'] || $row['stage'] === 'recheck' || $row['deadline'] <= $limit))
                ->take(30)->map(fn (array $row): array => $this->item('improvements', $row['reference'], $row['title'],
                    $row['label'].' · '.($row['assigned'] ?? 'Sem responsável').($row['blocked'] ? ' · Com impedimentos' : ''), $row['deadline'], $row['url'])) : [])
            ->concat($user->can('view_ratings') ? app(SatisfactionRegister::class)->sources($labId)
                ->filter(fn (array $row): bool => ! $row['deadline'] || $row['deadline'] <= $limit || $row['low'])
                ->take(30)->map(fn (array $row): array => $this->item('ratings', $row['reference'], $row['title'],
                    $row['state'].' · '.($row['owner'] ?? 'Sem responsável'), $row['deadline'], $row['url'])) : [])
            ->concat($user->can('view_occurrences') ? app(ComplaintQuery::class)->pending($user, $labId)
                ->filter(fn (array $row): bool => ! $row['deadline'] || $row['deadline'] <= $limit || $row['critical'] || $row['review'])
                ->take(30)->map(fn (array $row): array => $this->item('complaints', $row['reference'], $row['title'],
                    $row['state'].' · '.($row['owner'] ?? 'Sem responsável'), $row['deadline'], $row['url'])) : [])
            ->concat($user->can('view_occurrences') ? $this->nonConformities($labId, $limit) : [])
            ->concat($user->can('view_occurrences') ? $this->reviews($user, $labId, $limit) : [])
            ->concat($user->can('view_occurrences') ? $this->interventions($user, $labId, $limit) : [])
            ->values()->all();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function documents(User $user, int $labId, string $limit): Collection
    {
        $assigned = VAPFile::query()->where('lab_id', $labId)->where('type', 'file')->visibleTo($user)
            ->where(fn (Builder $query) => $query->where(fn (Builder $task) => $task->assignedReview($user))
                ->orWhere(fn (Builder $decision) => $decision->awaitingApproval($user))
                ->orWhere(fn (Builder $reading) => $reading->unreadBy($user)))
            ->with(['versions', 'permissions', 'tasks' => fn ($tasks) => $tasks->where('assigned_to', $user->id)
                ->where('type', 'review')->whereNull('cancelled_at')->whereIn('status', ['pending', 'in_progress'])])
            ->get();
        $copies = $assigned->isEmpty() ? collect() : DB::table('v_file_distributions')->where('user_id', $user->id)
            ->whereIn('file_id', $assigned->modelKeys())->whereNull('withdrawn_at')->pluck('due_on', 'version_id');
        $unread = $assigned->isEmpty() ? collect() : VAPFile::query()->whereKey($assigned->modelKeys())->unreadBy($user)->pluck('id');
        $approvals = $assigned->isEmpty() ? collect() : VAPFile::query()->whereKey($assigned->modelKeys())->awaitingApproval($user)->pluck('id');
        $items = collect();
        foreach ($assigned as $file) {
            $version = $file->versions->firstWhere('revision_code', $file->revision_code);
            $task = $file->tasks->where('version_id', $version?->id)->firstWhere('review_round', $version?->review_round);
            if ($version && $file->status === 'in_review' && ($task || $approvals->contains($file->id))) {
                $items->push($this->item('documents', $file->document_number, $file->name,
                    ($task ? 'Dar parecer sobre ' : 'Decidir aprovação de ').$version->revision_code, $task?->due_date?->toDateString(),
                    route('file-manager.show', [$file, 'version' => $version->id])));
            }
            if ($unread->contains($file->id) && ($issued = $file->versionInForce())) {
                $items->push($this->item('documents', data_get($issued->issue, 'document_number', $file->document_number),
                    $issued->issue['name'] ?? $file->name, 'Confirmar leitura de '.$issued->revision_code, $copies->get($issued->id),
                    route('file-manager.show', [$file, 'version' => $issued->id])));
            }
        }

        return $items->concat(app(DocumentQualityLinks::class)->requests($user, $labId)
            ->map(fn (object $row): array => $this->item('documents', $row->document_number, $row->name,
                ($row->purpose === 'create' ? 'Concluir a emissão · ' : 'Responder ao pedido de revisão · ').DocumentQualityLinks::TYPES[$row->source_type], $row->due_on, route('file-manager.show', $row->file_id))))
            ->filter(fn (array $row): bool => ! $row['due'] || $row['due'] <= $limit)->sortBy('due')->take(30)->values();
    }

    /** @return array<string, int> */
    private function counts(int $labId, Collection $open, User $user): array
    {
        return [
            'audits' => InternalAudit::query()->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED)->where('planned_from', '<=', today()->endOfYear()->toDateString())->where('planned_until', '>=', today()->startOfYear()->toDateString())->count(),
            'risks' => $open->count(),
            'impartiality' => $open->where('area', 'impartiality')->count(),
            'objectives' => QualityObjective::query()->where('lab_id', $labId)->where('status', 'active')->count(),
            'charts' => ControlChart::query()->where('lab_id', $labId)->where('status', 'active')->count(),
            'rounds' => ProficiencyTest::query()->where('lab_id', $labId)->where('status', '!=', 'closed')->count(),
            'standards' => $user->can('view_calibrations') ? CalibrationStandard::query()->where('lab_id', $labId)->where('status', 'active')->count() : 0,
            'occurrences' => Occurrence::query()->where('lab_id', $labId)->whereNull('date_resolved')->whereNull('date_closed')->count(),
            'reviews' => ManagementReview::query()->where('lab_id', $labId)->count(),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function audits(int $labId, string $limit): Collection
    {
        return InternalAudit::query()->where('lab_id', $labId)->whereIn('status', InternalAudit::OPEN)->where('planned_from', '<=', $limit)->with('leadAuditor:id,name')->orderBy('planned_until')->limit(30)->get()
            ->map(function (InternalAudit $audit): array {
                $waiting = $audit->status === InternalAudit::PLANNED;

                return $this->item('audits', $audit->reference(), $audit->title, ($waiting ? 'Auditoria por iniciar' : 'Auditoria a decorrer').', '.($audit->leadAuditor?->name ?? $audit->external_auditor ?? 'sem auditor'),
                    ($waiting && ! $audit->isLate() ? $audit->planned_from : $audit->planned_until)->toDateString(), route('internal-audits.show', $audit));
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function followUp(User $user, int $labId, string $limit): Collection
    {
        return $this->findings->pending($labId, $user)
            ->filter(fn (array $row): bool => ! $row['follow_up']['next_due'] || $row['follow_up']['next_due'] <= $limit)
            ->take(30)->map(fn (array $row): array => $this->item('audits', $row['reference'], $row['audit']['title'],
                ($row['follow_up']['next_label'] ?? $row['follow_up']['label']).' · '.($row['follow_up']['next_owner'] ?? $row['follow_up']['owner'] ?? 'sem responsável'),
                $row['follow_up']['next_due'], route('internal-audits.show', [$row['audit']['id'], 'finding' => $row['id']])));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function risks(Collection $open, string $limit): Collection
    {
        return $open->map(function (array $row) use ($limit): ?array {
            $urgent = match (true) {
                $row['outdated'] => 'A origem mudou. Rever a conclusão',
                $row['stage'] === 'rework' => 'Tratamento sem eficácia',
                $row['stage'] === 'assess' => 'Fazer a primeira avaliação',
                in_array('no_plan', $row['issues'], true) => 'Risco alto sem tratamento definido',
                $row['stage'] === 'disposition' => 'Rever a decisão',
                default => null,
            };
            $due = $row['deadline'];
            if (! $urgent && (! $due || $due > $limit)) {
                return null;
            }
            $note = $urgent ?? match ($row['task']) {
                'verify' => $row['blocked'] ? 'Verificar pendências na origem' : 'Verificar eficácia',
                'measure' => 'Concluir medida', 'implement' => 'Concluir o tratamento',
                default => 'Avaliar de novo',
            };
            $person = match (true) {
                $row['task'] === 'verify', $row['stage'] === 'disposition', $row['outdated'] => $row['reviewer'] ?? 'Gestor de riscos',
                $row['task'] === 'measure' => $row['measure_owner'],
                default => $row['owner'],
            };

            return $this->item('risks', $row['reference'], $row['title'], $note.($person ? ' · '.$person : ''),
                $urgent && (! $due || $due > $limit) ? null : $due, $row['url']);
        })->filter()->sortBy('due')->take(30)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function objectives(User $reader, int $labId): Collection
    {
        return $this->objectiveRegister->rows($reader, $labId)->filter(fn (array $row): bool => $row['reopen'] || $row['pending'] || $row['missing'] || in_array($row['stage'], ['unassigned', 'done'], true)
        )->map(function (array $row): array {
            $note = $row['label'];
            if ($row['pending'] + $row['missing'] > 1) {
                $note .= ' · '.($row['pending'] + $row['missing']).' períodos pendentes';
            }
            if ($row['assigned']) {
                $note .= ' · '.$row['assigned'];
            }

            return $this->item('objectives', $row['reference'], $row['title'], $note, $row['reopen'] ? null : $row['deadline'],
                route('quality-objectives.show', [$row['id'], 'period' => $row['focus']]));
        })->sortBy('due')->take(30)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function validations(Collection $methods, string $limit): Collection
    {
        return $methods->map(function (array $method) use ($limit): ?array {
            $stage = $method['stage'];
            $due = $method['status'] === MethodValidation::APPROVED ? $method['review_due_at'] : $method['plan_due_at'];
            if (! in_array($stage, ['submitted', 'returned', 'failed', 'review'], true) && (! $due || $due > $limit)) {
                return null;
            }
            $note = match ($stage) {
                'submitted' => $method['attention'] ? 'Rever a evidência antes da decisão' : 'Decidir sobre a aprovação do método',
                'failed' => 'Investigar resultados fora do critério',
                'returned' => 'Corrigir e voltar a submeter o estudo',
                'running' => $method['attention'] ? 'Concluir a avaliação' : 'Submeter para revisão',
                'draft' => 'Confirmar o plano do estudo',
                'review' => $method['attention'] ? 'Rever as evidências do método aprovado' : 'Rever o estudo do método',
                default => 'Rever o estudo do método',
            };

            return $this->item('validations', $method['reference'], $method['title'], $note, $due, route('method-validations.show', $method['id']));
        })->filter()->sortBy('due')->take(30)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function budgetReviews(int $labId): Collection
    {
        $workflow = app(UncertaintyBudgetWorkflow::class);
        $limit = today()->addDays(self::DAYS)->toDateString();

        return UncertaintyBudget::where('lab_id', $labId)
            ->where(fn (Builder $query) => $query->whereNotNull('approved_at')->orWhere('review_due_at', '<=', $limit)
                ->orWhereIn('status', [UncertaintyBudget::SUBMITTED, UncertaintyBudget::RETURNED]))
            ->with(['sources' => fn ($rows) => $rows->where('lab_id', $labId)])->orderBy('id')->get()
            ->map(function (UncertaintyBudget $budget) use ($workflow, $limit): array {
                $release = $workflow->release($budget);
                $due = $release['due'];
                $note = match (true) {
                    $budget->status === UncertaintyBudget::SUBMITTED => 'Decidir sobre o orçamento submetido',
                    $budget->status === UncertaintyBudget::RETURNED => 'Corrigir e voltar a submeter o orçamento',
                    (bool) $budget->withdrawal => 'Orçamento suspenso · Rever a decisão',
                    $release['method_review'] => 'Orçamento suspenso · Rever o estudo de origem',
                    $release['control_review'] => 'Orçamento suspenso · Rever o controlo interno',
                    $due && $due <= $limit => 'Rever o orçamento de incerteza',
                    $budget->approved_at && $release['issue'] => $release['issue'],
                    default => null,
                };

                return [
                    'released' => $release['issue'] === null,
                    'item' => $note ? $this->item('budgets', $budget->reference(), $budget->title, $note,
                        $budget->status === UncertaintyBudget::SUBMITTED ? null : $due, route('uncertainty-budgets.show', $budget)) : null,
                ];
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rounds(int $labId, string $limit): Collection
    {
        $rounds = ProficiencyTest::query()->where('lab_id', $labId)->where('status', '!=', 'closed')->orderByRaw(ProficiencyTest::DEADLINE_SQL)
            ->with('findings.nonConformity')->limit(100)->get();
        // A result already in a non-conformity is chased by the non-conformity.
        $results = $rounds->flatMap(fn (ProficiencyTest $round): Collection => ProficiencyFollowUp::pending($round)
            ->filter(fn (array $row): bool => ! $row['finding']?->non_conformity_id && ($row['finding']?->due_on === null || $row['finding']->due_on->toDateString() <= $limit))
            ->map(fn (array $row): array => $this->item('rounds', $round->round_reference, $row['name'].' · '.($round->name ?: 'Ronda de proficiência'), 'Tratar o resultado da ronda · '.$row['label'],
                $row['finding']?->due_on?->toDateString(), route('proficiency_tests.show', $round).'#seguimento'))->values())->take(30);
        $gaps = app(ProficiencyCoverage::class)->gaps($labId)->filter(fn (array $entry): bool => $entry['due_on'] === null || $entry['due_on'] <= $limit)->take(30)
            ->map(fn (array $entry): array => $this->item('rounds', null, $entry['label'], 'Programar uma ronda deste parâmetro', $entry['due_on'], route('proficiency_tests.index', ['view' => 'plan'])));

        return $rounds->filter(fn (ProficiencyTest $round): bool => in_array($round->deadlineState(), ['overdue', 'due_soon'], true) && $round->deadlineDate()->toDateString() <= $limit)->take(30)
            ->map(fn (ProficiencyTest $round): array => $this->item('rounds', $round->round_reference, $round->name ?: 'Ronda de proficiência', 'Entregar os resultados da ronda', $round->deadlineDate()->toDateString(), route('proficiency_tests.show', $round)))
            ->concat($results)->concat($gaps)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function nonConformities(int $labId, string $limit): Collection
    {
        return VAPNonConformity::query()->where('lab_id', $labId)->whereIn('status', ['opened', 'in_progress'])
            ->where(fn (Builder $query) => $query->where('due_date', '<=', $limit.' 23:59:59')->orWhere(fn (Builder $query) => $query->whereNull('due_date')->whereIn('severity', ['high', 'critical'])))
            ->orderByRaw('due_date nulls first')->limit(30)->get(['id', 'nc_number', 'title', 'due_date', 'occurrence_area'])
            ->map(fn (VAPNonConformity $record): array => $this->item('non_conformities', $record->nc_number, $record->title, $record->due_date === null ? 'Não conformidade grave sem prazo' : ($record->occurrence_area === 'procurement_receipt' ? 'Desvio na recepção por resolver' : 'Não conformidade por resolver'),
                $record->due_date?->toDateString(), route('vap_non_conformities.show', $record)));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function reviews(User $reader, int $labId, string $limit): Collection
    {
        $meetings = ManagementReview::query()->where('lab_id', $labId)->where('status', '!=', 'completed')
            ->where('review_date', '<=', $limit)->orderBy('review_date')->limit(30)->get()
            ->map(fn (ManagementReview $review): array => $this->item('reviews', $review->reference, $review->scope ?: 'Revisão pela gestão',
                match (true) {
                    $review->pendingApproval() => $review->approved_by_id === $reader->id ? 'Aprovar a acta' : 'Aguarda aprovação',
                    $review->status === 'planned' => 'Preparar a revisão',
                    default => 'Concluir a acta',
                }, $review->pendingApproval() ? null : $review->review_date->toDateString(), route('management-reviews.show', $review)));

        return $meetings->concat($this->decisions->pending($reader, $labId)
            ->filter(fn (array $row): bool => $row['deadline'] <= $limit || $row['state'] === 'rework' || $row['outdated'] || $row['needs_owner'])
            ->take(30)->map(fn (array $row): array => $this->item('reviews', $row['reference'],
                str($row['decision'])->limit(160)->toString(), $row['label'].($row['needs_owner'] ? ' · Reatribuir' : ($row['mine'] ? ' · A meu cargo' : '')).($row['blocked'] ? ' · Origem pendente' : ''),
                $row['deadline'], $row['url'])));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function interventions(User $reader, int $labId, string $limit): Collection
    {
        $pending = $this->cases->pendingTasks($this->cases->query($labId, []), $reader->id);
        $labels = [
            'draft' => 'Completar o plano', 'implement' => 'Executar a acção',
            'resolve' => 'Concluir a resolução antes da verificação',
            'review' => 'Verificar a eficácia', 'rework' => 'Rever a acção ineficaz',
        ];

        return $pending->where(fn (QueryBuilder $query) => $query->where('deadline', '<=', $limit.' 23:59:59')
            ->orWhereNull('deadline')->orWhere('task', 'rework'))
            ->orderByRaw("(task = 'rework') desc, overdue desc nulls last, deadline asc nulls last, id")
            ->limit(30)->get()->map(fn (object $item): array => $this->item(
                'non_conformities', $item->nc_number.' · #'.$item->id,
                str(filled($item->corrective_action) ? $item->corrective_action : $item->title)->limit(180)->toString(),
                $labels[$item->task].($item->linked_to_qc ? ' · CQ interno' : '').($item->linked_to_audit ? ' · Auditoria' : '').($item->mine ? ' · A meu cargo' : ''),
                $item->deadline ? substr($item->deadline, 0, 10) : null,
                route('vap_non_conformities.show', ['nonConformity' => $item->nc_id, 'action' => $item->id])
            ));
    }

    /** @return Collection<int,array<string,mixed>> */
    private function references(int $lab, string $limit): Collection
    {
        $investigations = CalibrationTraceIssue::where('lab_id', $lab)->whereNull('verified_at')
            ->whereHas('certificate.standard', fn (Builder $q) => $q->where('lab_id', $lab))
            ->with(['certificate.standard', 'owner:id,name'])->orderBy('due_on')->limit(30)->get()
            ->map(fn (CalibrationTraceIssue $issue): array => $this->item(
                'traceability', $issue->reference(), $issue->certificate->standard->code.' · '.$issue->certificate->number,
                ($issue->state === 'verification' ? 'Verificar a avaliação de impacto' : 'Investigar a rastreabilidade').' · '.$issue->owner?->name,
                $issue->due_on?->toDateString(), CalibrationTraceUsage::url($issue->certificate),
            ));
        $reviews = CalibrationStandardCertificate::query()->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab)->whereNull('deleted_at'))
            ->whereIn('decision', ['pending', 'returned'])->with('standard')->oldest('updated_at')->limit(30)->get()
            ->map(fn (CalibrationStandardCertificate $cert): array => $this->item(
                'traceability', $cert->standard->code, $cert->standard->name,
                ($cert->decision === 'pending' ? 'Rever o certificado ' : 'Corrigir e reenviar o certificado ').$cert->number,
                null, CalibrationTraceUsage::url($cert),
            ));
        $renewals = CalibrationStandard::where('lab_id', $lab)->where('status', 'active')
            ->where(fn (Builder $q) => $q->whereDoesntHave('currentCertificate')
                ->orWhereHas('currentCertificate', fn (Builder $cert) => $cert->whereDoesntHave('issues', fn (Builder $q) => $q->whereNull('verified_at'))
                    ->where(fn (Builder $c) => $c->where('decision', 'withdrawn')
                        ->orWhere(fn (Builder $c) => $c->whereIn('decision', CalibrationStandardCertificate::ACCEPTED)->where('due_at', '<=', $limit)))))
            ->with('currentCertificate')->get()->map(function (CalibrationStandard $standard): array {
                $cert = $standard->currentCertificate;
                $renew = $cert && $cert->decision !== 'withdrawn';

                return $this->item('traceability', $standard->code, $standard->name,
                    $renew ? 'Renovar o certificado '.$cert->number : 'Juntar um certificado válido',
                    $renew ? $cert->due_at->toDateString() : null,
                    $cert ? CalibrationTraceUsage::url($cert) : route('calibration.standards.show', $standard),
                );
            })->sortBy('due')->take(30);

        return $investigations->concat($reviews)->concat($renewals);
    }

    /** @return Collection<int,array<string,mixed>> */
    private function environment(int $lab): Collection
    {
        $incidents = EnvironmentalCondition::where('lab_id', $lab)->unresolved()->with(['deviation.owner:id,name', 'plan.owner:id,name'])
            ->orderByRaw('(select due_on from environmental_deviations d where d.condition_id = environmental_conditions.id and d.lab_id = environmental_conditions.lab_id) asc nulls first')
            ->oldest('recorded_at')->limit(30)->get()->map(fn (EnvironmentalCondition $reading): array => $this->item(
                'environment', 'AMB-'.$reading->id, implode(' · ', array_filter([$reading->area, $reading->location])),
                EnvironmentalDeviation::STATES[$reading->deviation?->state ?? 'open'].' · '.($reading->deviation?->owner?->name ?? $reading->plan?->owner?->name ?? 'Sem responsável'),
                $reading->deviation?->due_on?->toDateString() ?? $reading->recorded_at->toDateString(),
                route('environmental-conditions.deviations.show', $reading->id)
            ));

        return $incidents->concat(EnvironmentalPlan::schedule($lab)->where('active', true)
            ->orderBy('due_at')->limit(30)->get()->filter(fn (EnvironmentalPlan $plan): bool => Carbon::parse($plan->due_at)->lte(today()->endOfDay()))
            ->map(fn (EnvironmentalPlan $plan): array => $this->item(
                'environment', 'Ponto '.$plan->id, implode(' · ', array_filter([$plan->area, $plan->location])),
                'Leitura às '.Carbon::parse($plan->due_at)->format('H:i').' · '.($plan->owner?->name ?? 'Sem responsável'),
                Carbon::parse($plan->due_at)->toDateString(), route('environmental-conditions.index', ['plan_id' => $plan->id])
            )));
    }

    /** @return Collection<int,array<string,mixed>> */
    private function equipment(int $lab, string $limit): Collection
    {
        return InventoryItem::forLaboratory($lab)->equipment()->with([EquipmentStatus::SUMMARY, 'equipmentControl.owner:id,name'])
            ->whereDoesntHave('equipmentControl', fn ($control) => $control->where('state', 'retired'))
            ->where(fn ($query) => $query->where('next_calibration_date', '<=', $limit)->orWhere('metrology_review_due_at', '<=', $limit)
                ->orWhereHas('equipmentControl', fn ($control) => $control->where('state', '!=', 'available')->orWhere('verification_due_on', '<=', $limit)))
            ->orderByRaw("least(i_items.next_calibration_date, i_items.metrology_review_due_at,
                (select case when ec.state != 'available' then ?::date else ec.verification_due_on end
                 from equipment_controls ec where ec.inventory_item_id = i_items.id and ec.deleted_at is null)) asc nulls first", [today()->toDateString()])
            ->orderBy('id')->limit(30)->get()->map(function (InventoryItem $item) use ($limit): array {
                $status = EquipmentStatus::summary($item);
                $due = collect([$item->next_calibration_date?->toDateString(), $item->metrology_review_due_at?->toDateString(), $status['due_on']])
                    ->filter(fn (?string $date): bool => $date && $date <= $limit)->min();
                $firstCheck = in_array($status['state'], ['commissioning', 'verification'], true) && ! $item->equipmentControl?->verified_on
                    && ! $status['calibration_issue'] && $status['due_on'] === $due;
                if (! $status['ready'] && ! $firstCheck && $due && $due > today()->toDateString()) {
                    $due = null;
                }
                $note = $status['ready'] ? ($due === $status['due_on'] ? 'Verificação periódica' : 'Controlo metrológico') : $status['label'];

                return $this->item('equipment', $item->internal_code ?: $item->code, $item->name,
                    $note.' · '.($item->equipmentControl?->owner?->name ?? 'Sem responsável'), $due, route('vap-inventory.items.show', $item));
            });
    }

    /** @return Collection<int,array<string,mixed>> */
    private function maintenance(int $lab, string $limit): Collection
    {
        return MaintenanceTask::forLaboratory($lab)->where('is_executed', false)->where('due_date', '<=', $limit)
            ->whereHas('equipment', fn (Builder $item) => $item->equipment()
                ->whereDoesntHave('equipmentControl', fn (Builder $control) => $control->where('state', 'retired')))
            ->with('equipment:id,name')->orderBy('due_date')->orderBy('id')->limit(30)->get()
            ->map(fn (MaintenanceTask $task): array => $this->item('equipment', $task->maintenance_task_no, $task->equipment->name,
                $task->name, $task->due_date?->toDateString(), route('vap-maintenance.tasks.show', $task)));
    }

    /** @return Collection<int,array<string,mixed>> */
    private function lots(User $user, int $lab, string $limit): Collection
    {
        return app(InventoryLotRegister::class)->attention($lab, $user, $limit)->map(function (array $lot): array {
            $expiry = $lot['effective_expiry'];
            $held = $lot['release_state'] === 'held';
            $expired = $expiry && $expiry < today()->toDateString();
            $pending = ($lot['review'] ?? null) === 'pending' ? $lot['document_expiry'] : null;
            $documentDue = $pending && (! $expiry || $pending < $expiry);
            $action = match (true) {
                $expired => 'Vencido · Rever retirada',
                $documentDue && $pending < today()->toDateString() => 'Documento vencido · Devolver para correcção',
                $held && $lot['material'] => match ($lot['review'] ?? null) {
                    'pending' => 'Verificar certificado do material de referência',
                    'approved' => 'Material verificado · Rever libertação',
                    'returned' => 'Corrigir certificado do material de referência',
                    'withdrawn' => 'Certificado retirado · Rever utilizações',
                    default => 'Registar certificado do material de referência',
                },
                $held && $lot['prepared'] => 'Quarentena · Verificar preparação',
                $held => 'Quarentena · Verificar a inspecção',
                (bool) $lot['opened_on'] => 'Rever validade após abertura',
                default => 'Rever validade',
            };

            return $this->item('inventory', $lot['batch_number'].' · #'.$lot['id'], $lot['item']['name'],
                $action.' · '.$lot['warehouse']['name'], $held && ! $expired && ! $lot['material'] ? null : ($documentDue && ! $expired ? $pending : $expiry),
                route('vap-inventory.lots.show', $lot['id']));
        });
    }

    /** @return Collection<int,array<string,mixed>> */
    private function suppliers(int $lab, string $limit): Collection
    {
        return InventorySupplierAssessment::where('lab_id', $lab)->whereHas('supplier')
            ->where(fn ($query) => $query->whereIn('phase', ['pending', 'returned'])
                ->orWhere(fn ($action) => $action->whereIn('action_state', ['open', 'verification'])->where('follow_up_due_at', '<=', $limit))
                ->orWhere(fn ($hold) => $hold->current($lab)->whereNotNull('held_at')))
            ->with(['supplier:id,name', 'owner:id,name'])
            ->orderByRaw('coalesce(follow_up_due_at, assessment_date)')->orderBy('id')->limit(30)
            ->get()->map(function (InventorySupplierAssessment $assessment): array {
                $work = in_array($assessment->phase, ['pending', 'returned'], true);
                $action = in_array($assessment->action_state, ['open', 'verification'], true);
                $label = $work ? InventorySupplierAssessment::PHASES[$assessment->phase]
                    : ($action ? InventorySupplierAssessment::ACTIONS[$assessment->action_state] : 'Suspenso · Reavaliar');

                return $this->item('suppliers', $assessment->reference(), $assessment->supplier->name,
                    $label.' · '.($assessment->owner?->name ?: 'Sem responsável'),
                    $work ? $assessment->next_review_at?->toDateString() : ($action ? $assessment->follow_up_due_at?->toDateString() : null),
                    SupplierConnections::url($assessment->inventory_item_supplier_id, $assessment->id));
            });
    }

    /** @return array{tool: string, reference: ?string, title: string, note: string, due: ?string, url: string} */
    private function item(string $tool, ?string $reference, string $title, string $note, ?string $due, string $url): array
    {
        return ['tool' => $tool, 'reference' => $reference, 'title' => $title, 'note' => $note, 'due' => $due, 'url' => $url];
    }
}
