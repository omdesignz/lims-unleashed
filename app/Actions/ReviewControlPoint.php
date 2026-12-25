<?php

namespace App\Actions;

use App\Models\ControlChart;
use App\Services\ControlChartFeed;
use App\Services\ControlChartSignals;
use App\Services\LaboratoryWorkflowMutationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class ReviewControlPoint
{
    private const FIELDS = ['excluded', 'exclusion_reason', 'corrective_action', 'corrective_action_by_id', 'corrective_action_at'];

    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access, private readonly ControlChartFeed $feed) {}

    /** @param array{revision:string,excluded:bool,exclusion_reason?:?string,corrective_action?:?string,reason?:?string} $data */
    public function execute(int $labId, int $userId, int $chartId, int $pointId, array $data): void
    {
        DB::transaction(function () use ($labId, $userId, $chartId, $pointId, $data): void {
            $operator = $this->access->operator($userId, $labId, 'edit_control_charts');
            $chart = ControlChart::query()->where('lab_id', $labId)->lockForUpdate()->findOrFail($chartId);
            $chart->setRelation('points', $chart->points()->lockForUpdate()->get());
            $point = $chart->points->find($pointId);
            abort_unless($point, 404);
            $signal = collect(ControlChartSignals::evaluate($chart))->firstWhere('id', $pointId);
            $sourceIssue = $this->feed->reviewIssue($chart, $point);
            if (! hash_equals(ControlChartSignals::revision($chart, $point, $signal, $sourceIssue), $data['revision'])) {
                throw ValidationException::withMessages([
                    'revision' => 'A avaliação, a origem ou o registo mudou. Reveja os dados actuais antes de guardar.',
                ]);
            }

            $previous = $point->only(self::FIELDS);
            $action = array_key_exists('corrective_action', $data)
                ? (filled($data['corrective_action']) ? trim($data['corrective_action']) : null)
                : $point->corrective_action;
            if (($point->excluded && ! $data['excluded'] || (filled($point->corrective_action) && ! $action))
                && blank($data['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => 'Justifique a reposição do ponto ou a retirada da acção anterior.']);
            }

            ControlChartSignals::capture($chart);
            $point->fill([
                'excluded' => $data['excluded'],
                'exclusion_reason' => $data['excluded'] ? $data['exclusion_reason'] : null,
            ]);
            if ($action !== $point->corrective_action) {
                $point->fill([
                    'corrective_action' => $action,
                    'corrective_action_at' => $action === null ? null : now(),
                    'corrective_action_by_id' => $action === null ? null : $operator->id,
                ]);
            }
            if (! $point->isDirty()) {
                throw ValidationException::withMessages(['corrective_action' => 'Registe a acção tomada ou altere a inclusão do ponto.']);
            }

            if (! $point->save()) {
                throw new LogicException('A revisão do ponto não foi guardada.');
            }
            if ($previous['excluded'] !== $point->excluded) {
                ControlChartSignals::capture($chart);
            }
            $audit = activity('control_charts')->by($operator)->performedOn($point)->event('point_reviewed')
                ->withProperties([
                    'lab_id' => $labId, 'chart_id' => $chartId, 'before' => $previous,
                    'after' => $point->only(self::FIELDS), 'reason' => $data['reason'] ?? null,
                    'state' => $signal['state'], 'rules' => $signal['rules'], 'limits' => $chart->limits(), 'source_issue' => $sourceIssue,
                ])->log('Reviu um ponto da carta de controlo.');
            if (! $audit?->exists) {
                throw new LogicException('A auditoria da revisão do ponto não foi guardada.');
            }
        }, 3);
    }
}
