<?php

namespace App\Support\Reports;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\User;
use Illuminate\Support\Collection;

final class CalibrationReport extends LaboratoryReport
{
    public function key(): string
    {
        return 'calibration';
    }

    public function title(): string
    {
        return 'Serviço de calibração';
    }

    public function question(): string
    {
        return 'Quantos instrumentos foram calibrados, em quanto tempo e quantos não cumpriam.';
    }

    public function group(): string
    {
        return 'Laboratório';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_calibrations');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $before = $period->before();
        $jobs = CalibrationJob::query()->where('lab_id', $scope->labId)->where('status', '!=', CalibrationJob::CANCELLED)
            ->where(fn ($query) => $query->whereBetween('received_at', [$before->from->toDateString(), $period->to->toDateString()])
                ->orWhereHas('certificates', fn ($certificates) => $certificates->whereBetween('issued_at', [$before->from, $period->to])))
            ->with(['customer:id,name', 'instrument:id,name,code,discipline', 'certificates:id,calibration_job_id,issued_at,status,number'])->get()
            ->each(fn (CalibrationJob $job) => $job->setAttribute('first_issued_at', $job->certificates->min('issued_at')));
        $now = $this->measure($jobs, $period);
        $then = $this->measure($jobs, $before);
        $late = CalibrationJob::query()->where('lab_id', $scope->labId)->whereIn('status', CalibrationJob::OPEN)->where('due_at', '<', today()->toDateString())->with(['customer:id,name', 'instrument:id,name,code'])->orderBy('due_at')->get();
        $amended = CalibrationCertificate::query()->where('lab_id', $scope->labId)->whereNotNull('replaces_id')->whereBetween('issued_at', $period->moments())->count();

        $sheet->figure('Instrumentos recebidos', $now['received'], 'count', $then['received']);
        $sheet->figure('Certificados emitidos', $now['issued'], 'count', $then['issued'], 'more', $amended ? $this->counted($amended, 'correcção', 'correcções').' a juntar' : '');
        $sheet->figure('Da recepção ao certificado', $now['days'], 'days', $then['days'], 'less', 'Mediana');
        $sheet->figure('Emitidos no prazo', $now['on_time'], 'percent', $then['on_time'], 'more');
        $sheet->figure('Não cumpriam a tolerância', $now['failed'], 'count', $then['failed'], null, 'Como chegaram ou depois de ajustar');
        if ($late->isNotEmpty()) {
            $sheet->finding($this->counted($late->count(), 'instrumento passou', 'instrumentos passaram').' o prazo e ainda não '.($late->count() === 1 ? 'tem' : 'têm').' certificado.', 'bad');
        }

        $sheet->chart('Instrumentos recebidos e certificados', 'column', array_values($period->steps()), [
            ['name' => 'Recebidos', 'data' => $this->perStep($period, $jobs, 'received_at')],
            ['name' => 'Certificados', 'data' => $this->perStep($period, $jobs, 'first_issued_at')],
        ]);
        $columns = fn (string $name): array => ['name' => [$name], 'received' => ['Recebidos', 'count'], 'issued' => ['Certificados', 'count'], 'days' => ['Até ao certificado', 'days'], 'failed' => ['Não cumpriam', 'count']];
        $rows = fn (callable $by): Collection => $jobs->groupBy($by)->map(fn (Collection $own, string $name): array => ['name' => $name, ...$this->measure($own, $period)])->filter(fn (array $row): bool => $row['received'] + $row['issued'] > 0)->sortByDesc('received');
        $sheet->table('Por cliente', $columns('Cliente'), $rows(fn (CalibrationJob $job): string => $job->customer?->name ?? 'Equipamento próprio'));
        $sheet->table('Por grandeza', $columns('Grandeza'), $rows(fn (CalibrationJob $job): string => CalibrationProcedure::DISCIPLINES[$job->instrument?->discipline] ?? 'Outra'));
        $sheet->table('Fora do prazo', ['number' => ['Ordem'], 'instrument' => ['Instrumento'], 'customer' => ['Cliente'], 'due' => ['Prazo', 'date']], $late->map(fn (CalibrationJob $job): array => [
            'number' => $job->number, 'instrument' => $job->instrument?->name, 'customer' => $job->customer?->name ?? 'Equipamento próprio', 'due' => $job->due_at, 'url' => route('calibration.jobs.show', $job->id),
        ]));
    }

    /**
     * @param  Collection<int, CalibrationJob>  $jobs
     * @return array{received: int, issued: int, days: ?float, on_time: ?float, failed: int}
     */
    private function measure(Collection $jobs, ReportPeriod $period): array
    {
        $issued = $jobs->filter(fn (CalibrationJob $job): bool => $period->holds($job->first_issued_at));
        $due = $issued->whereNotNull('due_at');

        return [
            'received' => $jobs->filter(fn (CalibrationJob $job): bool => $period->holds($job->received_at))->count(), 'issued' => $issued->count(),
            'days' => $this->median($issued->whereNotNull('received_at')->map(fn (CalibrationJob $job): float => (float) $job->received_at->startOfDay()->diffInDays($job->first_issued_at->copy()->startOfDay()))),
            'on_time' => $this->share($due->filter(fn (CalibrationJob $job): bool => $job->first_issued_at->toDateString() <= $job->due_at->toDateString())->count(), $due->count()),
            'failed' => $issued->filter(fn (CalibrationJob $job): bool => in_array($job->results['conformity'] ?? null, ['fail', 'conditional_fail'], true))->count(),
        ];
    }
}
