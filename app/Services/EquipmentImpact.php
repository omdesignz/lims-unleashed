<?php

namespace App\Services;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\User;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class EquipmentImpact
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly EquipmentLinks $links,
    ) {}

    /** @return array{from:?string,through:string,result_ids:list<int>,sample_count:int,lot_count:int} */
    public function flag(InventoryItem $item, EquipmentControl $control, User $actor, ?string $from = null, ?string $detectedOn = null): array
    {
        if (! $from) {
            $from = $control->verified_on?->toDateString() ?? $item->last_calibration_date?->toDateString();
            if ($from && $detectedOn && $from > $detectedOn) {
                $from = $item->last_calibration_date && $item->last_calibration_date->lte($detectedOn)
                    ? $item->last_calibration_date->toDateString() : null;
            }
        }
        $results = $this->results($item)
            ->when($from, fn (Builder $query) => $query->whereRaw('coalesce(results.inserted_date, results.created_at, current_timestamp) >= ?', [$from]));

        return $this->collectImpact($item, $control, $actor, $results, $from, today()->toDateString())['impact'];
    }

    /**
     * The next approved calibration bounds each exposure. Older results without a recorded
     * calibration date stay in scope for the entire day of the change.
     *
     * @param  list<string>  $dates
     * @return array{impact:array{from:string,through:string,result_ids:list<int>,sample_count:int,lot_count:int},lots:list<int>,windows:array<string,?string>}
     */
    public function trace(InventoryItem $item, EquipmentControl $control, User $actor, array $dates): array
    {
        $successors = collect($control->events)->filter(fn (array $event): bool => in_array($event['operation'], ['calibration', 'assess'], true)
            && ($event['details']['decision'] ?? null) === 'approved')
            ->pluck('details.performed_on')->filter()->unique()->sort()->diff($dates);
        $windows = collect($dates)->mapWithKeys(fn (string $date): array => [
            $date => $successors->first(fn (string $next): bool => $next > $date),
        ]);
        $results = $this->results($item)->where(function (Builder $query) use ($windows): void {
            foreach ($windows as $start => $end) {
                $query->orWhere(function (Builder $period) use ($start, $end): void {
                    $period->whereRaw('coalesce(results.inserted_date, results.created_at, current_timestamp) >= ?', [$start]);
                    if ($end) {
                        $period->whereRaw("coalesce(results.inserted_date, results.created_at, current_timestamp) < ?::date + interval '1 day'", [$end])
                            ->where(fn (Builder $q) => $q->whereNull('results.extra_data->equipment->calibrated_on')
                                ->orWhere('results.extra_data->equipment->calibrated_on', '<', $end));
                    }
                });
            }
        });

        return [
            ...$this->collectImpact($item, $control, $actor, $results, min($dates), $windows->last() ?? today()->toDateString()),
            'windows' => $windows->all(),
        ];
    }

    /** @return array{impact:array{from:?string,through:string,result_ids:list<int>,sample_count:int,lot_count:int},lots:list<int>} */
    private function collectImpact(InventoryItem $item, EquipmentControl $control, User $actor, Builder $query, ?string $from, string $through): array
    {
        $results = $query->orderBy('results.id')->toBase()->get(['results.id', 'results.sample_id', 'lab_codes.collection_id']);
        $grouped = $results->groupBy('collection_id');
        $lots = VAPSampleEntry::query()->where('lab_id', $item->lab_id)->internalRawMaterialQualityControl()
            ->whereIn('collection_product_id', $grouped->keys())->orderBy('id')->lockForUpdate()->get();
        if ($control->state !== 'retired' && ! $item->trashed()) {
            $control->impact_required = true;
            foreach ($lots as $entry) {
                $this->links->impactedLot($entry, $control, $actor, $grouped->get($entry->collection_product_id)->pluck('id')->all());
            }
        }

        return ['lots' => $lots->modelKeys(), 'impact' => [
            'from' => $from, 'through' => $through, 'result_ids' => $results->pluck('id')->all(),
            'sample_count' => $results->pluck('sample_id')->unique()->count(), 'lot_count' => $lots->count(),
        ]];
    }

    /** @return Collection<int,int> */
    public static function outstandingIds(EquipmentControl $control): Collection
    {
        return collect($control->events)->reverse()
            ->takeUntil(fn (array $event): bool => in_array($event['operation'], ['release', 'retire'], true))
            ->pluck('details.impact.result_ids')->filter()->flatten()->unique()->values();
    }

    /** @param Collection<int,int> $ids
     * @return list<array<string,mixed>> */
    public function affected(InventoryItem $item, Collection $ids): array
    {
        return $this->results($item)->whereIntegerInRaw('results.id', $ids->all())->latest('results.id')
            ->toBase()->get(['results.id', 'results.sample_id', 'results.code_label', 'results.parameter_label', 'results.inserted_date', 'results.approved_date'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    private function results(InventoryItem $item): Builder
    {
        return $this->ownership->resultsForLaboratory((int) $item->lab_id)
            ->join('samples', 'samples.id', '=', 'results.sample_id')
            ->join('lab_codes', 'lab_codes.id', '=', 'samples.cl_id')
            ->where('results.extra_data->equipment->equipment_id', (string) $item->id);
    }
}
