<?php

namespace App\Services;

use App\Models\CalibrationTraceIssue;
use App\Models\ControlChartPoint;
use App\Models\EnvironmentalCondition;
use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Support\EquipmentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EquipmentLinks
{
    public const TYPES = [
        'audit_check' => 'Constatação de auditoria', 'non_conformity' => 'Não conformidade',
        'internal_qc' => 'CQ interno', 'control_point' => 'Carta de controlo',
        'environmental_condition' => 'Desvio ambiental', 'calibration_trace' => 'Rastreabilidade metrológica',
    ];

    public const RESOLUTIONS = [
        'release' => 'Uso autorizado', 'retire' => 'Retirado de serviço',
        'withdraw' => 'Pedido retirado', 'link' => 'Evidência associada',
    ];

    public function __construct(private readonly QualityRecordLookup $lookup, private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** @param list<int> $ids */
    private static function links(int $lab, string $type, array $ids): Query
    {
        return DB::table('equipment_links')->where('lab_id', $lab)->where('source_type', $type)->whereIn('source_id', $ids);
    }

    /** @param list<int> $ids
     * @return list<int> */
    public static function linkedIds(int $lab, string $type, array $ids): array
    {
        return self::links($lab, $type, $ids)->distinct()->pluck('source_id')->all();
    }

    public static function pending(int $lab, string $type, int $id): bool
    {
        return self::links($lab, $type, [$id])->whereNull('resolved_at')->exists();
    }

    public static function ensureAnswered(int $lab, string $type, int $id, string $field): void
    {
        if (self::pending($lab, $type, $id)) {
            throw ValidationException::withMessages([$field => 'Há equipamento por verificar. Conclua a intervenção ou justifique a retirada do pedido.']);
        }
    }

    /** @return Collection<int,object> */
    public static function forLot(VAPSampleEntry $entry): Collection
    {
        return DB::table('equipment_links')->where('lab_id', $entry->lab_id)->where('qc_sample_entry_id', $entry->id)
            ->orderBy('id')->get(['id', 'control_id', 'resolved_at', 'resolution', 'result_ids']);
    }

    private function canEdit(User $actor, string $type): bool
    {
        return ! session()->has('impersonate') && $actor->can('view_iequipments') && match ($type) {
            'calibration_trace' => false,
            'environmental_condition' => $actor->can('view_temperatures') && $actor->can('edit_temperatures'),
            'internal_qc' => $actor->can('view_samples') && $actor->can('edit_samples'),
            'control_point' => $actor->can('view_control_charts') && $actor->can('edit_control_charts'),
            default => $this->lookup->canEdit($actor, $type),
        };
    }

    private function origins(User $actor, int $lab, string $type): Builder
    {
        return match ($type) {
            'calibration_trace' => CalibrationTraceIssue::where('lab_id', $lab)->with('certificate.standard')
                ->when(! $actor->can('view_calibrations'), fn (Builder $q) => $q->whereRaw('false')),
            'environmental_condition' => EnvironmentalCondition::where('lab_id', $lab)->where('status', 'critical')
                ->with('deviation')->when(! $actor->can('view_temperatures'), fn (Builder $q) => $q->whereRaw('false')),
            'internal_qc' => VAPSampleEntry::query()->where('lab_id', $lab)->internalRawMaterialQualityControl()
                ->when(! $actor->can('view_samples'), fn (Builder $q) => $q->whereRaw('false')),
            'control_point' => ControlChartPoint::query()->with('chart')
                ->whereHas('chart', fn (Builder $q) => $q->where('lab_id', $lab))
                ->when(! $actor->can('view_control_charts'), fn (Builder $q) => $q->whereRaw('false')),
            default => $this->lookup->sources($actor, $lab, $type),
        };
    }

    /** @return array<string,mixed> */
    private function describe(string $type, Model $row): array
    {
        if ($type === 'calibration_trace') {
            return [
                'id' => $row->id, 'type' => $type, 'reference' => $row->reference(),
                'name' => $row->certificate->standard->code.' · '.$row->certificate->number,
                'url' => CalibrationTraceUsage::url($row->certificate), 'revision' => $row->revision(), 'open' => ! $row->verified_at,
            ];
        }
        if ($type === 'environmental_condition') {
            return [
                'id' => $row->id, 'type' => $type, 'reference' => 'AMB-'.$row->id,
                'name' => implode(' · ', array_filter([$row->area, $row->location, $row->recorded_at->format('d/m/Y H:i')])),
                'url' => route('environmental-conditions.deviations.show', $row->id),
                'revision' => $row->workRevision(), 'open' => ! $row->deviation?->verified_at,
            ];
        }
        if (! in_array($type, ['internal_qc', 'control_point'], true)) {
            return $this->lookup->source($type, $row);
        }
        $lot = $type === 'internal_qc';

        return [
            'id' => $row->id, 'type' => $type, 'reference' => $lot ? $row->code : $row->chart->name,
            'name' => $lot ? $row->name : 'Ponto #'.$row->id,
            'url' => $lot ? route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $row->id])
                : route('control-charts.show', ['chart' => $row->control_chart_id, 'point' => $row->id]),
            'revision' => hash('sha256', json_encode([$row->getRawOriginal(), $lot ? null : $row->chart->getRawOriginal()], JSON_THROW_ON_ERROR)),
            'open' => ! $lot || ($row->status !== 'CANCELADO' && $row->retention_status !== 'discarded'),
        ];
    }

    /** @param array<string,mixed> $values */
    public function associate(EquipmentControl $control, User $actor, array $values): int
    {
        $type = $values['source_type'];
        $id = (int) $values['source_id'];
        abort_unless($this->canEdit($actor, $type), 403);
        $source = $this->origins($actor, $control->lab_id, $type)->lockForUpdate()->findOrFail($id);
        $origin = $this->describe($type, $source);
        if (! hash_equals($origin['revision'], $values['source_revision'])) {
            throw ValidationException::withMessages(['source_id' => 'A origem mudou. Reabra o registo para confirmar os dados actuais.']);
        }
        $existing = self::links($control->lab_id, $type, [$id])->where('control_id', $control->id);
        if ($values['operation'] === 'withdraw') {
            $link = $existing->whereNull('resolved_at')->lockForUpdate()->find($values['link_id']);
            if (! $link || ! empty(json_decode($link->result_ids ?? '[]', true))) {
                throw ValidationException::withMessages(['link_id' => 'O pedido já foi tratado ou há resultados afectados. Conclua a avaliação do equipamento.']);
            }
            $existing->where('id', $link->id)->update($this->resolution($actor, 'withdraw', $values['reason']));

            return $link->id;
        }
        if (! $origin['open']) {
            throw ValidationException::withMessages(['source_id' => 'O seguimento desta origem já terminou.']);
        }
        if ($existing->where(fn (Query $q) => $q->whereNull('resolved_at')
            ->when($values['operation'] === 'link', fn (Query $query) => $query->orWhere('resolution', 'link')))->exists()) {
            throw ValidationException::withMessages(['source_id' => 'Já existe uma ligação para este equipamento.']);
        }
        $lot = match ($type) {
            'internal_qc' => $source->id,
            'control_point' => $source->sample_entry_id ? VAPSampleEntry::query()->where('lab_id', $control->lab_id)
                ->internalRawMaterialQualityControl()->whereKey($source->sample_entry_id)->lockForUpdate()->value('id') : null,
            default => null,
        };

        return $this->insert($control, $actor, $type, $id, $values['reason'], $values['operation'] === 'link', $lot);
    }

    /** @param list<int> $resultIds */
    public function impactedLot(VAPSampleEntry $lot, EquipmentControl $control, User $actor, array $resultIds): void
    {
        $existing = self::links($control->lab_id, 'internal_qc', [$lot->id])->where('control_id', $control->id)
            ->whereNull('resolved_at')->lockForUpdate()->first();
        if ($existing) {
            $ids = array_unique([...json_decode($existing->result_ids ?? '[]', true), ...$resultIds]);
            DB::table('equipment_links')->where('id', $existing->id)->update([
                'result_ids' => json_encode(array_values($ids), JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);

            return;
        }
        $this->insert($control, $actor, 'internal_qc', $lot->id, 'Resultados do lote no período em avaliação.', false, $lot->id, $resultIds);
    }

    /** @param list<int> $resultIds */
    public function insert(EquipmentControl $control, User $actor, string $type, int $source, string $reason, bool $answered, ?int $lot = null, array $resultIds = []): int
    {
        if ($lot && ! $answered) {
            VAPSampleEntry::query()->where('lab_id', $control->lab_id)->internalRawMaterialQualityControl()
                ->whereKey($lot)->whereNull('qc_recheck_required_at')
                ->where('client_submitted_info->qc_release->decision', 'released')->toBase()->update(['qc_recheck_required_at' => now()]);
        }

        return DB::table('equipment_links')->insertGetId([
            'lab_id' => $control->lab_id, 'control_id' => $control->id, 'source_type' => $type, 'source_id' => $source,
            'created_by_id' => $actor->id, 'reason' => $reason, 'qc_sample_entry_id' => $answered ? null : $lot,
            'result_ids' => $resultIds ? json_encode($resultIds, JSON_THROW_ON_ERROR) : null,
            'created_at' => now(), 'updated_at' => now(),
            ...($answered ? $this->resolution($actor, 'link', $reason) : []),
        ]);
    }

    public function resolve(EquipmentControl $control, User $actor, string $operation, string $reason): void
    {
        DB::table('equipment_links')->where('lab_id', $control->lab_id)->where('control_id', $control->id)->whereNull('resolved_at')
            ->update($this->resolution($actor, $operation, $reason));
    }

    /** @return array<string,mixed> */
    private function resolution(User $actor, string $operation, string $reason): array
    {
        return ['resolved_by_id' => $actor->id, 'resolved_at' => now(), 'resolution' => $operation,
            'conclusion' => $reason, 'updated_at' => now()];
    }

    /** @return array<string,mixed> */
    public static function option(InventoryItem $item): array
    {
        $state = EquipmentStatus::summary($item);

        return [
            'id' => $item->id, 'name' => $item->name, 'code' => $item->internal_code ?: $item->code,
            'label' => $state['label'], 'ready' => $state['ready'], 'retired' => $state['state'] === 'retired',
            'revision' => EquipmentStatus::revision($item, $item->equipmentControl),
            'url' => route('vap-inventory.items.show', $item),
        ];
    }

    /** @param list<int> $ids
     * @return array<int,array<string,mixed>> */
    public function panels(User $actor, int $lab, string $type, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $links = DB::table('equipment_links')->where('lab_id', $lab)
            ->where(function (Query $matches) use ($type, $ids): void {
                $matches->where(fn (Query $direct) => $direct->where('source_type', $type)->whereIn('source_id', $ids));
                if ($type === 'internal_qc') {
                    $matches->orWhere(fn (Query $chart) => $chart->where('source_type', 'control_point')->whereIn('qc_sample_entry_id', $ids));
                }
            })->latest('id')->get();
        $originId = static fn (object $link): int => $link->source_type === $type ? $link->source_id : $link->qc_sample_entry_id;
        if (! $actor->can('view_iequipments')) {
            return $links->whereNull('resolved_at')->mapWithKeys(fn (object $link): array => [$originId($link) => ['blocked' => true]])->all();
        }
        $origins = $this->origins($actor, $lab, $type)->whereKey($ids)->get();
        $edit = $this->canEdit($actor, $type);
        $items = InventoryItem::forLaboratory($lab)->equipment()->withTrashed()->with('equipmentControl')
            ->whereIn('id', EquipmentControl::query()->where('lab_id', $lab)->whereKey($links->pluck('control_id'))
                ->select('inventory_item_id'))->get()->keyBy('equipmentControl.id');

        $suggestions = $edit && $actor->can('view_results') ? $this->suggested($type, $lab, $origins) : [];
        if ($edit && $type === 'environmental_condition') {
            $instruments = InventoryItem::forLaboratory($lab)->equipment()->with('equipmentControl')
                ->whereKey($origins->pluck('equipment_id')->filter()->all())->get()
                ->filter(fn (InventoryItem $item) => ! $item->equipmentControl || $item->equipmentControl->lab_id === $lab)->keyBy('id');
            foreach ($origins as $reading) {
                if ($item = $instruments->get($reading->equipment_id)) {
                    $suggestions[$reading->id] = [self::option($item)];
                }
            }
        }
        $viaPoints = $type === 'internal_qc' ? $links->where('source_type', 'control_point')->pluck('source_id') : collect();
        $points = $viaPoints->isNotEmpty() && $actor->can('view_control_charts')
            ? $this->origins($actor, $lab, 'control_point')->whereKey($viaPoints)->get()->keyBy('id') : collect();
        $grouped = $links->groupBy($originId);
        $panels = [];
        foreach ($origins as $source) {
            $origin = $this->describe($type, $source);
            $related = $grouped->get($source->id, collect());
            $panels[$source->id] = [
                'suggested' => $suggestions[$source->id] ?? [],
                'blocked' => $related->whereNull('resolved_at')->isNotEmpty(),
                'context_lab_id' => $lab, 'source_type' => $type, 'source_id' => $source->id,
                'source_revision' => $origin['revision'], 'can_request' => $edit && $origin['open'],
                'links' => $related->map(function (object $link) use ($items, $edit, $type, $points): ?array {
                    $item = $items->get($link->control_id);
                    $indirect = $type !== $link->source_type;
                    $point = $indirect ? $points->get($link->source_id) : null;
                    if (! $item || ($indirect && ! $point)) {
                        return null;
                    }

                    return [
                        'id' => $link->id, 'item' => self::option($item), 'archived' => $item->trashed(),
                        'reason' => $link->reason, 'conclusion' => $link->conclusion, 'resolved_at' => $link->resolved_at,
                        'resolution' => self::RESOLUTIONS[$link->resolution] ?? null,
                        'result_count' => count(json_decode($link->result_ids ?? '[]', true)),
                        'chart_url' => $point ? route('control-charts.show', ['chart' => $point->control_chart_id, 'point' => $point->id]) : null,
                        'can_withdraw' => ! $indirect && $edit && ! $link->resolved_at && ! $link->result_ids && ! $item->trashed(),
                    ];
                })->filter()->values()->all(),
            ];
        }

        return $panels;
    }

    /** @param Collection<int,Model> $origins
     * @return array<int,list<array<string,mixed>>> */
    private function suggested(string $type, int $lab, Collection $origins): array
    {
        if (! in_array($type, ['internal_qc', 'control_point'], true) || $origins->isEmpty()) {
            return [];
        }
        $lot = $type === 'internal_qc';
        $query = $this->ownership->resultsForLaboratory($lab)
            ->join('samples', 'samples.id', '=', 'results.sample_id')->join('lab_codes', 'lab_codes.id', '=', 'samples.cl_id')
            ->whereNotNull('results.extra_data->equipment->equipment_id');
        if ($lot) {
            $query->whereIn('lab_codes.collection_id', $origins->pluck('collection_product_id')->filter());
        } else {
            $query->whereIn('results.id', $origins->flatMap(fn ($point): array => [$point->result_id, $point->paired_result_id])->filter());
        }
        $rows = $query->toBase()->select(['results.id', 'lab_codes.collection_id'])
            ->selectRaw("results.extra_data->'equipment'->>'equipment_id' as instrument")->get();
        $ids = $rows->pluck('instrument')->filter(fn ($id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)->map(fn ($id): int => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return [];
        }
        $options = InventoryItem::forLaboratory($lab)->equipment()->with('equipmentControl')->whereKey($ids->all())->get()
            ->filter(fn (InventoryItem $item): bool => ! $item->equipmentControl || $item->equipmentControl->lab_id === $lab)
            ->mapWithKeys(fn (InventoryItem $item): array => [$item->id => self::option($item)]);
        $index = $rows->groupBy($lot ? 'collection_id' : 'id');

        return $origins->mapWithKeys(function (Model $row) use ($lot, $index, $options): array {
            $keys = $lot ? [$row->collection_product_id] : [$row->result_id, $row->paired_result_id];
            $suggested = collect($keys)->filter()->flatMap(fn ($key) => $index->get($key, collect())->pluck('instrument'))->unique();

            return [$row->id => $options->only($suggested->all())->values()->all()];
        })->all();
    }

    /** @param array<string,mixed> $source */
    public function attachCase(User $actor, VAPNonConformity $case, array $source, EquipmentServiceHistory $history): void
    {
        abort_unless($actor->can('view_iequipments'), 403);
        $item = InventoryItem::forLaboratory($case->lab_id)->equipment()->lockForUpdate()->findOrFail($source['id']);
        $control = $history->locked($item, $source['revision']);
        $pending = $control->state !== 'retired' && ($control->impact_required || ! EquipmentStatus::summary($item)['ready']);
        $id = $this->insert($control, $actor, 'non_conformity', $case->id,
            $pending ? 'Confirmar a intervenção antes de verificar a eficácia.' : 'Origem da não conformidade.', ! $pending);
        $history->record($control, $actor, $pending ? 'request' : 'link', ['link_id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public function forEquipment(User $actor, EquipmentControl $control): array
    {
        $links = DB::table('equipment_links')->where('lab_id', $control->lab_id)->where('control_id', $control->id)
            ->orderByRaw('resolved_at nulls first')->latest('id')->get();
        $records = [];
        foreach ($links->groupBy('source_type') as $type => $group) {
            $records[$type] = $this->origins($actor, $control->lab_id, $type)->whereKey($group->pluck('source_id'))->get()->keyBy('id');
        }

        return $links->map(function (object $link) use ($records): ?array {
            $source = $records[$link->source_type]->get($link->source_id);
            if (! $source) {
                return null;
            }

            return [
                ...$this->describe($link->source_type, $source), 'link_id' => $link->id, 'label' => self::TYPES[$link->source_type],
                'reason' => $link->reason, 'conclusion' => $link->conclusion, 'resolved_at' => $link->resolved_at,
                'resolution' => self::RESOLUTIONS[$link->resolution] ?? null,
            ];
        })->filter()->values()->all();
    }
}
