<?php

namespace App\Support;

use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the laboratory's own orders say about each supplier in the last twelve months:
 * deliveries that kept their date, receptions that ended in a non-conformity and lots rejected by internal control.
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

    /**
     * Received lots whose internal control ended in a rejection. A lot that already has a case
     * against the supplier is left out, so the same delivery never counts twice.
     *
     * @return Collection<int,int> Rejected lots by supplier.
     */
    public function rejectedLots(int $lab, ?int $supplier): Collection
    {
        return VAPSampleEntry::withTrashed()->where('sample_entries.lab_id', $lab)
            ->where('client_submitted_info->qc_release->decision', 'rejected')
            ->whereRaw("(client_submitted_info->'qc_release'->>'decided_at')::timestamptz >= ?", [today()->subYearNoOverflow()->addDay()])
            ->join('i_inventory_batches', 'i_inventory_batches.id', '=', 'sample_entries.inventory_batch_id')
            ->join('i_order_details', 'i_order_details.id', '=', 'i_inventory_batches.order_detail_id')
            ->join('i_orders', 'i_orders.id', '=', 'i_order_details.order_id')->whereNotNull('i_orders.supplier_id')
            ->when($supplier, fn (Builder $q) => $q->where('i_orders.supplier_id', $supplier))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('inventory_batch_cases')
                ->join('v_non_conformities', 'v_non_conformities.id', '=', 'inventory_batch_cases.non_conformity_id')
                ->whereColumn('inventory_batch_cases.batch_id', 'i_inventory_batches.id')
                ->whereNull('v_non_conformities.deleted_at')->whereNotNull('v_non_conformities.qualification_supplier_id'))
            ->groupBy('i_orders.supplier_id')->toBase()
            ->selectRaw('i_orders.supplier_id, count(distinct i_inventory_batches.id) as lots')->pluck('lots', 'supplier_id')
            ->map(fn (mixed $count): int => (int) $count);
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

    /** @return array<int, array{deliveries: int, on_time: int, on_time_rate: int|null, deviations: int, rejected_lots: int, delivery_score: int|null, quality_score: int|null}> */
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

        $rejected = $this->rejectedLots($labId, $supplier);

        return $deliveries->keys()->merge($deviations->keys())->merge($rejected->keys())->unique()->mapWithKeys(function (int|string $supplier) use ($deliveries, $deviations, $rejected): array {
            $row = $deliveries->get($supplier);
            $count = (int) ($row->deliveries ?? 0);
            $dated = (int) ($row->dated ?? 0);
            $rate = $dated > 0 ? (int) round($row->on_time / $dated * 100) : null;
            $problems = (int) ($deviations[$supplier] ?? 0);
            $rejections = (int) $rejected->get($supplier, 0);

            return [(int) $supplier => [
                'deliveries' => $count,
                'on_time' => (int) ($row->on_time ?? 0),
                'on_time_rate' => $rate,
                'deviations' => $problems,
                'rejected_lots' => $rejections,
                'delivery_score' => $dated >= self::ENOUGH_DELIVERIES ? $this->score($rate, [95, 85, 70, 50]) : null,
                'quality_score' => $count >= self::ENOUGH_DELIVERIES ? $this->score(100 - ($problems + $rejections) / $count * 100, [100, 95, 85, 70]) : null,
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
