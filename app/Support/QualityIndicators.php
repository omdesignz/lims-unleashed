<?php

namespace App\Support;

use App\Models\CalibrationJob;
use App\Models\Complaint;
use App\Models\EnvironmentalCondition;
use App\Models\InternalAudit;
use App\Models\ManagementReviewDecision;
use App\Models\ProficiencyTest;
use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\Rating;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use App\Models\VAPSampleEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Figures an objective can follow without anybody typing them: each one is counted from the
 * records of the laboratory in the period asked for.
 */
final class QualityIndicators
{
    /** key => [label, unit, direction, what is counted] */
    public const CATALOGUE = [
        'samples_on_time' => ['Amostras concluídas no prazo', '%', 'at_least', 'Amostras com prazo no período cuja análise terminou até esse dia.'],
        'non_conformities_on_time' => ['Não conformidades resolvidas no prazo', '%', 'at_least', 'Não conformidades com prazo no período resolvidas até esse dia.'],
        'corrective_actions_on_time' => ['Acções correctivas executadas no prazo', '%', 'at_least', 'Acções correctivas com prazo no período e execução até à data e hora previstas.'],
        'risk_measures_on_time' => ['Medidas de riscos e oportunidades no prazo', '%', 'at_least', 'Medidas com prazo no período concluídas até ao dia previsto.'],
        'review_decisions_on_time' => ['Decisões da gestão executadas no prazo', '%', 'at_least', 'Decisões aprovadas e não revogadas com prazo no período e execução até ao dia previsto.'],
        'customer_satisfaction' => ['Satisfação dos clientes', '%', 'at_least', 'Respostas do portal com média de pelo menos 4 em 5 e nenhum critério abaixo de 3. Cada avaliação conta uma vez, pela data de resposta.'],
        'low_ratings' => ['Avaliações com pontuação baixa', '%', 'at_most', 'Respostas do portal com pelo menos um critério de 1 ou 2 em 5, sobre o total de avaliações recebidas no período.'],
        'complaints' => ['Reclamações recebidas', '', 'at_most', 'Reclamações recebidas no período.'],
        'proficiency_satisfactory' => ['Rondas de proficiência satisfatórias', '%', 'at_least', 'Rondas do período já avaliadas.'],
        'environment_inside' => ['Leituras ambientais dentro dos limites', '%', 'at_least', 'Leituras avaliadas no período, excluindo as que têm limites incompletos.'],
        'audits_done' => ['Auditorias previstas já encerradas', '%', 'at_least', 'Auditorias com fim previsto no período e já encerradas.'],
        'calibrations_on_time' => ['Calibrações entregues no prazo', '%', 'at_least', 'Calibrações com prazo no período emitidas até esse dia.'],
    ];

    /** @return array{value: ?float, detail: string} */
    public function value(string $key, int $labId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $from->toDateString();

        return $this->series($key, $labId, [['start' => $from, 'from' => $from, 'end' => $to]])[$start];
    }

    /**
     * Aggregate once for the whole time series. Only the first and last calendar
     * buckets can be partial. A count of zero is meaningful, an empty ratio is not.
     *
     * @param  list<array{start:CarbonImmutable,from:CarbonImmutable,end:CarbonImmutable}>  $periods
     * @return array<string,array{value:?float,detail:string}>
     */
    public function series(string $key, int $labId, array $periods): array
    {
        if (! $periods) {
            return [];
        }
        $first = $periods[0]['from'];
        $last = $periods[array_key_last($periods)]['end']->min(CarbonImmutable::today());
        [$query, $day, $success] = match ($key) {
            'samples_on_time' => [
                VAPSampleEntry::query()->where('status', '!=', 'CANCELADO'), SampleDeadline::DUE,
                "to_char(analysis_end_date, 'YYYY-MM-DD') <= ".SampleDeadline::DUE,
            ],
            'non_conformities_on_time', 'corrective_actions_on_time', 'risk_measures_on_time', 'review_decisions_on_time' => $this->deadlineQuery($key, $labId),
            'customer_satisfaction', 'low_ratings' => [
                Rating::query()->where('channel', 'portal')->where('score_count', '>', 0), 'created_at',
                $key === 'customer_satisfaction' ? Rating::SATISFIED : 'lowest_score <= 2',
            ],
            'complaints' => [Complaint::query(), 'received_at', 'true'],
            'proficiency_satisfactory' => [
                ProficiencyTest::query()->whereIn('outcome', ['satisfactory', 'questionable', 'unsatisfactory']),
                ProficiencyTest::DEADLINE_SQL, "outcome = 'satisfactory'",
            ],
            'environment_inside' => [EnvironmentalCondition::query()->whereIn('status', ['critical', 'within_limits']), 'recorded_at', "status = 'within_limits'"],
            'audits_done' => [InternalAudit::query()->where('status', '!=', InternalAudit::CANCELLED), 'planned_until', "status = 'closed'"],
            'calibrations_on_time' => [
                CalibrationJob::query()->where('status', '!=', CalibrationJob::CANCELLED), 'due_at',
                'exists (select 1 from calibration_certificates c where c.calibration_job_id = calibration_jobs.id and c.lab_id = calibration_jobs.lab_id and cast(c.issued_at as date) <= cast(calibration_jobs.due_at as date))',
            ],
        };
        $counts = $query->where('lab_id', $labId)
            ->whereRaw("cast({$day} as date) between ? and ?", [$first->toDateString(), $last->toDateString()])
            ->selectRaw("to_char(cast({$day} as date), 'YYYY-MM') as bucket, count(*) as total, count(*) filter (where {$success}) as met")
            ->groupBy('bucket')->toBase()->get()->keyBy('bucket');
        $results = [];
        foreach ($periods as $period) {
            $total = $met = 0;
            for ($month = $period['from']->startOfMonth(); $month->lte($period['end']); $month = $month->addMonth()) {
                $count = $counts->get($month->format('Y-m'));
                $total += $count->total ?? 0;
                $met += $count->met ?? 0;
            }
            $results[$period['start']->toDateString()] = match (true) {
                $key === 'complaints' => ['value' => (float) $total, 'detail' => ''],
                $total === 0 => ['value' => null, 'detail' => 'Sem registos no período'],
                default => ['value' => round($met / $total * 100, 4), 'detail' => "{$met} de {$total}"],
            };
        }

        return $results;
    }

    public static function canViewDeadlines(User $reader, string $key): bool
    {
        return match ($key) {
            'risk_measures_on_time' => $reader->canAny(QualityRisk::READ),
            'non_conformities_on_time', 'corrective_actions_on_time', 'review_decisions_on_time' => $reader->can('view_occurrences'),
            default => false,
        };
    }

    /** @return array{Builder,string,string,string} */
    private function deadlineQuery(string $key, int $lab): array
    {
        [$query, $day, $done] = match ($key) {
            'non_conformities_on_time' => [VAPNonConformity::query(), 'due_date', 'resolved_at'],
            'corrective_actions_on_time' => [
                VAPNonConformityAction::query()->whereHas('nonConformity', fn (Builder $query) => $query->withTrashed()->where('lab_id', $lab)),
                'due_at', 'implemented_at',
            ],
            'risk_measures_on_time' => [
                QualityRiskMeasure::query()->whereHas('risk', fn (Builder $query) => $query->withTrashed()->where('lab_id', $lab)),
                'due_on', 'completed_at',
            ],
            'review_decisions_on_time' => [
                ManagementReviewDecision::query()->whereNotNull('activated_at')->where('status', '!=', 'withdrawn')
                    ->whereHas('review', fn (Builder $query) => $query->where('lab_id', $lab)),
                'due_on', 'implemented_at',
            ],
        };

        $success = $key === 'corrective_actions_on_time'
            ? "{$done} <= {$day}"
            : "cast({$done} as date) <= cast({$day} as date)";

        return [$query, $day, $success, $done];
    }

    /**
     * Show outstanding and late items first, using the same scope and calendar
     * boundary as the series. Only fetch the selected period on demand.
     *
     * @param  array{from:CarbonImmutable,end:CarbonImmutable}  $period
     * @return array{page:int,more:bool,rows:list<array<string,mixed>>}
     */
    public function deadlines(User $reader, string $key, int $lab, array $period): array
    {
        abort_unless(self::canViewDeadlines($reader, $key), 403);
        [$query, $day, $success, $done] = $this->deadlineQuery($key, $lab);
        $items = $query->where('lab_id', $lab)
            ->whereRaw("cast({$day} as date) between ? and ?", [$period['from']->toDateString(), $period['end']->min(CarbonImmutable::today())->toDateString()])
            ->when($key === 'corrective_actions_on_time', fn (Builder $q) => $q->with(['nonConformity' => fn ($parent) => $parent->withTrashed()->where('lab_id', $lab)->select('id', 'nc_number', 'deleted_at')]))
            ->when($key === 'risk_measures_on_time', fn (Builder $q) => $q->with(['risk' => fn ($parent) => $parent->withTrashed()->where('lab_id', $lab)->select('id', 'kind', 'deleted_at')]))
            ->orderByRaw("case when {$done} is null then 0 when {$success} then 2 else 1 end")
            ->orderBy($day)->orderBy('id')->simplePaginate(8);

        return [
            'page' => $items->currentPage(), 'more' => $items->hasMorePages(),
            'rows' => $items->getCollection()->map(function (VAPNonConformity|VAPNonConformityAction|QualityRiskMeasure|ManagementReviewDecision $record) use ($day, $done): array {
                [$reference, $title, $url] = match (true) {
                    $record instanceof VAPNonConformity => [$record->nc_number, $record->title, route('vap_non_conformities.show', $record)],
                    $record instanceof VAPNonConformityAction => [
                        $record->nonConformity->nc_number.' · #'.$record->id, $record->corrective_action ?: $record->correction,
                        $record->nonConformity->trashed() ? null : route('vap_non_conformities.show', ['nonConformity' => $record->nc_id, 'action' => $record->id]),
                    ],
                    $record instanceof QualityRiskMeasure => [
                        $record->risk->reference(), $record->description, $record->risk->trashed() ? null : route('risks.show', $record->risk_id),
                    ],
                    $record instanceof ManagementReviewDecision => [$record->reference(), $record->decision, $record->url()],
                };
                $timed = $record instanceof VAPNonConformityAction;
                $date = $timed ? $record->{$day}->toIso8601String() : $record->{$day}->toDateString();
                $completed = $timed ? $record->{$done}?->toIso8601String() : $record->{$done}?->toDateString();

                return [
                    'id' => $record->id, 'reference' => $reference, 'title' => Str::limit((string) $title, 160), 'url' => $url,
                    'due' => $date, 'completed' => $completed, 'timed' => $timed,
                    'on_time' => $completed !== null && ($timed ? $record->{$done}->lte($record->{$day}) : $completed <= $date),
                ];
            })->values()->all(),
        ];
    }
}
