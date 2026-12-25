<?php

namespace App\Services;

use App\Models\Analysis;
use App\Models\CollectionProduct;
use App\Models\Result;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Support\ReportDecisionRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InternalQualityControlReview
{
    public const DECISIONS = [
        'released' => 'Liberada para uso',
        'rejected' => 'Rejeitada',
        'quarantined' => 'Em quarentena',
        'investigation_required' => 'Investigação requerida',
        'trend_recorded' => 'Registada para tendência',
    ];

    public const HOLDS = ['quarantined', 'investigation_required'];

    public function __construct(
        private readonly IssuedScopeCompleteness $scopeCompleteness,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly InternalQualityControlEvidence $evidence,
    ) {}

    /** @return Builder<CollectionProduct> */
    public function ownedProductIds(int $labId): Builder
    {
        return $this->ownership->collectionProductsForLaboratory($labId)->select('collection_product.id');
    }

    /** @return array{linkedSampleIds: Collection<int,int>, analyses: Collection<int,array<string,mixed>>, gate: array<string,mixed>, snapshot: array<string,mixed>} */
    public function inspect(VAPSampleEntry $entry, ?User $viewer = null): array
    {
        $internal = $this->appliesTo($entry);
        if ($internal && $entry->collection_product_id &&
            ! $this->ownedProductIds((int) $entry->lab_id)->whereKey($entry->collection_product_id)->exists()) {
            $entry->setRelation('collectionProduct', null);
        }
        $linkedSampleIds = $this->linkedSampleIdsFor($entry);
        $analyses = $this->buildLinkedAnalysisSummaries($linkedSampleIds, $internal, $this->acceptanceRule($entry));
        $cases = $internal ? QualityControlDeviations::forLot($entry) : collect();
        $gate = $this->buildQualityControlReleaseGate($entry, $analyses, $cases);
        if ($internal && $viewer?->can('view_samples')) {
            $gate['uncertainty_budgets'] = UncertaintyControls::related($viewer, (int) $entry->lab_id, $entry->id);
            $gate['methods'] = MethodValidationEvidence::related($viewer, (int) $entry->lab_id, 'control', $entry->id);
            if ($viewer->can('view_calibrations')) {
                $gate['traceability'] = CalibrationQualityLinks::cards($gate['trace_links']);
                $gate['can_reference'] = $gate['can_change'] && ! session()->has('impersonate') && $viewer->can('edit_samples');
                $gate['reference_lab'] = $entry->lab_id;
            }
            if ($viewer->can('view_temperatures')) {
                $gate['environmental'] = EnvironmentalImpacts::reviewLinks($gate['environmental_links']);
            }
            if ($viewer->can('view_proficiency_tests')) {
                $gate['proficiency'] = ProficiencyImpacts::reviewLinks($gate['proficiency_links']);
            }
            $gate['equipment'] = app(EquipmentLinks::class)->panels($viewer, (int) $entry->lab_id, 'internal_qc', [$entry->id])[$entry->id] ?? null;
        }
        $reagents = $gate['reagent_links'] ?? collect();
        if ($internal && $viewer?->can('view_samples') && ReagentRegister::readable($viewer)) {
            $gate['reagents'] = ReagentQualityControl::panel($entry, $viewer, $reagents, $gate['can_change']);
        }
        unset($gate['reagent_links']);
        $environmental = $gate['environmental_links'] ?? collect();
        $trace = $gate['trace_links'] ?? collect();
        $proficiency = $gate['proficiency_links'] ?? collect();
        unset($gate['environmental_links'], $gate['trace_links'], $gate['proficiency_links']);
        if ($internal && $viewer?->can('view_occurrences')) {
            $gate['deviations'] = $cases->map(QualityControlDeviations::card(...))->values()->all();
            $gate['can_report'] = $viewer->can('add_occurrences') && ! session()->has('impersonate');
        }
        if (($gate['scope_complete'] ?? false) && ! $gate['totals']['counter_analysis_requested'] && $viewer?->can('view_results')) {
            $gate['readings'] = $analyses->pluck('readings')->collapse()->values()->all();
        }

        $snapshot = [];
        if ($internal && (! $viewer || $gate['evidence_changed'])) {
            $snapshot = $this->evidence->snapshot($entry, $analyses);
            if ($reagents->isNotEmpty()) {
                $snapshot['reagents'] = $this->evidence->fingerprint($reagents->pluck('signature')->all());
            }
            if ($trace->isNotEmpty()) {
                $snapshot['traceability'] = $this->evidence->fingerprint($trace->map(CalibrationQualityLinks::signature(...))->all());
            }
            if ($environmental->isNotEmpty()) {
                $snapshot['environmental'] = $this->evidence->fingerprint($environmental->map(fn (object $link): array => [
                    $link->id, $link->excluded_at, $link->verified_at, $link->case_verified_at,
                ])->all());
            }
            if ($proficiency->isNotEmpty()) {
                $snapshot['proficiency'] = $this->evidence->fingerprint($proficiency->map(fn (object $link): array => [
                    $link->id, $link->excluded_at, $link->verified_at, $link->case_verified_at,
                ])->all());
            }
            if ($viewer) {
                $changes = $this->evidence->changes($entry,
                    data_get($gate['current_decision'], 'evidence') ?? data_get(last($gate['history']), 'evidence'),
                    $snapshot, $gate['readings'] ?? []);
                $gate['changes'] = $changes['labels'];
                if (isset($gate['readings'])) {
                    $changed = array_flip($changes['readingIds']);
                    $gate['readings'] = collect($gate['readings'])
                        ->map(fn (array $item): array => [...$item, 'changed' => isset($changed[$item['id']])])
                        ->sortByDesc('changed')->values()->all();
                }
            }
        }

        return [
            'snapshot' => $viewer ? [] : $snapshot,
            'linkedSampleIds' => $linkedSampleIds,
            'analyses' => $analyses->map(fn (array $analysis): array => Arr::except($analysis, ['revision', 'observed', 'readings', 'signatures'])),
            'gate' => $gate,
        ];
    }

    /** A report may omit the statement of conformity. The release of a lot always compares its results with the limits. */
    private function acceptanceRule(VAPSampleEntry $entry): string
    {
        $rule = ReportDecisionRule::resolve(data_get($entry->client_submitted_info, 'decision_rule'));

        return $rule === ReportDecisionRule::RESULTS_ONLY ? ReportDecisionRule::SIMPLE : $rule;
    }

    /** @return Collection<string, array{profile:string, parameter:string}> */
    public function issuedChecks(VAPSampleEntry $entry): Collection
    {
        $info = $entry->client_submitted_info ?? [];
        $profiles = collect($info['resolved_profiles'] ?? [])->pluck('name', 'id');
        $checks = collect();
        foreach ($info['required_parameters'] ?? [] as $parameter) {
            if (! is_array($parameter) || ! isset($parameter['id']) || ! is_array($parameter['profile_ids'] ?? null)) {
                continue;
            }

            foreach ($parameter['profile_ids'] as $profile) {
                $checks->put($profile.':'.$parameter['id'], [
                    'profile' => $profiles->get($profile) ?: 'Perfil '.$profile,
                    'parameter' => ($parameter['name'] ?? null) ?: ($parameter['code'] ?? null) ?: '#'.$parameter['id'],
                ]);
            }
        }

        return $checks;
    }

    /**
     * @return Collection<int, int>
     */
    private function linkedSampleIdsFor(VAPSampleEntry $sampleEntry): Collection
    {
        return $sampleEntry->collectionProduct?->samples()->pluck('samples.id') ?? collect();
    }

    /**
     * @param  Collection<int, int>  $linkedSampleIds
     * @return Collection<int, array<string, mixed>>
     */
    private function buildLinkedAnalysisSummaries(Collection $linkedSampleIds, bool $isQualityControl, string $rule): Collection
    {
        if ($linkedSampleIds->isEmpty()) {
            return collect();
        }

        return Analysis::query()
            ->with(['profile:id,name', 'department:id,name', 'type:id,name', 'sample.results.counter_analysis', 'sample.results.parameter:id,code,name'])
            ->whereIn('sample_id', $linkedSampleIds->all())
            ->orderBy('id')
            ->get()
            ->map(function (Analysis $analysis) use ($isQualityControl, $rule): array {
                $results = collect($analysis->sample?->results ?? [])->sortBy('id')->values();
                $result = $results->sortByDesc('id')->first();
                $totalResults = $results->count();
                $insertedCount = $results->whereNotNull('inserted_date')->count();
                $verifiedCount = $results->whereNotNull('verified_date')->count();
                $approvedCount = $results->filter(fn (Result $item): bool => filled($item->approved_date)
                    && (! $isQualityControl || filled($item->approved_value)))->count();
                $counterAnalysisItems = $results
                    ->filter(fn ($item) => (bool) $item->requested_counter_analysis
                        || ($item->counter_analysis && ! $item->counter_analysis->status))
                    ->map(fn ($item) => [
                        'result_id' => $item->id,
                        'parameter' => $item->parameter?->code ?? $item->parameter?->name,
                        'status' => $item->counter_analysis ? 'opened' : 'requested',
                        'counter_analysis_id' => $item->counter_analysis?->id,
                        'counter_analysis_url' => $item->counter_analysis ? route('counteranalysis.edit', $item->counter_analysis->id) : null,
                    ])
                    ->values();
                $counterAnalysis = $counterAnalysisItems->firstWhere('counter_analysis_id');

                return [
                    'id' => $analysis->id,
                    'sample_id' => $analysis->sample_id,
                    'completed' => (bool) $analysis->status && filled($analysis->end_date),
                    'observed' => $isQualityControl ? $results->map(fn (Result $item): string => $item->profile_id.':'.$item->parameter_id)->all() : [],
                    'signatures' => $isQualityControl ? $this->evidence->analysis($analysis, $results) : [],
                    'revision' => $isQualityControl ? $this->evidence->fingerprint([
                        $analysis->getAttributes(),
                        $results->map(fn (Result $item): array => [$this->evidence->resultAttributes($item), $item->counter_analysis?->getAttributes()])->all(),
                    ]) : null,
                    'readings' => $isQualityControl ? $results->map(fn (Result $item): array => [
                        'id' => $item->id,
                        'profile' => $analysis->profile?->name,
                        'parameter' => $item->parameter_label ?: $item->parameter?->name ?: $item->parameter?->code ?: '#'.$item->parameter_id,
                        'value' => $item->approved_value,
                        'unit' => $item->unit_label,
                        'uncertainty' => $item->uncertainty_value,
                        'factor' => $item->uncertainty_coverage_factor,
                        ...($item->uncertainty_snapshot ? ['budget' => Arr::only($item->uncertainty_snapshot, ['id', 'reference', 'version'])] : []),
                        'minimum' => $item->min_ref_value,
                        'maximum' => $item->max_ref_value,
                        'conforms' => ReportDecisionRule::assess([
                            'value' => $item->approved_value, 'minimum' => $item->min_ref_value, 'maximum' => $item->max_ref_value,
                            'uncertainty' => $item->uncertainty_value, 'coverage_factor' => $item->uncertainty_coverage_factor,
                        ], $rule),
                    ])->values()->all() : [],
                    'outstanding' => $isQualityControl ? $results->filter(fn (Result $item): bool => ! $item->inserted_date || ! $item->verified_date || ! $item->approved_date || blank($item->approved_value))
                        ->map(fn (Result $item): array => [
                            'parameter' => $item->parameter?->code ?: $item->parameter?->name ?: '#'.$item->parameter_id,
                            'stage' => $this->resolveAnalysisResultStage(1, (int) (bool) $item->inserted_date, (int) (bool) $item->verified_date, (int) (filled($item->approved_date) && filled($item->approved_value))),
                        ])->values() : [],
                    'profile' => $analysis->profile?->name,
                    'department' => $analysis->department?->name,
                    'type' => $analysis->type?->name,
                    'status' => $analysis->end_date ? 'Arquivada' : 'Activa',
                    'entry_date' => optional($analysis->entry_date)?->format('Y-m-d'),
                    'analysis_url' => route('analysis.edit', $analysis),
                    'result_id' => $result?->id,
                    'workflow_stage' => $this->resolveAnalysisResultStage($totalResults, $insertedCount, $verifiedCount, $approvedCount),
                    'results_summary' => [
                        'total' => $totalResults,
                        'inserted' => $insertedCount,
                        'verified' => $verifiedCount,
                        'approved' => $approvedCount,
                        'pending_insertion' => max($totalResults - $insertedCount, 0),
                        'pending_verification' => max($insertedCount - $verifiedCount, 0),
                        'pending_approval' => max($verifiedCount - $approvedCount, 0),
                        'with_uncertainty' => $results->whereNotNull('uncertainty_value')->count(),
                        'without_uncertainty' => $results->whereNull('uncertainty_value')->count(),
                        'counter_analysis_requested' => $counterAnalysisItems->count(),
                    ],
                    'counter_analysis_items' => $counterAnalysisItems,
                    'counter_analysis_id' => data_get($counterAnalysis, 'counter_analysis_id'),
                    'counter_analysis_url' => data_get($counterAnalysis, 'counter_analysis_url'),
                ];
            })
            ->values();
    }

    private function resolveAnalysisResultStage(int $totalResults, int $insertedCount, int $verifiedCount, int $approvedCount): string
    {
        if ($totalResults === 0) {
            return 'pending_results';
        }

        if ($insertedCount < $totalResults) {
            return 'insertion';
        }

        if ($verifiedCount < $totalResults) {
            return 'verification';
        }

        if ($approvedCount < $totalResults) {
            return 'approval';
        }

        return 'approved';
    }

    public function appliesTo(VAPSampleEntry $sampleEntry): bool
    {
        $clientInfo = $sampleEntry->client_submitted_info ?? [];

        return data_get($clientInfo, 'request_origin') === 'internal'
            && in_array(strtoupper((string) $sampleEntry->sample_type), ['MATERIA_PRIMA', 'RAW_MATERIAL'], true);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $analyses
     * @return array<string, mixed>
     */
    private function buildQualityControlReleaseGate(VAPSampleEntry $sampleEntry, Collection $analyses, Collection $cases): array
    {
        $clientInfo = $sampleEntry->client_submitted_info ?? [];

        if (! $this->appliesTo($sampleEntry)) {
            return [
                'applies' => false,
                'status' => 'not_applicable',
                'label' => 'Não aplicável',
                'message' => 'Esta entrada não é um procedimento interno de CQ de matéria-prima.',
                'current_decision' => null,
                'history' => [],
            ];
        }

        $totalResults = $analyses->sum(fn (array $analysis) => (int) data_get($analysis, 'results_summary.total', 0));
        $approvedResults = $analyses->sum(fn (array $analysis) => (int) data_get($analysis, 'results_summary.approved', 0));
        $insertedResults = $analyses->sum(fn (array $analysis) => (int) data_get($analysis, 'results_summary.inserted', 0));
        $verifiedResults = $analyses->sum(fn (array $analysis) => (int) data_get($analysis, 'results_summary.verified', 0));
        $counterAnalysisCount = $analyses->sum(fn (array $analysis) => (int) data_get($analysis, 'results_summary.counter_analysis_requested', 0));
        $uncertaintyCount = $analyses->sum(fn (array $analysis) => (int) data_get($analysis, 'results_summary.with_uncertainty', 0));
        $decision = data_get($clientInfo, 'qc_decision') ?: 'hold_until_release';
        $currentDecision = data_get($clientInfo, 'qc_release');
        $decisionHistory = collect(data_get($clientInfo, 'qc_release_history', []))
            ->filter(fn ($item) => is_array($item))
            ->values()
            ->all();

        $issued = $this->issuedChecks($sampleEntry);
        $missing = $issued->except($analyses->pluck('observed')->flatten()->all())->values();
        $inactive = $sampleEntry->status === 'CANCELADO' || $sampleEntry->retention_status === 'discarded';
        $scopeComplete = $totalResults > 0 && $approvedResults === $totalResults
            && $this->scopeCompleteness->forSampleEntry((int) $sampleEntry->lab_id, $sampleEntry, DB::transactionLevel() > 0);
        $trace = CalibrationQualityLinks::forLot($sampleEntry);
        $pendingTrace = $trace->filter(CalibrationQualityLinks::pending(...))->count();
        $environmental = EnvironmentalImpacts::forLot($sampleEntry);
        $pendingEnvironment = $environmental->filter(EnvironmentalImpacts::pending(...))->count();
        $proficiency = ProficiencyImpacts::forLot($sampleEntry);
        $pendingProficiency = $proficiency->filter(ProficiencyImpacts::pending(...))->count();
        $equipment = EquipmentLinks::forLot($sampleEntry);
        $pendingEquipment = $equipment->whereNull('resolved_at')->unique('control_id')->count();
        $reagents = ReagentQualityControl::forEntry($sampleEntry);
        $pendingReagents = $reagents->where('pending', true)->count();
        $pendingCases = $cases->whereNull('verified_at')->count();
        $outside = $analyses->pluck('readings')->collapse()->whereStrict('conforms', false)->count();
        $evidence = $this->evidence->fingerprint([
            $sampleEntry->only(['id', 'lab_id', 'code', 'name', 'status', 'retention_status', 'collection_product_id', 'received_at']),
            Arr::except($clientInfo, ['qc_release', 'qc_release_history']),
            $analyses->pluck('revision')->all(), $scopeComplete,
            ...$cases->map(fn ($case): array => [$case->id, $case->verified_at])->values()->all(),
            ...$trace->map(CalibrationQualityLinks::signature(...))->all(),
            ...$reagents->map(fn (array $row): array => ['reagent', ...$row['signature']])->all(),
            ...$environmental->map(fn (object $link): array => ['environment', $link->id, $link->deviation_id,
                ...($link->excluded_at ? [$link->excluded_at] : [$link->event_count, $link->verified_at, $link->non_conformity_id, $link->case_verified_at])])->all(),
            ...$proficiency->map(fn (object $link): array => ['proficiency', $link->id, $link->finding_id,
                ...($link->excluded_at ? [$link->excluded_at] : [$link->event_count, $link->verified_at, $link->non_conformity_id, $link->case_verified_at])])->all(),
            ...$equipment->map(fn (object $link): array => ['equipment', $link->id, $link->control_id, $link->result_ids, $link->resolution, $link->resolved_at])->all(),
        ]);
        $lastEvent = last($decisionHistory);
        $current = data_get($currentDecision, 'decision');
        $reviewed = data_get($lastEvent, 'decision') === 'review_completed'
            && data_get($lastEvent, 'evidence') === $evidence
            && data_get($lastEvent, 'previous_decision') === $current;
        $reference = data_get($currentDecision, 'evidence') ?? data_get($lastEvent, 'evidence');
        $changed = (in_array($current, ['released', 'trend_recorded'], true) && $sampleEntry->qc_recheck_required_at !== null)
            || (filled($reference) && $reference !== $evidence);
        $needsReview = $decision === 'investigate_before_release'
            || ($outside > 0 && $decision !== 'trend_only')
            || ($reagents->isNotEmpty() && ($changed || $reagents->contains('impact', true)) && ! (in_array($current, ['released', 'trend_recorded'], true) && ! $changed))
            || ($trace->isNotEmpty() && ($changed || $trace->contains(fn (object $row): bool => isset($row->state))
                && ! in_array($current, ['released', 'trend_recorded'], true)))
            || ($environmental->isNotEmpty() && ! (in_array($current, ['released', 'trend_recorded'], true) && ! $changed))
            || ($proficiency->isNotEmpty() && ! (in_array($current, ['released', 'trend_recorded'], true) && ! $changed))
            || ($equipment->isNotEmpty() && ! ($current === 'released' && ! $changed))
            || ($current === 'released' && $changed)
            || in_array($clientInfo['conditioning_status'] ?? null, ['restricted', 'rejected'], true)
            || in_array($current, [...self::HOLDS, 'rejected'], true);
        $requiresReview = $needsReview && ! $reviewed && ! ($current === 'released' && ! $changed);
        $canReview = $requiresReview && ! $pendingReagents && ! $pendingTrace && ! $pendingEnvironment && ! $pendingProficiency && ! $pendingEquipment && ! $pendingCases && ! $inactive && $scopeComplete && ! $counterAnalysisCount
            && $current !== 'rejected';

        if ($inactive) {
            $status = 'inactive';
            $label = $sampleEntry->status === 'CANCELADO' ? 'Amostra cancelada' : 'Amostra descartada';
            $message = 'Consulte o histórico. Esta amostra já não admite uma nova decisão.';
        } elseif ($sampleEntry->collection_product_id && ! $sampleEntry->collectionProduct) {
            $status = 'requires_review';
            $label = 'Ligação à amostra por confirmar';
            $message = 'Não foi possível confirmar a ligação ao laboratório. Verifique a recepção antes de prosseguir.';
        } elseif ($pendingTrace) {
            $status = 'requires_review';
            $label = 'Rastreabilidade em avaliação';
            $message = 'Conclua a investigação do padrão e confirme a eficácia das acções associadas antes de rever o lote.';
        } elseif ($pendingReagents) {
            $status = 'requires_review';
            $label = 'Reagente em avaliação';
            $message = 'Conclua a avaliação do lote de reagente e reveja o impacto neste controlo antes de prosseguir.';
        } elseif ($pendingEnvironment) {
            $status = 'requires_review';
            $label = 'Desvio ambiental em avaliação';
            $message = 'Confirme a recuperação do ponto e a eficácia da não conformidade associada, se existir. Depois reveja o impacto neste lote.';
        } elseif ($pendingProficiency) {
            $status = 'requires_review';
            $label = 'Ensaio de proficiência em avaliação';
            $message = 'O método deste lote teve um resultado de proficiência a rever. Conclua o seguimento e reveja o impacto antes de decidir.';
        } elseif ($pendingEquipment) {
            $status = 'requires_review';
            $label = 'Equipamento em avaliação';
            $message = 'Conclua a avaliação do equipamento e reveja o impacto antes de libertar o lote ou registar a tendência.';
        } elseif ($pendingCases) {
            $status = 'requires_review';
            $label = 'Desvio de CQ em tratamento';
            $message = 'A eficácia das acções correctivas ainda não foi confirmada. Conclua a verificação antes de libertar o lote ou registar a tendência.';
        } elseif ($analyses->isEmpty() || $totalResults === 0) {
            $status = 'pending_results';
            $label = 'Aguardar resultados';
            $message = $analyses->isEmpty() ? 'Ainda não há análises ligadas a esta entrada. Verifique a recepção e o âmbito solicitado.' : 'As análises ainda não têm resultados. Consulte o processo da amostra.';
        } elseif (! $scopeComplete) {
            $status = 'awaiting_approval';
            $label = 'Aguardar verificação/aprovação';
            $message = match (true) {
                $insertedResults < $totalResults => 'Falta registar resultados. Consulte os parâmetros em falta nas análises abaixo.',
                $verifiedResults < $totalResults => 'Há resultados por verificar. Abra a análise correspondente para concluir a verificação.',
                $approvedResults < $totalResults => 'Há resultados verificados que ainda aguardam aprovação.',
                $analyses->contains('completed', false) => 'Os resultados estão aprovados. Conclua as análises ainda activas antes de libertar o lote.',
                default => 'Os resultados aprovados não confirmam todo o âmbito emitido. Confira os perfis, os parâmetros e as ligações no processo.',
            };
        } elseif ($counterAnalysisCount > 0) {
            $status = 'requires_review';
            $label = 'Contra-análise pendente';
            $message = 'Conclua as contra-análises em aberto antes de prosseguir.';
        } elseif ($current === 'rejected') {
            $status = 'requires_review';
            $label = 'Lote rejeitado';
            $message = 'Para reavaliar o lote, registe primeiro a abertura de uma investigação.';
        } elseif ($decision === 'trend_only' && ! $requiresReview) {
            $status = 'trend_only';
            $label = 'Apenas tendência';
            $message = 'O plano desta amostra serve para acompanhar tendências e não prevê libertação para uso.';
        } elseif ($requiresReview) {
            $status = 'requires_review';
            $label = $outside && $decision !== 'trend_only' ? 'Resultados fora dos limites' : 'Revisão técnica necessária';
            $message = match (true) {
                $decision === 'trend_only' => 'Documente a conclusão da revisão antes de encerrar o registo de tendência.',
                $outside > 0 => ($outside === 1 ? 'Há 1 resultado fora dos limites.' : "Há {$outside} resultados fora dos limites.")
                    .' Rejeite o lote ou documente a investigação que justifica outra decisão.',
                default => 'Documente a conclusão da investigação e a referência da evidência. A libertação exige uma decisão posterior.',
            };
        } else {
            $status = 'ready_for_release';
            $label = 'Âmbito aprovado';
            $message = $current === 'released' && ! $changed
                ? 'A decisão de libertação está registada no histórico.'
                : 'Todas as análises foram concluídas e o âmbito emitido foi verificado e aprovado. Confirme a conformidade antes de decidir.';
        }

        $canRelease = $status === 'ready_for_release' && ($current !== 'released' || $changed);
        $allowed = match (true) {
            $inactive => [],
            $current === 'rejected' => ['investigation_required'],
            default => [...self::HOLDS, 'rejected'],
        };
        if ($canRelease) {
            $allowed[] = 'released';
        }
        if ($canReview) {
            $allowed[] = 'review_completed';
        }
        if (in_array($status, ['ready_for_release', 'trend_only'], true)) {
            $allowed[] = 'trend_recorded';
        }

        return [
            'applies' => true,
            'allowed_decisions' => $allowed,
            'status' => $status,
            'label' => $label,
            'message' => $message,
            'decision' => $decision,
            'can_release' => $canRelease,
            'can_review' => $canReview,
            'reviewed' => $reviewed,
            'can_change' => ! $inactive,
            'scope_complete' => $scopeComplete,
            'pending_deviations' => $pendingCases,
            'outside_limits' => $outside,
            'trace_links' => $trace, 'pending_traceability' => $pendingTrace,
            'environmental_links' => $environmental,
            'pending_environmental' => $pendingEnvironment,
            'proficiency_links' => $proficiency, 'pending_proficiency' => $pendingProficiency,
            'pending_equipment' => $pendingEquipment,
            'reagent_links' => $reagents, 'pending_reagents' => $pendingReagents,
            'evidence_changed' => $changed,
            'recheck_required_at' => $sampleEntry->qc_recheck_required_at?->toIso8601String(),
            'evidence' => $evidence,
            'revision' => $this->evidence->fingerprint([$evidence, $currentDecision, count($decisionHistory), $lastEvent, $sampleEntry->qc_recheck_required_at]),
            'requires_full_approval' => true,
            'current_decision' => $currentDecision,
            'history' => $decisionHistory,
            'missing' => $missing->all(),
            'conditioning_status' => $clientInfo['conditioning_status'] ?? null,
            'totals' => [
                'analyses' => $analyses->count(),
                'completed' => $analyses->where('completed', true)->count(),
                'results' => $totalResults,
                'expected' => $issued->count(),
                'missing' => $missing->count(),
                'inserted' => $insertedResults,
                'verified' => $verifiedResults,
                'approved' => $approvedResults,
                'with_uncertainty' => $uncertaintyCount,
                'counter_analysis_requested' => $counterAnalysisCount,
            ],
        ];
    }
}
