<?php

namespace App\Support\Reports;

use App\Models\ControlChart;
use App\Models\EnvironmentalCondition;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Services\ControlChartFeed;
use App\Services\ControlChartSignals;
use App\Services\ProficiencyFollowUp;
use App\Services\QualityControlDeviations;
use App\Support\ControlChartEvaluation;
use Illuminate\Database\Query\JoinClause;

final class QualityControlReport extends LaboratoryReport
{
    private const OUTCOMES = ['satisfactory' => 'Satisfatório', 'questionable' => 'Questionável', 'unsatisfactory' => 'Insatisfatório'];

    public function __construct(private readonly ControlChartFeed $feed) {}

    public function key(): string
    {
        return 'control';
    }

    public function title(): string
    {
        return 'Controlo da qualidade dos ensaios';
    }

    public function question(): string
    {
        return 'Se as cartas de controlo, as rondas de proficiência e as salas estiveram como deviam.';
    }

    public function group(): string
    {
        return 'Qualidade';
    }

    public function allows(User $reader): bool
    {
        return $reader->canAny(['view_control_charts', 'view_proficiency_tests', 'view_temperatures']);
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        if ($scope->reader->can('view_control_charts')) {
            $this->charts($sheet, $scope);
        }
        if ($scope->reader->can('view_proficiency_tests')) {
            $this->rounds($sheet, $scope);
        }
        if ($scope->reader->can('view_temperatures')) {
            $this->rooms($sheet, $scope);
        }
    }

    private function charts(ReportSheet $sheet, ReportScope $scope): void
    {
        $dates = $scope->period->dates();
        // A point is judged by the ones before it, so each chart is read whole and then cut to the period.
        $active = ControlChart::query()->where('lab_id', $scope->labId)->where('status', 'active')
            ->with('points.'.QualityControlDeviations::POINT_RELATION)
            ->with(['parameter:id,name', 'points:id,control_chart_id,value,replicate_a,replicate_b,excluded,measured_at,corrective_action,first_signal,sample_entry_id,result_id,paired_result_id'])
            ->orderBy('name')->get();
        $issues = $this->feed->openSourceIssues($scope->labId, $active);
        $charts = $active->map(function (ControlChart $chart) use ($dates, $issues): array {
            $points = collect(ControlChartSignals::evaluate($chart))
                ->filter(fn (array $point): bool => $point['measured_at_iso'] >= $dates[0] && $point['measured_at_iso'] <= $dates[1] && ! $point['excluded']);
            $sources = $points->filter(fn (array $point): bool => isset($issues[$chart->id][$point['id']]));
            $actions = $points->where('needs_action', true);
            $first = $sources->first() ?? $actions->first();

            return [
                'name' => $chart->name, 'parameter' => $chart->parameter?->name, 'points' => $points->count(),
                'out' => $points->where('state', ControlChartEvaluation::OUT_OF_CONTROL)->count(),
                'open' => $actions->count(), 'sources' => $sources->count(),
                'url' => route('control-charts.show', ['chart' => $chart->id, 'point' => $first['id'] ?? null]),
            ];
        });
        [$points, $out, $open, $sources] = [$charts->sum('points'), $charts->sum('out'), $charts->sum('open'), $charts->sum('sources')];
        $silent = $charts->where('points', 0);

        $sheet->figure('Pontos de controlo', $points, 'count', null, null, $this->counted($charts->count(), 'carta activa', 'cartas activas'));
        $sheet->figure('Fora de controlo', $out, 'count', null, 'less', $points ? ReportValue::text($this->share($out, $points), 'percent').' dos pontos' : '', $out > 0);
        if ($open > 0) {
            $sheet->finding($this->counted($open, 'sinal de controlo aguarda', 'sinais de controlo aguardam').' o registo de uma acção.', 'bad');
        }
        if ($sources > 0) {
            $sheet->finding($this->counted($sources, 'ponto tem', 'pontos têm').' a origem por confirmar. Reveja os resultados antes de recalcular os limites.', 'bad');
        }
        if ($silent->isNotEmpty()) {
            $sheet->finding($this->counted($silent->count(), 'carta activa ficou', 'cartas activas ficaram').' sem pontos no período: '.$silent->take(3)->pluck('name')->implode(', ').($silent->count() > 3 ? ' e outras' : '').'.');
        }
        $sheet->table('Cartas de controlo', [
            'name' => ['Carta'], 'parameter' => ['Parâmetro'], 'points' => ['Pontos', 'count'],
            'out' => ['Fora de controlo', 'count'], 'open' => ['Sem acção', 'count'], 'sources' => ['Origem por confirmar', 'count'],
        ], $charts->sortBy([['sources', 'desc'], ['open', 'desc'], ['out', 'desc']]),
            'Os sinais sem acção incluem os identificados antes de uma alteração dos limites ou da sequência de leituras.');
    }

    private function rounds(ReportSheet $sheet, ReportScope $scope): void
    {
        $rounds = ProficiencyTest::query()->where('lab_id', $scope->labId)->whereRaw('cast('.ProficiencyTest::DEADLINE_SQL.' as date) between ? and ?', $scope->period->dates())->orderByRaw(ProficiencyTest::DEADLINE_SQL.' desc')->with('findings.nonConformity')->get();
        $judged = $rounds->whereIn('outcome', array_keys(self::OUTCOMES));
        $bad = $judged->where('outcome', '!=', 'satisfactory');

        $sheet->figure('Rondas de proficiência', $rounds->count(), 'count', null, null, $judged->count().' avaliadas');
        $sheet->figure('Rondas satisfatórias', $this->share($judged->count() - $bad->count(), $judged->count()), 'percent', null, 'more', '', $bad->isNotEmpty());
        if ($bad->isNotEmpty()) {
            $sheet->finding($this->counted($bad->count(), 'ronda de proficiência teve', 'rondas de proficiência tiveram').' resultado a rever: '.$bad->take(3)->pluck('name')->implode(', ').'.', 'bad');
        }
        $sheet->table('Rondas de proficiência', ['name' => ['Ronda'], 'provider' => ['Organizador'], 'at' => ['Data', 'date'], 'outcome' => ['Resultado'], 'actions' => ['O que foi feito']], $rounds->map(fn (ProficiencyTest $round): array => [
            'name' => $round->name, 'provider' => $round->provider_name ?: $round->organizer_name, 'at' => $round->submission_deadline_at ?? $round->scheduled_at ?? $round->date,
            'outcome' => self::OUTCOMES[$round->outcome] ?? 'Por avaliar', 'actions' => ProficiencyFollowUp::summary($round), 'url' => route('proficiency_tests.show', $round->id),
        ]));
    }

    private function rooms(ReportSheet $sheet, ReportScope $scope): void
    {
        $previous = EnvironmentalCondition::query()->where('lab_id', $scope->labId)
            ->whereBetween('recorded_at', $scope->period->before()->moments())->toBase()
            ->selectRaw("count(*) as total, count(*) filter (where status in ('within_limits','critical')) as assessed,
                count(*) filter (where status = 'within_limits') as inside")->first();
        $areas = EnvironmentalCondition::query()->where('environmental_conditions.lab_id', $scope->labId)
            ->whereBetween('recorded_at', $scope->period->moments())
            ->leftJoin('environmental_deviations as resolved', fn (JoinClause $join) => $join
                ->on('resolved.condition_id', 'environmental_conditions.id')->on('resolved.lab_id', 'environmental_conditions.lab_id')
                ->whereNull('resolved.deleted_at')->where('resolved.state', 'verified'))
            ->groupBy('area', 'location')->toBase()
            ->selectRaw(<<<'SQL'
                concat_ws(' · ', area, location) as name, count(*) as readings,
                count(*) - count(*) filter (where status in ('within_limits','critical')) as pending,
                count(*) filter (where status = 'critical') as outside,
                count(*) filter (where status = 'critical' and resolved.id is null) as unresolved,
                min(temperature_c) as lowest, max(temperature_c) as highest,
                min(humidity_percent) as driest, max(humidity_percent) as dampest,
                min(pressure_kpa) as pressure_min, max(pressure_kpa) as pressure_max,
                min(co2_ppm) as co2_min, max(co2_ppm) as co2_max
                SQL)
            ->orderByDesc('unresolved')->orderByDesc('outside')->orderBy('name')->get();

        $pending = $areas->sum('pending');
        $assessed = $areas->sum('readings') - $pending;
        $outside = $areas->sum('outside');
        $sheet->figure('Leituras dentro dos limites', $this->share($assessed - $outside, $assessed), 'percent',
            $this->share($previous->inside, $previous->assessed), 'more',
            $this->counted($assessed, 'leitura avaliada', 'leituras avaliadas')." · {$pending} por avaliar", $outside > 0 || $pending > 0);
        $unresolved = $areas->sum('unresolved');
        $sheet->figure('Leituras ambientais', $assessed + $pending, 'count', $previous->total, null,
            "{$outside} fora dos limites · {$unresolved} por tratar", $unresolved > 0);
        $worst = $areas->first();
        if ($worst && $worst->outside > 0) {
            $sheet->finding("{$worst->name} teve ".$this->counted((int) $worst->outside, 'leitura', 'leituras')." fora dos limites em {$worst->readings} · {$worst->unresolved} por tratar.");
        }
        $columns = [
            'name' => ['Local'], 'readings' => ['Leituras', 'count'], 'outside' => ['Fora', 'count'],
            'unresolved' => ['Por tratar', 'count'], 'pending' => ['Por avaliar', 'count'],
        ];
        $sheet->table('Condições ambientais', $columns, $areas->map(fn (object $area): array => array_intersect_key((array) $area, $columns)));
        foreach ([
            'Temperatura e humidade' => ['lowest' => 'Temp. mínima, °C', 'highest' => 'Temp. máxima, °C', 'driest' => 'Humidade mínima, %', 'dampest' => 'Humidade máxima, %'],
            'Pressão e CO₂' => ['pressure_min' => 'Pressão mínima, kPa', 'pressure_max' => 'Pressão máxima, kPa', 'co2_min' => 'CO₂ mínimo, ppm', 'co2_max' => 'CO₂ máximo, ppm'],
        ] as $title => $ranges) {
            $rows = $areas->filter(fn (object $area): bool => array_filter(array_intersect_key((array) $area, $ranges), fn (mixed $value): bool => $value !== null) !== []);
            if ($rows->isNotEmpty()) {
                $columns = ['name' => ['Local']] + array_map(fn (string $label): array => [$label, 'decimal'], $ranges);
                $sheet->table($title, $columns, $rows->map(fn (object $area): array => array_intersect_key((array) $area, $columns)), 'Valores medidos no período.');
            }
        }
    }
}
