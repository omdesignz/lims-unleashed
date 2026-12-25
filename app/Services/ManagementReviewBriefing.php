<?php

namespace App\Services;

use App\Models\ManagementReview;
use App\Models\User;
use App\Models\VAPNonConformityAction;
use App\Models\VAPSampleEntry;
use App\Support\ComplaintQuery;
use App\Support\ManagementReviewInputs;
use App\Support\NonConformityQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

final class ManagementReviewBriefing
{
    public const TOPICS = [
        'internal_qc' => 'Controlo de qualidade interno', 'charts' => 'Cartas de controlo',
        'audits' => 'Auditorias', 'non_conformities' => 'Não conformidades',
        'corrective_actions' => 'Acções correctivas', 'previous' => 'Decisões anteriores',
        'samples' => 'Amostras recebidas', 'complaints' => 'Reclamações', 'satisfaction' => 'Satisfação dos clientes', 'occurrences' => 'Ocorrências',
        'objectives' => 'Objectivos da qualidade', 'risks' => 'Riscos e oportunidades',
        'environment' => 'Leituras fora dos limites', 'proficiency' => 'Ensaios de proficiência',
        'suppliers' => 'Avaliações de fornecedores', 'competence' => 'Competências autorizadas',
    ];

    public const ASSESSMENTS = [
        'reviewed' => 'Analisada', 'attention' => 'Requer intervenção', 'not_applicable' => 'Não aplicável',
    ];

    public function __construct(
        private readonly ManagementReviewInputs $inputs,
        private readonly AuditFindings $findings,
        private readonly InternalQualityControlQueue $quality,
        private readonly ControlChartSignals $charts,
        private readonly NonConformityQuery $cases,
        private readonly ReviewDecisionSources $sources,
        private readonly ManagementReviewDecisions $decisions,
    ) {}

    /**
     * @param  list<array<string,mixed>>  $commitments
     * @return array<string,mixed>
     */
    public function live(User $reader, ManagementReview $review, array $commitments = []): array
    {
        $lab = $review->lab_id;
        $pending = $this->decisions->pending($reader, $lab);
        $findings = $this->findings->pending($lab, $reader);
        $previous = $this->inputs->previous($review);
        $period = $this->inputs->period($review, $previous);
        $range = array_values($period);
        $dates = array_map(fn ($date): string => $date->toDateString(), $period);
        $earlier = collect($previous?->minutes['topics'] ?? [])->keyBy('key');
        $topics = collect($this->inputs->for($reader, $review, $findings, $period))->keyBy('key')->all();
        $links = [];

        if (ReviewDecisionSources::allowed($reader, 'internal_qc')) {
            $entries = VAPSampleEntry::query()->where('lab_id', $lab)->internalRawMaterialQualityControl();
            $totals = $this->quality->totals($entries);
            $count = (clone $entries)->whereBetween('received_at', $range)->count();
            $links['qc_entry'] = $this->quality->filter(clone $entries, 'open')
                ->orderByRaw("case when qc_recheck_required_at is not null then 0 when client_submitted_info->'qc_release'->>'decision' in ('quarantined', 'investigation_required') then 1 else 2 end")
                ->orderBy('received_at')->orderBy('id')->limit(5)->pluck('id')->all();
            $topics['internal_qc'] = [
                'key' => 'internal_qc', 'label' => self::TOPICS['internal_qc'], 'value' => $count,
                'detail' => 'Entradas de CQ recebidas no período', 'alert' => $totals['held'] > 0,
                'pending' => $totals['open'], 'attention' => $totals['held'],
                'work' => $totals['pending'].' por decidir · '.$totals['held'].' em retenção ou revisão',
                'url' => route('vap_samples.internal_qc', ['stage' => $totals['open'] ? 'open' : 'all']),
                'shortcuts' => [['label' => 'Desvios de CQ', 'url' => route('vap_non_conformities.index', ['scope' => 'qc'])]],
            ];
        }
        if (ReviewDecisionSources::allowed($reader, 'charts')) {
            $charts = $this->charts->overview($lab);
            $links['chart_point'] = array_filter([$charts['first']['point_id'] ?? null]);
            $topics['charts'] = [
                'key' => 'charts', 'label' => self::TOPICS['charts'], 'value' => $charts['active'], 'current' => true,
                'detail' => 'Cartas activas', 'pending' => $charts['open_actions'], 'late' => $charts['overdue'],
                'work' => $this->counted($charts['open_actions'], 'sinal por tratar', 'sinais por tratar')." · {$charts['overdue']} em atraso · "
                    .$this->counted($charts['source_issues'], 'origem a rever', 'origens a rever'),
                'alert' => $charts['open_actions'] + $charts['overdue'] + $charts['source_issues'] > 0,
                'url' => route('control-charts.index'),
            ];
        }

        $links['audit_check'] = $findings->sortBy(fn (array $row): int => match (true) {
            $row['follow_up']['stage'] === 'rework' => 0, $row['follow_up']['late'] => 1,
            $row['verdict'] === 'nonconform' => 2, default => 3,
        })->take(5)->pluck('id')->all();
        $topics['audits'] += [
            'pending' => $findings->count(), 'late' => $findings->where('follow_up.late', true)->count(),
            'work' => $findings->count().' por acompanhar · '.$findings->where('follow_up.late', true)->count().' em atraso',
            'shortcuts' => [['label' => 'Programa', 'url' => route('internal-audits.index', ['year' => $period['to']->year])]],
        ];

        if (isset($topics['satisfaction'])) {
            $work = app(SatisfactionRegister::class)->sources($lab);
            $late = $work->where('late', true)->count();
            $links['rating'] = $work->take(5)->pluck('id')->all();
            $topics['satisfaction']['alert'] = $work->isNotEmpty() || $topics['satisfaction']['alert'];
            $topics['satisfaction'] += [
                'pending' => $work->count(), 'late' => $late,
                'work' => $work->whereNull('owner')->count().' por atribuir · '.$late.' em atraso · '
                    .$work->where('status', 'waiting')->count().' aguardam cliente · '.$work->where('outdated', true)->count().' encerramentos a rever',
                'shortcuts' => [
                    ['label' => 'Por acompanhar', 'url' => route('ratings.index', ['scope' => 'pending'])],
                    ['label' => 'Em atraso', 'url' => route('ratings.index', ['scope' => 'overdue'])],
                    ['label' => 'Pontuações baixas', 'url' => route('ratings.index', ['scope' => 'low', 'start_date' => $dates['from'], 'end_date' => $dates['to']])],
                ],
            ];
        }
        if (isset($topics['complaints'])) {
            $complaints = app(ComplaintQuery::class)->pending($reader, $lab);
            $late = $complaints->where('late', true)->count();
            $links['complaint'] = $complaints->take(5)->pluck('id')->all();
            $topics['complaints']['alert'] = $complaints->isNotEmpty();
            $topics['complaints'] += [
                'pending' => $complaints->count(), 'late' => $late,
                'work' => $complaints->where('review', true)->count().' respostas por rever · '
                    .$complaints->where('status', 'resolved')->count().' em seguimento · '.$late.' em atraso · '
                    .$complaints->where('outdated', true)->count().' encerramentos a rever',
                'shortcuts' => [
                    ['label' => 'Em atraso', 'url' => route('complaints.index', ['scope' => 'overdue'])],
                    ['label' => 'Seguimento', 'url' => route('complaints.index', ['scope' => 'follow_up'])],
                    ['label' => 'Reabertas', 'url' => route('complaints.index', ['scope' => 'reopened'])],
                    ...($topics['complaints']['indicators']['missed'] ? [['label' => 'Respondidas fora do prazo',
                        'url' => route('complaints.index', ['scope' => 'missed', 'start_date' => $period['from']->toDateString(), 'end_date' => $period['to']->toDateString()])]] : []),
                ],
            ];
        }

        $allCases = $this->cases->query($lab, []);
        $stats = $this->cases->stats($allCases);
        $links['non_conformity'] = (clone $allCases)->where('status', '!=', 'closed')
            ->orderByRaw("(severity = 'critical') desc, due_date asc nulls last, id")->limit(5)->pluck('id')->all();
        $topics['non_conformities'] += [
            'pending' => $stats['open'] + $stats['awaiting'], 'late' => $stats['overdue'],
            'work' => "{$stats['open']} em aberto · {$stats['overdue']} em atraso · {$stats['awaiting']} por verificar ou encerrar",
            'shortcuts' => [
                ['label' => 'Em atraso', 'url' => route('vap_non_conformities.index', ['scope' => 'overdue'])],
                ['label' => 'Por verificar', 'url' => route('vap_non_conformities.index', ['scope' => 'awaiting'])],
            ],
        ];
        $topics['non_conformities']['alert'] = $topics['non_conformities']['alert'] || $stats['overdue'] > 0 || $stats['awaiting'] > 0;
        $tasks = $this->cases->pendingTasks($allCases, $reader->id);
        $work = (clone $tasks)->selectRaw("count(*) as total, count(*) filter (where overdue) as late,
            count(*) filter (where task = 'review') as waiting, count(*) filter (where task = 'rework') as failed")->first();
        $links['corrective_action'] = $tasks->orderByRaw("(task = 'rework') desc, overdue desc nulls last, deadline asc nulls last, id")
            ->limit(5)->pluck('id')->all();
        $activity = VAPNonConformityAction::query()->where('lab_id', $lab)
            ->whereHas('nonConformity', fn (Builder $query) => $query->where('lab_id', $lab))
            ->selectRaw('count(*) filter (where implemented_at between ? and ?) as executed,
                count(*) filter (where checked_at between ? and ? and was_effective is true) as effective,
                count(*) filter (where checked_at between ? and ? and was_effective is false) as failed', [...$range, ...$range, ...$range])->first();
        $topics['corrective_actions'] = [
            'key' => 'corrective_actions', 'label' => self::TOPICS['corrective_actions'], 'value' => (int) $activity->executed,
            'detail' => "Executadas no período · {$activity->effective} com eficácia confirmada · {$activity->failed} sem eficácia",
            'work' => $this->counted($work->total, 'pendente', 'pendentes')." · {$work->late} em atraso · {$work->waiting} por verificar · {$work->failed} sem eficácia",
            'pending' => (int) $work->total, 'late' => (int) $work->late, 'failed' => (int) $work->failed,
            'alert' => $work->failed + $work->late + $work->waiting + $activity->failed > 0,
            'url' => route('vap_non_conformities.index', ['tasks' => 'all']),
            'shortcuts' => [
                ['label' => 'Verificar eficácia', 'url' => route('vap_non_conformities.index', ['tasks' => 'review'])],
                ['label' => 'Sem eficácia', 'url' => route('vap_non_conformities.index', ['tasks' => 'rework'])],
            ],
        ];

        $prior = $pending->where('review.id', '!=', $review->id);
        $verified = $this->decisions->verifiedDuring($review, $range, $prior->where('outdated', true)->pluck('id')->all());
        $topics['previous'] = [
            'key' => 'previous', 'label' => self::TOPICS['previous'], 'value' => $prior->count(), 'current' => true,
            'detail' => 'Decisões em aberto de outras revisões', 'late' => $prior->where('late', true)->count(),
            'work' => $prior->where('late', true)->count().' em atraso · '.$prior->where('state', 'implemented')->count().' por verificar · '
                .$verified.' com eficácia confirmada no período',
            'verified' => $verified,
            'alert' => $prior->isNotEmpty(), 'url' => route('management-reviews.index', ['queue' => 'all']),
            'records' => $prior->take(5)->map(fn (array $row): array => [
                'reference' => $row['reference'], 'title' => Str::limit($row['decision'], 160), 'state' => $row['label'], 'url' => $row['url'],
                'owner' => $row['owner'], 'deadline' => $row['deadline'], 'late' => $row['late'],
            ])->values()->all(),
        ];
        foreach ($this->sources->load($reader, $lab, $links) as $record) {
            $topics[$record['input_key']]['records'][] = $record;
        }
        foreach ($topics as $key => &$topic) {
            $topic['previous_value'] = $earlier->get($key)['value'] ?? null;
            $topic['records'] ??= [];
            $topic['records'] = collect($topic['records'])->sortBy(fn (array $row): int => (int) array_search($row['id'] ?? null, $links[$row['type'] ?? ''] ?? [], true))->values()->all();
            $topic['version'] = hash('sha256', json_encode([$dates, $topic], JSON_THROW_ON_ERROR));
            $topic['assessment'] = $review->input_notes[$key] ?? null;
            $topic['changed'] = $topic['assessment'] && $topic['version'] !== $topic['assessment']['version'];
        }
        unset($topic);
        $ordered = collect(array_keys(self::TOPICS))->map(fn (string $key): ?array => $topics[$key] ?? null)->filter()->values()->all();

        $baseline = $previous ? [
            ...$previous->only(['id', 'reference', 'decisions', 'issue']), 'review_date' => $previous->review_date->toDateString(),
        ] : null;

        $plans = array_map(fn (array $row): array => [
            $row['revision'], $row['state'], $row['owner'], $row['restricted'], $row['needs_owner'],
            Arr::except($row['source'] ?? [], 'url'),
        ], $commitments);

        return [
            'previous' => $baseline, 'period' => $dates, 'topics' => $ordered,
            'previous_id' => $previous?->id,
            'fingerprint' => hash('sha256', json_encode([$lab, $review->id, $baseline, $dates, $plans, array_column($ordered, 'version')], JSON_THROW_ON_ERROR)),
        ];
    }

    private function counted(int $number, string $single, string $multiple): string
    {
        return $number.' '.($number === 1 ? $single : $multiple);
    }

    /**
     * An approved review keeps the figures that the participants discussed. A reader who lost access
     * to a topic also loses access to its captured notes, source references and metrics.
     *
     * @return array<string,mixed>
     */
    public function visible(User $reader, array $minutes): array
    {
        $topics = collect($minutes['topics'])->filter(fn (array $topic): bool => ReviewDecisionSources::allowed($reader, $topic['key']))->values()->all();

        $commitments = collect($minutes['commitments'] ?? [])->map(function (array $item) use ($reader): array {
            if (($item['input_key'] ?? null) && ! ReviewDecisionSources::allowed($reader, $item['input_key'])) {
                return [...$item, 'source' => null, 'input_key' => null, 'restricted' => true];
            }

            return $item;
        });

        return [
            'commitments' => $commitments->all(),
            'period' => $minutes['period'], 'topics' => $topics, 'previous_id' => $minutes['previous_id'] ?? null,
            'restricted' => count($topics) !== count($minutes['topics']) || $commitments->contains('restricted', true),
            ...Arr::only($minutes, ['captured_at', 'prepared_by', 'participants', 'leader', 'approver', 'previous', 'fingerprint']),
        ];
    }
}
