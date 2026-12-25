<?php

namespace App\Support\Reports;

use App\Models\Complaint;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\ObjectiveRegister;
use App\Support\NonConformityQuery;
use App\Support\QualityIndicators;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class QualityReport extends LaboratoryReport
{
    private const SEVERITIES = ['critical' => 'Crítica', 'high' => 'Alta', 'medium' => 'Média', 'low' => 'Baixa'];

    private const STATES = ['opened' => 'Aberta', 'in_progress' => 'Em tratamento', 'resolved' => 'Resolvida', 'closed' => 'Encerrada'];

    private const CATEGORIES = ['quality' => 'Qualidade', 'safety' => 'Segurança', 'environmental' => 'Ambiental', 'regulatory' => 'Regulamentar', 'other' => 'Outra'];

    /** Whose records each indicator is counted from. */
    private const READERS = [
        'customer_satisfaction' => 'view_ratings', 'low_ratings' => 'view_ratings',
        'samples_on_time' => 'view_samples', 'non_conformities_on_time' => 'view_occurrences', 'complaints' => 'view_occurrences',
        'corrective_actions_on_time' => 'view_occurrences', 'risk_measures_on_time' => 'view_occurrences', 'review_decisions_on_time' => 'view_occurrences',
        'proficiency_satisfactory' => 'view_proficiency_tests', 'environment_inside' => 'view_temperatures', 'audits_done' => 'view_occurrences', 'calibrations_on_time' => 'view_calibrations',
    ];

    public function __construct(private readonly QualityIndicators $indicators, private readonly NonConformityQuery $cases, private readonly ObjectiveRegister $objectives) {}

    public function key(): string
    {
        return 'quality';
    }

    public function title(): string
    {
        return 'Desempenho da qualidade';
    }

    public function question(): string
    {
        return 'Como evoluíram os indicadores, as não conformidades e as reclamações.';
    }

    public function group(): string
    {
        return 'Qualidade';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_occurrences');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $before = $period->before();
        $records = VAPNonConformity::query()->where('lab_id', $scope->labId)->where(fn ($query) => $query->whereBetween('reported_at', [$before->from, $period->to])
            ->orWhereBetween('resolved_at', [$before->from, $period->to])->orWhereIn('status', ['opened', 'in_progress']))
            ->get(['id', 'reported_at', 'resolved_at', 'status', 'severity', 'category', 'due_date', 'nc_number', 'title', 'assigned_to']);
        $opened = fn (ReportPeriod $in): Collection => $records->filter(fn (VAPNonConformity $one): bool => $in->holds($one->reported_at));
        $resolved = fn (ReportPeriod $in): Collection => $records->filter(fn (VAPNonConformity $one): bool => $in->holds($one->resolved_at));
        $days = fn (Collection $own): ?float => $this->median($own->filter(fn (VAPNonConformity $one): bool => $one->reported_at !== null && $one->resolved_at->gte($one->reported_at))->map(fn (VAPNonConformity $one): float => $one->reported_at->diffInHours($one->resolved_at) / 24));
        $late = $records->filter(fn (VAPNonConformity $one): bool => in_array($one->status, ['opened', 'in_progress'], true) && $one->due_date?->isBefore(today()))->sortBy('due_date');
        $complaints = fn (ReportPeriod $in): int => Complaint::query()->where('lab_id', $scope->labId)->whereBetween('received_at', $in->moments())->count();
        [$now, $then] = [$opened($period), $opened($before)];

        $sheet->figure('Não conformidades abertas', $now->count(), 'count', $then->count(), 'less');
        $sheet->figure('Resolvidas', $resolved($period)->count(), 'count', $resolved($before)->count(), 'more');
        $sheet->figure('Tempo até resolver', $days($resolved($period)), 'days', $days($resolved($before)), 'less', 'Mediana');
        $sheet->figure('Fora do prazo hoje', $late->count(), 'count', null, 'less', '', $late->isNotEmpty());
        $sheet->figure('Reclamações', $complaints($period), 'count', $complaints($before), 'less');

        $this->correctiveActions($sheet, $scope);

        if ($late->isNotEmpty()) {
            $sheet->finding($this->counted($late->count(), 'não conformidade passou', 'não conformidades passaram').' o prazo sem estar '.($late->count() === 1 ? 'resolvida' : 'resolvidas').'. A mais antiga é de '.$late->first()->due_date->format('d/m/Y').'.', 'bad');
        }
        $critical = $now->where('severity', 'critical')->count();
        if ($critical > 0) {
            $sheet->finding($this->counted($critical, 'não conformidade crítica', 'não conformidades críticas').' no período.', 'bad');
        }

        $sheet->chart('Não conformidades abertas e resolvidas', 'column', array_values($period->steps()), [
            ['name' => 'Abertas', 'data' => $this->perStep($period, $records, 'reported_at')],
            ['name' => 'Resolvidas', 'data' => $this->perStep($period, $records, 'resolved_at')],
        ]);
        $sheet->table('Indicadores', ['name' => ['Indicador'], 'now' => ['Período'], 'detail' => ['Contagem'], 'before' => ['Período anterior']], $this->indicators($scope));
        $this->objectiveResults($sheet, $scope);
        $sheet->table('Por categoria e gravidade', ['name' => ['Categoria'], ...array_map(fn (string $label): array => [$label, 'count'], self::SEVERITIES), 'total' => ['Total', 'count']],
            $now->groupBy('category')->map(fn (Collection $own, string $category): array => [
                'name' => self::CATEGORIES[$category] ?? ($category ?: 'Sem categoria'), ...collect(self::SEVERITIES)->map(fn (string $label, string $severity): int => $own->where('severity', $severity)->count())->all(), 'total' => $own->count(),
            ])->sortByDesc('total'));
        $sheet->table('Fora do prazo', ['number' => ['Número'], 'title' => ['Título'], 'severity' => ['Gravidade'], 'state' => ['Estado'], 'owner' => ['Responsável'], 'due' => ['Prazo', 'date']], $late->map(fn (VAPNonConformity $one): array => [
            'number' => $one->nc_number, 'title' => $one->title, 'severity' => self::SEVERITIES[$one->severity] ?? $one->severity, 'state' => self::STATES[$one->status] ?? $one->status,
            'owner' => $one->assigned_to, 'due' => $one->due_date, 'url' => route('vap_non_conformities.show', $one->id),
        ]));
    }

    private function objectiveResults(ReportSheet $sheet, ReportScope $scope): void
    {
        $items = $this->objectives->during($scope->reader, $scope->labId, $scope->period->from->toDateString(), $scope->period->to->toDateString())
            ->filter(fn (array $row): bool => $row['source'] === 'manual' || $scope->reader->can(self::READERS[$row['source']]));
        if ($items->isEmpty()) {
            return;
        }
        $sheet->table('Objectivos da qualidade', [
            'name' => ['Objectivo'], 'target' => ['Meta'], 'last' => ['Último valor'], 'met' => ['Na meta'], 'follow' => ['Seguimento hoje'],
        ], $items->sortByDesc(fn (array $row): bool => $row['late'] || $row['reopen'])->map(function (array $row): array {
            $number = fn (float $value): string => rtrim(rtrim(number_format($value, 4, ',', ' '), '0'), ',').($row['unit'] ? ' '.$row['unit'] : '');
            $work = array_filter([
                $row['label'], $row['pending'] ? $this->counted($row['pending'], 'desvio em aberto', 'desvios em aberto') : null,
                $row['missing'] ? $row['missing'].' por medir' : null, $row['assigned'],
            ]);

            return [
                'name' => $row['reference'].' · '.$row['title'],
                'target' => ($row['direction'] === 'at_least' ? '≥ ' : '≤ ').$number($row['target']),
                'last' => $row['last'] ? $number($row['last']['value']) : '—',
                'met' => ($row['measured'] ? $row['met'].' de '.$row['measured'] : '—')
                    .($row['absent'] ? ' · '.$this->counted($row['absent'], 'falta justificada', 'faltas justificadas') : ''),
                'follow' => implode(' · ', $work), 'url' => $row['url'],
            ];
        }), 'Só contam medições de períodos concluídos no intervalo. O seguimento inclui pendências anteriores.');
    }

    /** Each signed assessment counts in its own period, even after rework or archiving. */
    private function correctiveActions(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $before = $period->before();
        $assessments = VAPNonConformity::withTrashed()->where('lab_id', $scope->labId)->whereNotNull('plan_started_at')
            ->crossJoin(DB::raw('lateral jsonb_array_elements(workflow_history::jsonb) as event'))
            ->crossJoin(DB::raw("lateral jsonb_array_elements(event->'checks') as assessment"))
            ->whereRaw("event->>'action' = 'verify' and assessment->>'outcome' in ('effective', 'ineffective')")
            ->whereBetween(DB::raw("(event->>'at')::timestamptz"), [$before->from->toIso8601String(), $period->to->toIso8601String()])
            ->selectRaw("((event->>'at')::timestamptz at time zone ?)::date as reviewed,
                count(*) as total, count(*) filter (where assessment->>'outcome' = 'effective') as passed", [config('app.timezone')])
            ->groupBy('reviewed')->toBase()->get();

        $in = fn (ReportPeriod $dates): Collection => $assessments->whereBetween('reviewed', [$dates->from->toDateString(), $dates->to->toDateString()]);
        $current = $in($period);
        $previous = $in($before);
        $passed = $current->sum('passed');
        $total = $current->sum('total');
        $pending = $this->cases->pendingTasks($this->cases->query($scope->labId, []), $scope->reader->id);
        $late = $pending->where('overdue', true)->orderBy('deadline')->orderBy('id')->get(['id', 'nc_id', 'nc_number', 'corrective_action', 'deadline', 'task']);
        $sheet->figure('Avaliações eficazes', $this->share($passed, $total), 'percent',
            $this->share($previous->sum('passed'), $previous->sum('total')), 'more', $passed.' de '.$total.' avaliações por acção');
        $sheet->figure('Acções em atraso hoje', $late->count(), 'count', null, 'less', 'Execução ou verificação', $late->isNotEmpty());
        if ($total > $passed) {
            $sheet->finding($this->counted($total - $passed, 'avaliação de eficácia exigiu', 'avaliações de eficácia exigiram').' nova intervenção. Cada verificação conta no período em que foi registada.', 'wait');
        }
        if ($late->isNotEmpty()) {
            $sheet->table('Acções correctivas em atraso', [
                'number' => ['Dossier'], 'action' => ['Acção correctiva'], 'step' => ['Etapa'], 'due' => ['Prazo', 'date'],
            ], $late->map(fn (object $item): array => [
                'number' => $item->nc_number.' · #'.$item->id, 'action' => $item->corrective_action,
                'step' => match ($item->task) {
                    'review' => 'Verificar eficácia', 'rework' => 'Rever intervenção', 'draft' => 'Completar plano',
                    'resolve' => 'Concluir resolução', default => 'Executar',
                },
                'due' => substr($item->deadline, 0, 10),
                'url' => route('vap_non_conformities.show', ['nonConformity' => $item->nc_id, 'action' => $item->id]),
            ]), 'Situação actual, independentemente do período de relato.');
        }
    }

    /** @return list<array<string, string>> */
    private function indicators(ReportScope $scope): array
    {
        $before = $scope->period->before();

        return collect(QualityIndicators::CATALOGUE)->filter(fn (array $one, string $key): bool => $scope->reader->can(self::READERS[$key]))->map(function (array $one, string $key) use ($scope, $before): array {
            $now = $this->indicators->value($key, $scope->labId, $scope->period->from, $scope->period->to);
            $then = $this->indicators->value($key, $scope->labId, $before->from, $before->to);
            $format = $one[1] === '%' ? 'percent' : 'count';

            return ['name' => $one[0], 'now' => ReportValue::text($now['value'], $format), 'detail' => $now['detail'], 'before' => ReportValue::text($then['value'], $format)];
        })->values()->all();
    }
}
