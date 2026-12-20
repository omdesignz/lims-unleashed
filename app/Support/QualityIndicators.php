<?php

namespace App\Support;

use App\Models\CalibrationJob;
use App\Models\Complaint;
use App\Models\EnvironmentalCondition;
use App\Models\InternalAudit;
use App\Models\ProficiencyTest;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Carbon\CarbonImmutable;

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
        'complaints' => ['Reclamações recebidas', '', 'at_most', 'Reclamações recebidas no período.'],
        'proficiency_satisfactory' => ['Rondas de proficiência satisfatórias', '%', 'at_least', 'Rondas do período já avaliadas.'],
        'environment_inside' => ['Leituras ambientais dentro dos limites', '%', 'at_least', 'Leituras registadas no período.'],
        'audits_done' => ['Auditorias realizadas como previsto', '%', 'at_least', 'Auditorias com fim previsto no período e já encerradas.'],
        'calibrations_on_time' => ['Calibrações entregues no prazo', '%', 'at_least', 'Calibrações com prazo no período emitidas até esse dia.'],
    ];

    /** @return array{value: ?float, detail: string} */
    public function value(string $key, int $labId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [$from->toDateString(), $to->toDateString()];
        $moments = [$from->startOfDay(), $to->endOfDay()];

        return match ($key) {
            'samples_on_time' => $this->share(...SampleDeadline::kept(VAPSampleEntry::query()->where('lab_id', $labId), ...$dates)),
            'non_conformities_on_time' => $this->share(...$this->counted(VAPNonConformity::query()->where('lab_id', $labId)->whereBetween('due_date', $moments)
                ->toBase()->selectRaw('count(*) as total, count(case when cast(resolved_at as date) <= cast(due_date as date) then 1 end) as met')->first())),
            'complaints' => ['value' => (float) Complaint::query()->where('lab_id', $labId)->whereBetween('received_at', $moments)->count(), 'detail' => ''],
            'proficiency_satisfactory' => $this->share(...$this->counted(ProficiencyTest::query()->where('lab_id', $labId)
                ->whereRaw('cast('.ProficiencyTest::DEADLINE_SQL.' as date) between ? and ?', $dates)->whereIn('outcome', ['satisfactory', 'questionable', 'unsatisfactory'])
                ->toBase()->selectRaw("count(*) as total, count(case when outcome = 'satisfactory' then 1 end) as met")->first())),
            'environment_inside' => $this->share(...$this->counted(EnvironmentalCondition::query()->where('lab_id', $labId)->whereBetween('recorded_at', $moments)
                ->toBase()->selectRaw("count(*) as total, count(case when status is distinct from 'critical' then 1 end) as met")->first())),
            'audits_done' => $this->share(...$this->counted(InternalAudit::query()->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED)->whereBetween('planned_until', $dates)
                ->toBase()->selectRaw("count(*) as total, count(case when status = 'closed' then 1 end) as met")->first())),
            'calibrations_on_time' => $this->calibrations($labId, $dates),
        };
    }

    /**
     * @param  array{string, string}  $dates
     * @return array{value: ?float, detail: string}
     */
    private function calibrations(int $labId, array $dates): array
    {
        $jobs = CalibrationJob::query()->where('lab_id', $labId)->where('status', '!=', CalibrationJob::CANCELLED)->whereBetween('due_at', $dates)->with('certificates:id,calibration_job_id,issued_at')->get();

        return $this->share($jobs->count(), $jobs->filter(function (CalibrationJob $job): bool {
            $issued = $job->certificates->pluck('issued_at')->filter()->min();

            return $issued !== null && $issued->toDateString() <= $job->due_at->toDateString();
        })->count());
    }

    /** @return array{int, int} */
    private function counted(object $row): array
    {
        return [(int) $row->total, (int) $row->met];
    }

    /** @return array{value: ?float, detail: string} */
    private function share(int $total, int $met): array
    {
        return $total === 0 ? ['value' => null, 'detail' => 'Sem registos no período'] : ['value' => round($met / $total * 100, 1), 'detail' => "{$met} de {$total}"];
    }
}
