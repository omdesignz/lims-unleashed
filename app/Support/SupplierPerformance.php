<?php

namespace App\Support;

use App\Models\InventoryOrderDetail;
use App\Models\VAPNonConformity;

/**
 * What the laboratory's own orders say about each supplier in the last twelve months:
 * deliveries that kept their date and receptions that ended in a non-conformity.
 */
class SupplierPerformance
{
    /** Fewer deliveries than this say too little to propose a score. */
    public const ENOUGH_DELIVERIES = 3;

    /** @return array<int, array{deliveries: int, on_time: int, on_time_rate: int|null, deviations: int, delivery_score: int|null, quality_score: int|null}> */
    public function bySupplier(int $labId): array
    {
        $since = now()->subYear()->startOfDay();
        $deliveries = InventoryOrderDetail::query()->toBase()
            ->join('i_orders', 'i_orders.id', '=', 'i_order_details.order_id')
            ->where('i_orders.lab_id', $labId)->whereNull('i_orders.deleted_at')->whereNotNull('i_orders.supplier_id')
            ->whereNotNull('i_order_details.actual_date')->where('i_order_details.actual_date', '>=', $since)
            ->selectRaw('i_orders.supplier_id, count(*) as deliveries, count(i_order_details.expected_date) as dated,
                count(case when cast(i_order_details.actual_date as date) <= cast(i_order_details.expected_date as date) then 1 end) as on_time')
            ->groupBy('i_orders.supplier_id')->get()->keyBy('supplier_id');
        $deviations = VAPNonConformity::query()->where('lab_id', $labId)->where('occurrence_area', 'procurement_receipt')
            ->where('reported_at', '>=', $since)->pluck('evidence')
            ->map(fn (mixed $evidence): mixed => data_get(is_string($evidence) ? json_decode($evidence, true) : $evidence, 'supplier_id'))
            ->filter()->countBy();

        return $deliveries->keys()->merge($deviations->keys())->unique()->mapWithKeys(function (int|string $supplier) use ($deliveries, $deviations): array {
            $row = $deliveries->get($supplier);
            $count = (int) ($row->deliveries ?? 0);
            $dated = (int) ($row->dated ?? 0);
            $rate = $dated > 0 ? (int) round($row->on_time / $dated * 100) : null;
            $problems = (int) ($deviations[$supplier] ?? 0);

            return [(int) $supplier => [
                'deliveries' => $count,
                'on_time' => (int) ($row->on_time ?? 0),
                'on_time_rate' => $rate,
                'deviations' => $problems,
                'delivery_score' => $dated >= self::ENOUGH_DELIVERIES ? $this->score($rate, [95, 85, 70, 50]) : null,
                'quality_score' => $count >= self::ENOUGH_DELIVERIES ? $this->score(100 - $problems / $count * 100, [100, 95, 85, 70]) : null,
            ]];
        })->all();
    }

    /**
     * Five steps, the first threshold reached wins.
     *
     * @param  list<int>  $steps
     */
    private function score(int|float|null $percentage, array $steps): int
    {
        foreach ($steps as $index => $minimum) {
            if ($percentage >= $minimum) {
                return 5 - $index;
            }
        }

        return 1;
    }
}
