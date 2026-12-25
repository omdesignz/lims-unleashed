<?php

namespace App\Services;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Support\ControlChartDocument;
use App\Support\ControlChartEvaluation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class QualityControlDeviations
{
    private const CHART_CONTEXT = ['name' => 'Carta', 'unit' => 'Unidade', 'method' => 'Método', 'matrix' => 'Matriz',
        'control_material' => 'Material de controlo', 'material_lot' => 'Lote do material'];

    public const COLUMNS = ['id', 'lab_id', 'nc_number', 'status', 'verified_at', 'control_chart_point_id', 'qc_sample_entry_id', 'deleted_at'];

    public const POINT_RELATION = 'deviations:id,lab_id,nc_number,status,verified_at,control_chart_point_id,qc_sample_entry_id,deleted_at';

    public function __construct(
        private readonly InternalQualityControlReview $review,
        private readonly ControlChartFeed $feed,
        private readonly InternalQualityControlEvidence $evidence,
    ) {}

    /** @return array<string,mixed> */
    public function draft(User $operator, int $labId, string $kind, int $id): array
    {
        $origin = $this->origin($operator, $labId, $kind, $id);
        $existing = $this->active($labId, $kind, $id)->first(self::COLUMNS);

        return [
            ...$origin['fields'],
            'source' => [
                'label' => $origin['snapshot']['label'], 'url' => $origin['url'],
                'kind' => $kind, 'id' => $id, 'revision' => $origin['revision'],
                'existing' => $existing ? self::card($existing) : null,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    public function candidates(int $labId, ?string $search, ?string $sample, ?string $lot): array
    {
        if (blank($search) && blank($sample) && blank($lot)) {
            return [];
        }

        return VAPNonConformity::query()->where('lab_id', $labId)->open()
            ->whereNull('control_chart_point_id')->whereNull('qc_sample_entry_id')
            ->where(function (Builder $query) use ($search, $sample, $lot): void {
                if (filled($search)) {
                    $term = '%'.addcslashes(trim($search), '\\%_').'%';
                    $query->where('nc_number', 'ilike', $term)->orWhere('title', 'ilike', $term);
                } else {
                    if (filled($sample)) {
                        $query->where('sample_id', $sample);
                    }
                    if (filled($lot)) {
                        $query->orWhere('batch_number', $lot);
                    }
                }
            })->orderByDesc('reported_at')->orderByDesc('id')->limit(8)
            ->get(['id', 'nc_number', 'title', 'assigned_to', 'workflow_revision', 'reported_at'])
            ->map(fn (VAPNonConformity $record): array => [
                ...$record->only(['id', 'nc_number', 'title', 'assigned_to', 'workflow_revision']),
                'reported_at' => $record->reported_at?->toDateString(),
            ])->all();
    }

    /** @param array{kind:string,id:int,revision:string} $source */
    public function attach(VAPNonConformity $record, User $operator, array $source): void
    {
        if ($record->linkedToQualityControl()) {
            throw ValidationException::withMessages(['source' => 'Este dossier já tem uma origem de CQ. A ligação existente foi preservada.']);
        }
        $kind = $source['kind'];
        $id = (int) $source['id'];
        $origin = $this->origin($operator, $record->lab_id, $kind, $id, true);
        $this->assertAvailable($record->lab_id, $kind, $id);
        if (! hash_equals($origin['revision'], $source['revision'])) {
            throw ValidationException::withMessages(['source' => 'A origem mudou. Volte ao registo de CQ para confirmar os dados antes de abrir o dossier.']);
        }

        $record->control_chart_point_id = $kind === 'control_point' ? $id : null;
        $record->qc_sample_entry_id = $origin['lot_id'];
        $record->qc_source_snapshot = $origin['snapshot'];
        self::flagRelease($record);
    }

    public function assertCanReopen(VAPNonConformity $record): void
    {
        if ($record->linkedToQualityControl()) {
            $this->assertAvailable($record->lab_id, $record->control_chart_point_id ? 'control_point' : 'internal_qc',
                $record->control_chart_point_id ?? $record->qc_sample_entry_id, $record->id);
        }
    }

    private function assertAvailable(int $labId, string $kind, int $id, ?int $except = null): void
    {
        $existing = $this->active($labId, $kind, $id)->when($except, fn (Builder $query) => $query->whereKeyNot($except))->lockForUpdate()->first(['nc_number']);
        if ($existing) {
            throw ValidationException::withMessages(['source' => 'Já existe um dossier em curso para esta origem. Continue em '.$existing->nc_number.'.']);
        }
    }

    /** @return Builder<VAPNonConformity> */
    private function active(int $labId, string $kind, int $id): Builder
    {
        $query = VAPNonConformity::query()->where('lab_id', $labId)->where('status', '<>', 'closed');

        return $kind === 'control_point' ? $query->where('control_chart_point_id', $id)
            : $query->where('qc_sample_entry_id', $id)->whereNull('control_chart_point_id');
    }

    public static function flagRelease(VAPNonConformity $record): void
    {
        if ($record->qc_sample_entry_id) {
            VAPSampleEntry::query()->where('lab_id', $record->lab_id)->internalRawMaterialQualityControl()
                ->whereKey($record->qc_sample_entry_id)->whereNull('qc_recheck_required_at')
                ->where('client_submitted_info->qc_release->decision', 'released')->toBase()
                ->update(['qc_recheck_required_at' => now()]);
        }
    }

    /** @return array<string,mixed> */
    private function origin(User $user, int $labId, string $kind, int $id, bool $lock = false): array
    {
        abort_unless($user->can('view_occurrences'), 403);
        if ($kind === 'internal_qc') {
            abort_unless($user->can('view_samples'), 403);
            $entry = VAPSampleEntry::query()->where('lab_id', $labId)->internalRawMaterialQualityControl()
                ->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($id);
            $gate = $this->review->inspect($entry, $user)['gate'];
            $lot = data_get($entry->client_submitted_info, 'lot');
            $reason = $gate['evidence_changed'] ? 'Evidência alterada após a decisão.' : $gate['label'].'.';
            $snapshot = [
                'label' => 'CQ interno · '.$entry->code, 'name' => $entry->name, 'lot' => $lot, 'state' => $reason,
                'response' => data_get($gate['current_decision'], 'notes'), 'response_at' => data_get($gate['current_decision'], 'decided_at'),
            ];

            return [
                'lot_id' => $entry->id, 'revision' => $gate['revision'], 'snapshot' => $snapshot,
                'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $id]),
                'fields' => [
                    'title' => Str::limit('Desvio no CQ interno · '.$entry->name, 250),
                    'description' => 'CQ interno · '.$entry->code.($lot ? ' · Lote '.$lot : '').'. '.$reason,
                    'category' => 'quality', 'severity' => $gate['evidence_changed'] ? 'high' : 'medium',
                    'department_id' => $entry->department_id, 'sample_id' => $entry->code, 'batch_number' => $lot,
                ],
            ];
        }

        abort_unless($kind === 'control_point' && $user->can('view_control_charts'), 403);
        $chart = ControlChart::query()->where('lab_id', $labId)
            ->whereHas('points', fn (Builder $query) => $query->whereKey($id))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->with('points')->firstOrFail();
        $point = $chart->points->findOrFail($id);
        $signal = collect(ControlChartSignals::evaluate($chart))->firstWhere('id', $id);
        $issue = $this->feed->reviewIssue($chart, $point);
        $lotId = $point->sample_entry_id ? VAPSampleEntry::query()->internalRawMaterialQualityControl()
            ->where('lab_id', $labId)->whereKey($point->sample_entry_id)->value('id') : null;
        $reference = $point->visibleReference($labId, $user->can('view_samples'));
        $value = ControlChartDocument::number($point->value).($chart->unit ? ' '.$chart->unit : '');
        $heading = match (true) {
            $issue !== null => 'Origem por confirmar',
            $signal['state'] === ControlChartEvaluation::OUT_OF_CONTROL || $signal['historical_signal'] => 'Sinal fora de controlo',
            default => 'Desvio na carta de controlo',
        };
        $reason = trim(($signal['historical_signal'] ? 'Sinal anterior. ' : '').implode(' ', $signal['action_rule_labels']).' '.$issue);
        $label = 'Carta '.$chart->name.' · ponto '.$signal['sequence'];

        return [
            'lot_id' => $lotId, 'revision' => $this->evidence->fingerprint([
                ControlChartSignals::revision($chart, $point, $signal, $issue), $chart->only(array_keys(self::CHART_CONTEXT)), $lotId, $reference,
            ]),
            'url' => route('control-charts.show', ['chart' => $chart->id, 'point' => $id]),
            'snapshot' => ['label' => $label, 'value' => $value, 'date' => $signal['measured_at'],
                'response' => $point->corrective_action, 'response_at' => $point->corrective_action_at?->toIso8601String(),
                'state' => $reason ?: $signal['state_label'], 'limits' => $chart->limits(), 'chart' => $chart->only(array_keys(self::CHART_CONTEXT)), 'first_signal' => $point->first_signal],
            'fields' => [
                'title' => Str::limit($heading.' · '.$chart->name, 250),
                'description' => trim("Ponto {$signal['sequence']} da carta {$chart->name}, de {$signal['measured_at']} · {$value}. "
                    .$reason.($reference ? " Corrida {$reference}." : '')),
                'severity' => $signal['state'] === ControlChartEvaluation::WARNING ? 'medium' : 'high',
                'category' => 'quality', 'test_method' => $chart->method, 'batch_number' => $chart->material_lot,
                'corrective_action' => $point->corrective_action,
            ],
        ];
    }

    /** @return array<string,mixed> */
    public static function card(VAPNonConformity $record): array
    {
        return [
            'id' => $record->id, 'number' => $record->nc_number, 'status' => $record->status,
            'verified' => $record->verified_at !== null, 'archived' => $record->trashed(),
            'from_point' => $record->control_chart_point_id !== null,
            'url' => route('vap_non_conformities.show', $record->id),
        ];
    }

    /** @return Collection<int,VAPNonConformity> */
    public static function forLot(VAPSampleEntry $entry): Collection
    {
        return VAPNonConformity::withTrashed()->where('lab_id', $entry->lab_id)->where('qc_sample_entry_id', $entry->id)
            ->orderByDesc('id')->get(self::COLUMNS);
    }

    /** @return array<string,mixed>|null */
    public function dossier(VAPNonConformity $record, User $viewer, bool $lock = false): ?array
    {
        if (! $record->linkedToQualityControl()) {
            return null;
        }
        $point = $record->control_chart_point_id !== null;
        $canView = $viewer->can($point ? 'view_control_charts' : 'view_samples');
        $lot = $record->qc_sample_entry_id && $viewer->can('view_samples')
            ? VAPSampleEntry::query()->where('lab_id', $record->lab_id)->internalRawMaterialQualityControl()
                ->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($record->qc_sample_entry_id) : null;
        $lotLink = $lot ? route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $lot->id]) : null;
        $chart = $point && $canView ? ControlChart::query()->where('lab_id', $record->lab_id)
            ->whereHas('points', fn (Builder $query) => $query->whereKey($record->control_chart_point_id))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->with('points')->first() : null;
        $source = [
            'kind' => $point ? 'control_point' : 'internal_qc',
            'lot_url' => $lotLink, 'lot_code' => $lot?->code,
            'url' => $point ? ($chart ? route('control-charts.show', ['chart' => $chart->id, 'point' => $record->control_chart_point_id]) : null) : $lotLink,
            'snapshot' => $canView ? Arr::only($record->qc_source_snapshot ?? [], ['label', 'name', 'lot', 'value', 'date', 'state', 'response', 'response_at']) : null,
        ];
        $source['can_review'] = $canView;
        if ($canView && ($point ? ! $chart : ! $lot)) {
            $source['source_issue'] = 'A origem já não está activa. Consulte o registo de abertura e documente a evidência utilizada.';
        }
        if ($chart) {
            $reading = $chart->points->find($record->control_chart_point_id);
            $source['source_issue'] = $this->feed->reviewIssue($chart, $reading);
            $source['changes'] = $this->chartChanges($chart, $reading, $record->qc_source_snapshot ?? []);
            $source['excluded'] = $reading->excluded;
            $source['follow_up'] = $this->followUp($record, $chart);
        }
        if ($lot) {
            $gate = $this->review->inspect($lot, $viewer)['gate'];
            $source['current'] = [
                'label' => $gate['label'], 'last_decision' => data_get($gate['current_decision'], 'label'),
                'pending' => $gate['pending_deviations'],
                'approved' => $gate['totals']['approved'], 'results' => $gate['totals']['results'],
                'missing' => $gate['totals']['missing'], 'counters' => $gate['totals']['counter_analysis_requested'],
                'changes' => $gate['changes'] ?? [], 'revision' => $gate['revision'],
            ];
        }
        $source['revision'] = $this->evidence->fingerprint([$record->id, $source, $chart?->only(array_keys(self::CHART_CONTEXT)), $chart?->limits(), $chart ? $reading->getAttributes() : null]);

        return $source;
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @return list<string>
     */
    private function chartChanges(ControlChart $chart, ControlChartPoint $reading, array $snapshot): array
    {
        $changes = [];
        if (array_key_exists('limits', $snapshot) && $chart->limits() != $snapshot['limits']) {
            $changes[] = 'Os limites mudaram. O seguimento usa os limites actuais da carta.';
        }
        if (array_key_exists('response', $snapshot) && $snapshot['response'] !== $reading->corrective_action) {
            $changes[] = 'A resposta registada na carta mudou. Consulte o ponto para conhecer o registo actual.';
        }
        foreach (self::CHART_CONTEXT as $field => $label) {
            $previous = $snapshot['chart'][$field] ?? null;
            if (isset($snapshot['chart']) && $previous !== $chart->{$field}) {
                $changes[] = $label.' · '.($previous ?? 'Sem registo').' → '.($chart->{$field} ?? 'Sem registo');
            }
        }
        $value = ControlChartDocument::number($reading->value).($chart->unit ? ' '.$chart->unit : '');
        if ($value !== ($snapshot['value'] ?? $value)) {
            $changes[] = 'Leitura actual · '.$value;
        }

        return $changes;
    }

    /**
     * Only observations logged after implementation can support effectiveness.
     * Date-only measurements may be recorded on the same day. An older
     * measurement added later is not a follow-up.
     *
     * @return array<string,mixed>|null
     */
    private function followUp(VAPNonConformity $record, ControlChart $chart): ?array
    {
        $implemented = $record->actions->filter(fn ($action): bool => ! $action->trashed() && $action->implemented_at)->keyBy('id');
        $since = $implemented->max('implemented_at');
        if (! $since) {
            return null;
        }

        $baseline = collect($record->workflow_history)->last(fn (array $event): bool => $event['action'] === 'implement'
            && $implemented->has($event['action_id']));
        $lastId = $baseline['last_chart_point_id'] ?? 0;
        $points = $chart->points->filter(fn (ControlChartPoint $point): bool => ! $point->excluded
            && $point->id > $lastId && $point->id !== $record->control_chart_point_id
            && $point->created_at?->gte($since)
            && ($point->measured_at?->gte($since) || ($point->measured_at?->isStartOfDay() && $point->measured_at->isSameDay($since))));
        $signals = collect(ControlChartSignals::evaluate($chart))->keyBy('id')->only($points->modelKeys());
        $issues = $this->feed->openSourceIssues((int) $record->lab_id, collect([$chart]))[$chart->id] ?? [];
        $rows = $signals->map(fn (array $signal): array => [
            ...Arr::only($signal, ['id', 'sequence', 'measured_at', 'state', 'state_label', 'value', 'historical_signal']),
            'source_issue' => $issues[$signal['id']] ?? null,
            'url' => route('control-charts.show', ['chart' => $chart->id, 'point' => $signal['id']]),
        ]);
        $attention = $rows->filter(fn (array $row): bool => $row['state'] !== ControlChartEvaluation::IN_CONTROL || $row['historical_signal'] || $row['source_issue']);

        return [
            'since' => $since->toIso8601String(), 'unit' => $chart->unit, 'count' => $rows->count(),
            'attention' => $attention->count(), 'readings' => $attention->union($rows->reverse())->take(6)->values()->all(),
            'revision' => $this->evidence->fingerprint([$chart->limits(), $rows->all()]),
        ];
    }
}
