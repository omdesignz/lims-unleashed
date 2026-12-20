<?php

namespace App\Support\Reports;

use App\Models\ControlChart;
use App\Models\EnvironmentalCondition;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Support\ControlChartDocument;
use App\Support\ControlChartEvaluation;

final class QualityControlReport extends LaboratoryReport
{
    private const OUTCOMES = ['satisfactory' => 'Satisfatório', 'questionable' => 'Questionável', 'unsatisfactory' => 'Insatisfatório'];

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
        $charts = ControlChart::query()->where('lab_id', $scope->labId)->where('status', 'active')->with(['parameter:id,name', 'points' => fn ($points) => $points->orderBy('measured_at')->orderBy('id')])->orderBy('name')->get()
            ->map(function (ControlChart $chart) use ($dates): array {
                $points = collect((new ControlChartDocument($chart))->points())->filter(fn (array $point): bool => $point['measured_at_iso'] >= $dates[0] && $point['measured_at_iso'] <= $dates[1] && ! $point['excluded']);

                return [
                    'name' => $chart->name, 'parameter' => $chart->parameter?->name, 'points' => $points->count(),
                    'out' => $points->where('state', ControlChartEvaluation::OUT_OF_CONTROL)->count(), 'open' => $points->where('needs_action', true)->count(), 'url' => route('control-charts.show', $chart->id),
                ];
            });
        [$points, $out, $open] = [$charts->sum('points'), $charts->sum('out'), $charts->sum('open')];
        $silent = $charts->where('points', 0);

        $sheet->figure('Pontos de controlo', $points, 'count', null, null, $this->counted($charts->count(), 'carta activa', 'cartas activas'));
        $sheet->figure('Fora de controlo', $out, 'count', null, 'less', $points ? ReportValue::text($this->share($out, $points), 'percent').' dos pontos' : '', $out > 0);
        if ($open > 0) {
            $sheet->finding($this->counted($open, 'ponto fora de controlo não tem', 'pontos fora de controlo não têm').' acção registada.', 'bad');
        }
        if ($silent->isNotEmpty()) {
            $sheet->finding($this->counted($silent->count(), 'carta activa ficou', 'cartas activas ficaram').' sem pontos no período: '.$silent->take(3)->pluck('name')->implode(', ').($silent->count() > 3 ? ' e outras' : '').'.');
        }
        $sheet->table('Cartas de controlo', ['name' => ['Carta'], 'parameter' => ['Parâmetro'], 'points' => ['Pontos', 'count'], 'out' => ['Fora de controlo', 'count'], 'open' => ['Sem acção', 'count']], $charts->sortByDesc('out'));
    }

    private function rounds(ReportSheet $sheet, ReportScope $scope): void
    {
        $rounds = ProficiencyTest::query()->where('lab_id', $scope->labId)->whereRaw('cast('.ProficiencyTest::DEADLINE_SQL.' as date) between ? and ?', $scope->period->dates())->orderByRaw(ProficiencyTest::DEADLINE_SQL.' desc')->get();
        $judged = $rounds->whereIn('outcome', array_keys(self::OUTCOMES));
        $bad = $judged->where('outcome', '!=', 'satisfactory');

        $sheet->figure('Rondas de proficiência', $rounds->count(), 'count', null, null, $judged->count().' avaliadas');
        $sheet->figure('Rondas satisfatórias', $this->share($judged->count() - $bad->count(), $judged->count()), 'percent', null, 'more', '', $bad->isNotEmpty());
        if ($bad->isNotEmpty()) {
            $sheet->finding($this->counted($bad->count(), 'ronda de proficiência teve', 'rondas de proficiência tiveram').' resultado a rever: '.$bad->take(3)->pluck('name')->implode(', ').'.', 'bad');
        }
        $sheet->table('Rondas de proficiência', ['name' => ['Ronda'], 'provider' => ['Organizador'], 'at' => ['Data', 'date'], 'outcome' => ['Resultado'], 'actions' => ['O que foi feito']], $rounds->map(fn (ProficiencyTest $round): array => [
            'name' => $round->name, 'provider' => $round->provider_name ?: $round->organizer_name, 'at' => $round->submission_deadline_at ?? $round->scheduled_at ?? $round->date,
            'outcome' => self::OUTCOMES[$round->outcome] ?? 'Por avaliar', 'actions' => $round->corrective_actions, 'url' => route('proficiency_tests.show', $round->id),
        ]));
    }

    private function rooms(ReportSheet $sheet, ReportScope $scope): void
    {
        $count = fn (ReportPeriod $in): object => EnvironmentalCondition::query()->where('lab_id', $scope->labId)->whereBetween('recorded_at', $in->moments())->toBase()->selectRaw("count(*) as total, count(case when status = 'critical' then 1 end) as outside")->first();
        [$now, $then] = [$count($scope->period), $count($scope->period->before())];
        $areas = EnvironmentalCondition::query()->where('lab_id', $scope->labId)->whereBetween('recorded_at', $scope->period->moments())->groupBy('area')->toBase()
            ->selectRaw("area as name, count(*) as readings, count(case when status = 'critical' then 1 end) as outside, min(temperature_c) as lowest, max(temperature_c) as highest, min(humidity_percent) as driest, max(humidity_percent) as dampest")->get();

        $sheet->figure('Leituras dentro dos limites', $this->share($now->total - $now->outside, $now->total), 'percent', $this->share($then->total - $then->outside, $then->total), 'more', $this->counted((int) $now->total, 'leitura ambiental', 'leituras ambientais'), $now->outside > 0);
        $worst = $areas->sortByDesc('outside')->first();
        if ($worst && $worst->outside > 0) {
            $sheet->finding("{$worst->name} teve ".$this->counted((int) $worst->outside, 'leitura', 'leituras')." fora dos limites em {$worst->readings}.");
        }
        $sheet->table('Condições ambientais', ['name' => ['Local'], 'readings' => ['Leituras', 'count'], 'outside' => ['Fora', 'count'], 'lowest' => ['Temp. mínima, °C', 'decimal'], 'highest' => ['Temp. máxima, °C', 'decimal'], 'driest' => ['Humidade mínima, %', 'decimal'], 'dampest' => ['Humidade máxima, %', 'decimal']],
            $areas->sortByDesc('outside')->map(fn (object $area): array => (array) $area));
    }
}
