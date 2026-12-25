<?php

namespace App\Services;

use App\Models\AuditCheck;
use App\Models\Complaint;
use App\Models\ControlChartPoint;
use App\Models\InternalAudit;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\Rating;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use App\Models\VAPSampleEntry;
use App\Support\AuditFindingStatus;
use App\Support\ComplaintQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ReviewDecisionSources
{
    public const TOPICS = [
        'qc_entry' => 'internal_qc', 'chart_point' => 'charts', 'audit_check' => 'audits',
        'non_conformity' => 'non_conformities', 'corrective_action' => 'corrective_actions', 'risk' => 'risks', 'quality_objective' => 'objectives', 'complaint' => 'complaints', 'rating' => 'satisfaction',
    ];

    public const GATES = ['audit_check', 'non_conformity', 'corrective_action', 'risk', 'quality_objective', 'complaint', 'rating'];

    private const CASES = ['opened' => 'Aberta', 'in_progress' => 'Em curso', 'resolved' => 'Resolvida', 'closed' => 'Encerrada'];

    private const ACTIONS = ['draft' => 'Por planear', 'planned' => 'Por executar', 'implemented' => 'Executada', 'ineffective' => 'Sem eficácia', 'effective' => 'Eficaz'];

    public function __construct(private readonly AuditFindings $findings) {}

    public static function allowed(User $user, string $key): bool
    {
        return match ($key) {
            'samples', 'internal_qc' => $user->can('view_samples'),
            'charts' => $user->hasRole('admin') || $user->can('view_control_charts'),
            'audits' => $user->canAny(InternalAudit::READ),
            'risks' => $user->canAny(QualityRisk::READ),
            'satisfaction' => $user->can('view_ratings'),
            'objectives' => $user->canAny(QualityObjective::READ),
            'environment' => $user->can('view_temperatures'),
            'proficiency' => $user->hasRole('admin') || $user->can('view_proficiency_tests'),
            'suppliers' => $user->can('view_isuppliers'),
            'competence' => $user->can('view_users'),
            'non_conformities', 'corrective_actions', 'complaints', 'occurrences', 'previous' => $user->can('view_occurrences'),
            default => false,
        };
    }

    /** @return array<string,mixed>|null */
    public function one(User $reader, int $labId, string $type, int $id): ?array
    {
        return $this->load($reader, $labId, [$type => [$id]])[$type.':'.$id] ?? null;
    }

    /**
     * Resolve recorded links again in the current laboratory. The browser never supplies a label, link or verification result.
     *
     * @param  array<string,list<int>>  $ids
     * @return array<string,array<string,mixed>>
     */
    public function load(User $reader, int $labId, array $ids): array
    {
        $records = [];
        foreach ($ids as $type => $keys) {
            if (empty($keys) || ! isset(self::TOPICS[$type]) || ! self::allowed($reader, self::TOPICS[$type])) {
                continue;
            }

            $rows = match ($type) {
                'rating' => app(SatisfactionRegister::class)->sources($labId, $keys),
                'complaint' => $this->complaints($reader, $labId, $keys),
                'quality_objective' => app(ObjectiveRegister::class)->rows($reader, $labId, $keys)->map(ObjectiveRegister::asSource(...)),
                'risk' => app(RiskRegister::class)->rows($reader, $labId, $keys)->map(RiskRegister::asSource(...)),
                'qc_entry' => $this->entries($labId, $keys),
                'chart_point' => $this->points($labId, $keys),
                'audit_check' => $this->checks($reader, $labId, $keys),
                'non_conformity' => $this->cases($labId, $keys),
                'corrective_action' => $this->actions($labId, $keys),
            };
            foreach ($rows as $item) {
                $records[$type.':'.$item['id']] = ['type' => $type, 'input_key' => self::TOPICS[$type], ...$item];
            }
        }

        return $records;
    }

    /**
     * A manager without access to occurrences sees only the objective's outcome.
     * Keep its evidence check identical for all readers without exposing source records.
     *
     * @param  array<string,list<int>>  $ids
     * @return array<string,array{ready:bool,revision:string}>
     */
    public function objectiveChecks(int $lab, array $ids): array
    {
        $checks = [];
        foreach ($ids as $type => $keys) {
            $records = match ($type) {
                'non_conformity' => $this->cases($lab, $keys),
                'corrective_action' => $this->actions($lab, $keys),
                default => [],
            };
            foreach ($records as $record) {
                $checks[$type.':'.$record['id']] = ['ready' => $record['ready'], 'revision' => $record['revision']];
            }
        }

        return $checks;
    }

    /** @return list<array<string,mixed>> */
    public function search(User $reader, int $lab, string $key, ?string $query): array
    {
        $type = array_search($key, self::TOPICS, true);
        if (! $type || ! self::allowed($reader, $key)) {
            return [];
        }

        $term = '%'.addcslashes(trim((string) $query), '%_\\').'%';
        $id = preg_match('/#?(\d{1,15})$/', trim((string) $query), $number) ? (int) $number[1] : null;
        $matches = match ($type) {
            'rating' => Rating::query()->customers($lab)
                ->when(filled($query), fn (Builder $builder) => $builder->where(fn (Builder $q) => $q
                    ->where('id', $id)->orWhereLike('review', $term))),
            'complaint' => Complaint::query()->where('lab_id', $lab)->whereAny(['title', 'reference', 'subject_reference'], 'ilike', $term),
            'quality_objective' => QualityObjective::query()->where('lab_id', $lab)
                ->where(function (Builder $builder) use ($query, $term): void {
                    if (preg_match('/^OQ-0*(\d{1,15})$/i', trim((string) $query), $ref)) {
                        $builder->whereKey((int) $ref[1]);
                    } else {
                        $builder->whereLike('title', $term)->orWhereLike('definition', $term);
                    }
                }),
            'risk' => QualityRisk::query()->where('lab_id', $lab)
                ->where(function (Builder $builder) use ($query, $term): void {
                    if (preg_match('/^(RI|OP)-0*(\d{1,15})$/i', trim((string) $query), $ref)) {
                        $builder->where('kind', strtoupper($ref[1]) === 'RI' ? 'risk' : 'opportunity')->whereKey((int) $ref[2]);
                    } else {
                        $builder->whereLike('title', $term)->orWhereLike('plan', $term);
                    }
                }),
            'qc_entry' => VAPSampleEntry::query()->where('lab_id', $lab)->internalRawMaterialQualityControl()
                ->where(fn (Builder $builder) => $builder->whereLike('code', $term)->orWhereLike('name', $term)
                    ->orWhereLike('client_submitted_info->lot', $term)->orWhereLike('client_submitted_info->batch', $term)),
            'chart_point' => ControlChartPoint::query()
                ->whereHas('chart', fn (Builder $builder) => $builder->where('lab_id', $lab))
                ->where(fn (Builder $builder) => $builder->where('id', $id)->orWhereHas('chart', fn (Builder $chart) => $chart->whereLike('name', $term))),
            'audit_check' => AuditCheck::query()->where('lab_id', $lab)->whereIn('verdict', AuditCheck::FINDINGS)
                ->whereHas('audit', fn (Builder $builder) => $builder->where('lab_id', $lab)->where('status', '!=', InternalAudit::CANCELLED))
                ->where(function (Builder $builder) use ($query, $term): void {
                    if (preg_match('/^AI-(\d{1,15})(?:\.(\d{1,9}))?$/i', trim((string) $query), $reference)) {
                        $builder->where('audit_id', (int) $reference[1])->when(isset($reference[2]), fn (Builder $builder) => $builder->where('position', (int) $reference[2]));
                    } else {
                        $builder->whereLike('question', $term)->orWhereLike('evidence', $term)
                            ->orWhereHas('audit', fn (Builder $audit) => $audit->whereLike('title', $term));
                    }
                }),
            'non_conformity' => VAPNonConformity::query()->where('lab_id', $lab)
                ->where(fn (Builder $builder) => $builder->whereLike('nc_number', $term)->orWhereLike('title', $term)),
            'corrective_action' => VAPNonConformityAction::query()->where('lab_id', $lab)->whereHas('nonConformity', fn (Builder $builder) => $builder->where('lab_id', $lab))
                ->where(fn (Builder $builder) => $builder->where('id', $id)->orWhereLike('corrective_action', $term)
                    ->orWhereHas('nonConformity', fn (Builder $case) => $case->whereLike('nc_number', $term)->orWhereLike('title', $term))),
        };
        $ids = $matches->latest('id')->limit(25)->pluck('id');
        $found = $this->load($reader, $lab, [$type => $ids->all()]);

        return $ids->map(fn (int $id): ?array => $found[$type.':'.$id] ?? null)->filter()->values()->all();
    }

    /** @param list<int> $keys */
    private function entries(int $labId, array $keys): Collection
    {
        return VAPSampleEntry::query()->where('lab_id', $labId)->internalRawMaterialQualityControl()->whereKey($keys)
            ->get(['id', 'code', 'name', 'status', 'retention_status', 'client_submitted_info', 'qc_recheck_required_at'])
            ->map(function (VAPSampleEntry $entry): array {
                $decision = $entry->qualityControlDecision();
                $state = match (true) {
                    $entry->status === 'CANCELADO' => 'Cancelada',
                    $entry->retention_status === 'discarded' => 'Descartada',
                    $decision === 'review_due' => 'Revisão pendente',
                    default => InternalQualityControlReview::DECISIONS[$decision] ?? 'Por decidir',
                };

                return [
                    'id' => $entry->id, 'reference' => $entry->code ?: 'CQ-'.$entry->id,
                    'title' => Str::limit((string) $entry->name, 180), 'state' => $state,
                    'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $entry->id]),
                ];
            });
    }

    /** @param list<int> $keys */
    private function points(int $labId, array $keys): Collection
    {
        return ControlChartPoint::query()->whereHas('chart', fn (Builder $query) => $query->where('lab_id', $labId))
            ->with('chart:id,name')->whereKey($keys)->get(['id', 'control_chart_id', 'measured_at', 'excluded', 'corrective_action'])
            ->map(fn (ControlChartPoint $point): array => [
                'id' => $point->id, 'reference' => 'CQ · #'.$point->id, 'title' => $point->chart->name,
                'state' => $point->excluded ? 'Excluído' : (filled($point->corrective_action) ? 'Acção registada' : 'Medição de '.$point->measured_at?->format('d/m/Y')),
                'url' => route('control-charts.show', ['chart' => $point->control_chart_id, 'point' => $point->id]),
            ]);
    }

    /** @param list<int> $keys */
    private function checks(User $reader, int $labId, array $keys): Collection
    {
        $checks = AuditCheck::query()->where('lab_id', $labId)->whereIn('verdict', AuditCheck::FINDINGS)
            ->whereHas('audit', fn (Builder $query) => $query->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED))
            ->with(['followUpOwner:id,name', 'audit:id,title'])->whereKey($keys)->get();
        $linked = $this->findings->linked($labId, $checks);

        return $checks->map(function (AuditCheck $check) use ($linked, $reader): array {
            $follow = AuditFindingStatus::describe($check, $linked[$check->id] ?? null, $reader);

            return [
                'id' => $check->id, 'reference' => $check->reference(), 'title' => Str::limit($check->audit->title.' · '.$check->evidence, 190),
                'state' => $follow['label'], 'ready' => $follow['done'], 'revision' => $check->revision(),
                'url' => $check->findingUrl(),
            ];
        });
    }

    /** @param list<int> $keys */
    private function complaints(User $reader, int $lab, array $keys): Collection
    {
        $items = Complaint::query()->where('lab_id', $lab)->whereKey($keys)->with(['assignedTo:id,name', 'reviewer:id,name'])->get();
        $links = app(ComplaintConnections::class)->load($reader, $lab, $items->modelKeys());

        return $items->map(function (Complaint $record) use ($links): array {
            $check = ComplaintConnections::check($record, $links[$record->id] ?? []);

            return [
                'id' => $record->id, 'reference' => $record->reference(), 'title' => Str::limit($record->title, 180),
                'owner' => $record->inApproval() ? $record->reviewer?->name : $record->assignedTo?->name,
                'state' => $check['outdated'] ? 'Rever encerramento' : ComplaintQuery::stage($record),
                'deadline' => ComplaintQuery::deadline($record), 'late' => ComplaintQuery::overdue($record),
                'ready' => $record->status === 'closed' && ! $check['outdated'],
                'revision' => hash('sha256', $record->revision().$check['revision']), 'url' => route('complaints.show', $record),
            ];
        });
    }

    /** @param list<int> $keys */
    private function cases(int $labId, array $keys): Collection
    {
        return $this->findings->cases($labId)->withTrashed()->whereKey($keys)->get()
            ->map(fn (VAPNonConformity $case): array => [
                'id' => $case->id, 'reference' => $case->nc_number, 'title' => Str::limit((string) $case->title, 180),
                'state' => self::CASES[$case->status] ?? $case->status, 'ready' => AuditFindingStatus::caseComplete($case),
                'revision' => (string) $case->workflow_revision, 'url' => route('vap_non_conformities.show', $case),
            ]);
    }

    /** @param list<int> $keys */
    private function actions(int $labId, array $keys): Collection
    {
        return VAPNonConformityAction::query()->where('lab_id', $labId)->whereKey($keys)
            ->whereHas('nonConformity', fn (Builder $query) => $query->withTrashed()->where('lab_id', $labId))
            ->with(['nonConformity' => fn ($query) => $query->withTrashed()
                ->select(['id', 'nc_number', 'verified_at', 'was_effective'])
                ->selectRaw(<<<'SQL'
                    jsonb_path_query_array(workflow_history::jsonb, '$[*] ? (@.action == "verify").revision') ->> -1 as verification_revision
                    SQL)])
            ->get()->map(fn (VAPNonConformityAction $action): array => [
                'id' => $action->id, 'reference' => $action->nonConformity->nc_number.' · #'.$action->id,
                'title' => Str::limit((string) ($action->corrective_action ?: $action->correction), 180),
                'state' => self::ACTIONS[$action->workStage()] ?? 'Sem avaliação',
                'ready' => $action->was_effective && $action->checked_at && $action->nonConformity->verified_at && $action->nonConformity->was_effective,
                'revision' => implode('/', [$action->nonConformity->verification_revision, $action->nonConformity->verified_at?->toIso8601String(), $action->checked_at?->toIso8601String()]),
                'url' => route('vap_non_conformities.show', ['nonConformity' => $action->nc_id, 'action' => $action->id]),
            ]);
    }
}
