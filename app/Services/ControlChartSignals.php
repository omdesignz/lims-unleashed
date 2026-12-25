<?php

namespace App\Services;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Support\ControlChartEvaluation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class ControlChartSignals
{
    public function __construct(private readonly ControlChartFeed $feed) {}

    /** @return list<array<string, mixed>> */
    public static function evaluate(ControlChart $chart): array
    {
        $points = $chart->points->values();
        $points->loadMissing(QualityControlDeviations::POINT_RELATION);
        $evaluations = ControlChartEvaluation::evaluate(
            $points->map(fn (ControlChartPoint $point): array => ['value' => $point->value, 'excluded' => $point->excluded])->all(),
            $chart->limits()
        );

        return $points->map(function (ControlChartPoint $point, int $index) use ($evaluations, $chart): array {
            $evaluation = $evaluations[$index];
            $previous = $point->first_signal;
            $case = $point->deviations->firstWhere('lab_id', $chart->lab_id);
            $out = $evaluation['state'] === ControlChartEvaluation::OUT_OF_CONTROL;

            return [
                ...$evaluation,
                'id' => $point->id,
                'sequence' => $index + 1,
                'measured_at' => $point->measured_at?->format('d/m/Y'),
                'measured_at_iso' => $point->measured_at?->toDateString(),
                'measured_at_time' => $point->measured_at?->toDateTimeString(),
                'value' => $point->value,
                'excluded' => $point->excluded,
                'state_label' => ControlChartEvaluation::STATES[$evaluation['state']],
                'rule_labels' => self::labels($evaluation['rules']),
                'action_rule_labels' => self::labels($evaluation['rules'] ?: ($previous['rules'] ?? [])),
                'historical_signal' => ! $out && $previous !== null,
                'needs_action' => ! $point->excluded && ($case
                    ? ! $case->verified_at
                    : (($out || $previous !== null) && blank($point->corrective_action))),
                'case_verified' => $case?->verified_at !== null,
                'case_pending' => $case && ! $case->verified_at,
            ];
        })->all();
    }

    /**
     * Capture the first known signal while holding the chart lock, before a
     * reclassification and again after it. Reading or exporting never writes.
     *
     * @return list<array<string, mixed>>
     */
    public static function capture(ControlChart $chart): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('A avaliação deve ser guardada na transacção da carta.');
        }

        $signals = self::evaluate($chart);
        $limits = $chart->limits();
        $window = [];
        $positions = [];
        foreach ($chart->points->values() as $index => $point) {
            if ($point->excluded) {
                continue;
            }

            $window[] = $point->id;
            $positions[] = $index + 1;
            if (count($window) > ControlChartEvaluation::SHIFT_WINDOW) {
                array_shift($window);
                array_shift($positions);
            }

            $signal = $signals[$index];
            if ($point->first_signal !== null || $signal['state'] !== ControlChartEvaluation::OUT_OF_CONTROL) {
                continue;
            }

            $snapshot = [
                'captured_at' => now()->toIso8601String(),
                'limits' => $limits,
                'rules' => $signal['rules'],
                'zone' => $signal['zone'],
                'sequence' => $signal['sequence'],
                'window' => $window,
                'window_sequences' => $positions,
                'unit' => $chart->unit,
            ];
            $point->first_signal = $snapshot;
            if (! $point->save()) {
                throw new LogicException('Não foi possível preservar o sinal da carta.');
            }
        }

        return $signals;
    }

    /** @param list<string> $rules
     * @return list<string> */
    public static function labels(array $rules): array
    {
        return array_map(fn (string $rule): string => ControlChartEvaluation::RULES[$rule] ?? $rule, $rules);
    }

    /** @param array<string,mixed> $signal */
    public static function revision(ControlChart $chart, ControlChartPoint $point, array $signal, ?string $sourceIssue): string
    {
        return hash_hmac('sha256', json_encode([
            $chart->id, $chart->lab_id, $chart->status, $chart->limits(), $chart->unit, $chart->name,
            $point->getAttributes(), $signal['state'], $signal['rules'], $signal['sequence'], $sourceIssue, $signal['case_verified'], $signal['case_pending'],
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function limitsRevision(ControlChart $chart): string
    {
        return hash_hmac('sha256', json_encode([
            $chart->getAttributes(),
            $chart->points->map(fn (ControlChartPoint $point): array => $point->getAttributes())->all(),
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function dueAt(ControlChart $chart, ?string $latest): ?string
    {
        if (! $chart->control_interval_days || $chart->status !== 'active') {
            return null;
        }

        return CarbonImmutable::parse($latest ?? $chart->created_at)->addDays($chart->control_interval_days)->toDateString();
    }

    /** @return array{active:int, open_actions:int, source_issues:int, overdue:int, unset:int, warnings:int, first:?array<string,mixed>} */
    public function overview(int $labId): array
    {
        $today = today()->toDateString();
        $overview = ['active' => 0, 'open_actions' => 0, 'source_issues' => 0, 'overdue' => 0, 'unset' => 0, 'warnings' => 0, 'first' => null];
        ControlChart::query()->where('lab_id', $labId)->where('status', 'active')
            ->with('points.'.QualityControlDeviations::POINT_RELATION)
            ->with('points:id,control_chart_id,value,replicate_a,replicate_b,excluded,measured_at,corrective_action,first_signal,sample_entry_id,result_id,paired_result_id')
            ->chunkById(50, function (Collection $charts) use (&$overview, $today, $labId): void {
                $sources = $this->feed->openSourceIssues($labId, $charts);
                foreach ($charts as $chart) {
                    $overview['active']++;
                    $overview['source_issues'] += count($sources[$chart->id] ?? []);
                    $signals = collect(self::evaluate($chart));
                    $latest = $signals->where('excluded', false)->last();
                    $open = $signals->where('needs_action', true);
                    $due = self::dueAt($chart, $latest['measured_at_iso'] ?? null);
                    $overview['open_actions'] += $open->count();
                    $overview['overdue'] += (int) ($due && $due < $today);
                    $overview['unset'] += (int) ($chart->limits() === null);
                    $overview['warnings'] += (int) (($latest['state'] ?? null) === ControlChartEvaluation::WARNING);
                    if ($open->isNotEmpty() && (! $overview['first'] || $open->first()['measured_at_time'] < $overview['first']['measured_at_time'])) {
                        $first = $open->first();
                        $overview['first'] = [
                            'chart_id' => $chart->id, 'name' => $chart->name, 'point_id' => $first['id'],
                            'measured_at_time' => $first['measured_at_time'], 'measured_at' => $first['measured_at'],
                        ];
                    }
                }
            });

        return $overview;
    }
}
