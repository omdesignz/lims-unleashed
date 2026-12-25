<?php

namespace App\Support;

use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\VAPNonConformity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the laboratory's own orders say about each supplier in the last twelve months:
 * deliveries that kept their date and receptions that ended in a non-conformity.
 */
class SupplierPerformance
{
    /** Fewer deliveries than this say too little to propose a score. */
    public const ENOUGH_DELIVERIES = 3;

    public const CANCELLED = ['CANCELLED', 'CANCELLED_BY_SUPPLIER', 'CANCELLED_BY_USER', 'REJECTED'];

    public function lines(int $lab, ?int $supplier, bool $overdue = false): Builder
    {
        $lines = InventoryOrderDetail::query()
            ->join('i_orders', 'i_orders.id', '=', 'i_order_details.order_id')
            ->where('i_orders.lab_id', $lab)->whereNull('i_orders.deleted_at')->whereNotNull('i_orders.supplier_id')
            ->where('i_order_details.lab_id', $lab)->where('i_order_details.qty', '>', 0)
            ->whereNotIn('i_orders.status', self::CANCELLED)->whereNotIn('i_order_details.status', self::CANCELLED)
            ->when($supplier, fn (Builder $q) => $q->where('i_orders.supplier_id', $supplier));

        if ($overdue) {
            return $lines->whereNotIn('i_orders.status', ['COMPLETED', 'RECEIVED'])->where('i_order_details.status', '!=', 'RECEIVED')
                ->where('expected_date', '<', today())->whereRaw('coalesce(received_qty, 0) < qty');
        }

        return $lines->whereBetween('i_order_details.actual_date', [today()->subYearNoOverflow()->addDay()->toDateString(), today()->toDateString()])
            ->whereColumn('i_order_details.received_qty', '>=', 'i_order_details.qty');
    }

    public function receiptCases(int $lab, ?int $supplier): Builder
    {
        return VAPNonConformity::where('lab_id', $lab)->whereBetween('reported_at', [today()->subYearNoOverflow()->addDay(), now()->endOfDay()])
            ->whereIn('supplier_link->kind', ['receipt', 'historical_receipt', 'inventory_lot'])
            ->when($supplier, fn ($q) => $q->where('qualification_supplier_id', $supplier))
            ->whereNotNull('qualification_supplier_id');
    }

    /** @return Collection<int,int> Legacy case IDs mapped to the supplier recorded in the receipt. */
    public function legacyReceipts(int $lab, ?int $supplier): Collection
    {
        $legacy = VAPNonConformity::where('lab_id', $lab)->whereBetween('reported_at', [today()->subYearNoOverflow()->addDay(), now()->endOfDay()])
            ->whereNull('qualification_supplier_id')->where('occurrence_area', 'procurement_receipt')
            ->whereNotNull('evidence')->pluck('evidence', 'id')->map(fn (string $evidence): mixed => json_decode($evidence, true))
            ->filter(fn (mixed $data): bool => is_int($data['order_id'] ?? null) && $data['order_id'] > 0
                && is_int($data['supplier_id'] ?? null) && $data['supplier_id'] > 0 && (! $supplier || $supplier === $data['supplier_id']));
        if ($legacy->isEmpty()) {
            return collect();
        }
        $orders = InventoryOrder::withTrashed()->whereKey($legacy->pluck('order_id')->unique())
            ->get(['id', 'supplier_id', 'lab_id'])->keyBy('id');

        return $legacy->filter(function (array $data) use ($orders, $lab): bool {
            $order = $orders->get($data['order_id']);

            return ! $order || ($order->lab_id === $lab && $order->supplier_id === $data['supplier_id']);
        })->map(fn (array $data): int => $data['supplier_id']);
    }

    /** @return array<int, array{deliveries: int, on_time: int, on_time_rate: int|null, deviations: int, delivery_score: int|null, quality_score: int|null}> */
    public function bySupplier(int $labId, ?int $supplier = null): array
    {
        $deliveries = $this->lines($labId, $supplier)->toBase()
            ->selectRaw('i_orders.supplier_id, count(*) as deliveries, count(i_order_details.expected_date) as dated,
                count(case when cast(i_order_details.actual_date as date) <= cast(i_order_details.expected_date as date) then 1 end) as on_time')
            ->groupBy('i_orders.supplier_id')->get()->keyBy('supplier_id');
        $deviations = $this->receiptCases($labId, $supplier)->groupBy('qualification_supplier_id')
            ->selectRaw('qualification_supplier_id, count(*) as total')->pluck('total', 'qualification_supplier_id');
        foreach ($this->legacyReceipts($labId, $supplier) as $id) {
            $deviations[$id] = ($deviations[$id] ?? 0) + 1;
        }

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
