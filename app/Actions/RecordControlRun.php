<?php

namespace App\Actions;

use App\Models\ControlChart;
use App\Services\ControlChartSignals;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Support\ControlChartEvaluation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class RecordControlRun
{
    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access) {}

    /**
     * @param  array{measured_at:string,run_reference?:?string,notes?:?string,entries:list<array{chart_id:int,value?:?numeric,replicate_a?:?numeric,replicate_b?:?numeric}>}  $run
     * @return array{out:list<string>, warnings:list<string>, unevaluated:list<string>}
     */
    public function execute(int $labId, int $userId, array $run): array
    {
        return DB::transaction(function () use ($labId, $userId, $run): array {
            $operator = $this->access->operator($userId, $labId, 'edit_control_charts');
            $charts = ControlChart::query()->where('lab_id', $labId)->where('status', 'active')
                ->whereIn('id', array_column($run['entries'], 'chart_id'))
                ->orderBy('id')->lockForUpdate()->with('points')->get()->keyBy('id');
            $errors = [];
            foreach ($run['entries'] as $index => $entry) {
                $chart = $charts->get($entry['chart_id']);
                if (! $chart) {
                    $errors["entries.{$index}.chart_id"] = 'A carta não está activa neste laboratório.';

                    continue;
                }

                foreach (['value', 'replicate_a', 'replicate_b'] as $field) {
                    $required = $chart->isRange() ? $field !== 'value' : $field === 'value';
                    if ($required && ! isset($entry[$field])) {
                        $errors["entries.{$index}.{$field}"] = 'Falta este valor.';
                    } elseif (! $required && isset($entry[$field])) {
                        $errors["entries.{$index}.{$field}"] = 'Este campo não pertence ao tipo de carta escolhido.';
                    }
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            $recorded = [];
            $measuredAt = CarbonImmutable::parse($run['measured_at'])->setTimezone(config('app.timezone'));
            foreach ($run['entries'] as $entry) {
                $chart = $charts->get($entry['chart_id']);
                if ($chart->points->last()?->measured_at?->gt($measuredAt)) {
                    ControlChartSignals::capture($chart);
                }

                $point = $chart->points()->create([
                    'measured_at' => $measuredAt,
                    'run_reference' => $run['run_reference'] ?? null,
                    'notes' => $run['notes'] ?? null,
                    'replicate_a' => $chart->isRange() ? $entry['replicate_a'] : null,
                    'replicate_b' => $chart->isRange() ? $entry['replicate_b'] : null,
                    'value' => $chart->isRange() ? abs((float) $entry['replicate_a'] - (float) $entry['replicate_b']) : $entry['value'],
                    'recorded_by_id' => $operator->id,
                ]);
                if (! $point->exists) {
                    throw new LogicException('Não foi possível registar a corrida completa.');
                }

                $recorded[$chart->id] = $point->id;
            }

            $summary = ['out' => [], 'warnings' => [], 'unevaluated' => []];
            $charts->load('points');
            foreach ($charts as $chart) {
                $signals = ControlChartSignals::capture($chart);
                $reading = collect($signals)->firstWhere('id', $recorded[$chart->id]);
                $group = match ($reading['state']) {
                    ControlChartEvaluation::OUT_OF_CONTROL => 'out',
                    ControlChartEvaluation::WARNING => 'warnings',
                    ControlChartEvaluation::NOT_EVALUATED => 'unevaluated',
                    default => null,
                };
                if ($group) {
                    $summary[$group][] = $chart->name;
                }
            }

            return $summary;
        }, 3);
    }
}
