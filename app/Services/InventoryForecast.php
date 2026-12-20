<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How fast an item leaves the shelf and how long the stock in hand lasts. The pace
 * is what was consumed or removed over the last 90 days; transfers between
 * warehouses of the same laboratory are not use.
 */
class InventoryForecast
{
    public const WINDOW_DAYS = 90;

    /** One busy week must not read as a rate, so a short history counts as two weeks. */
    private const MINIMUM_DAYS = 14;

    /**
     * Average quantity used per calendar day, for the items that were used at all.
     *
     * @param  list<int>  $itemIds
     * @return array<int, float>
     */
    public function dailyUse(int $labId, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $since = now()->subDays(self::WINDOW_DAYS);

        return DB::table('itransactions')->join('itransaction_types', 'itransaction_types.id', '=', 'itransactions.type_id')
            ->where('itransactions.lab_id', $labId)->whereIn('itransactions.item_id', $itemIds)->whereNull('itransactions.deleted_at')
            ->groupBy('itransactions.item_id')
            ->selectRaw("itransactions.item_id, MIN(itransactions.created_at) AS first_at,
                SUM(CASE WHEN itransactions.created_at < ? THEN 0
                    WHEN itransaction_types.code IN ('consumption', 'stock_adjustment_remove') THEN itransactions.qty
                    WHEN itransaction_types.code = 'consumption_reversal' THEN -itransactions.qty ELSE 0 END) AS used", [$since])
            ->get()
            ->mapWithKeys(function (object $row): array {
                $days = min(self::WINDOW_DAYS, max(self::MINIMUM_DAYS, (int) ceil(Carbon::parse($row->first_at)->diffInDays(now(), true))));

                return [(int) $row->item_id => max(0.0, (float) $row->used) / $days];
            })
            ->filter(fn (float $perDay): bool => $perDay > 0)
            ->all();
    }

    /** Whole days the quantity lasts at this pace; null when the item is not being used. */
    public function daysLeft(float $available, ?float $perDay): ?int
    {
        return $perDay === null || $perDay <= 0 ? null : (int) floor(max(0, $available) / $perDay);
    }

    /**
     * What to order for one stock position: the item's own order quantity, or enough
     * to reach twice the reorder point when none is set. Null above the reorder point.
     */
    public function suggestedOrder(float $available, float $reorderPoint, float $orderQuantity): ?float
    {
        if ($reorderPoint <= 0 || $available > $reorderPoint) {
            return null;
        }
        $shortfall = max(0.0, $reorderPoint - $available);
        if ($orderQuantity > 0) {
            // Whole orders, as many as it takes to leave the reorder point behind.
            return $orderQuantity * max(1, (int) ceil($shortfall / $orderQuantity));
        }

        return round($reorderPoint * 2 - $available, 4);
    }

    /**
     * Balance of the item at the end of each day, rebuilt backwards from the stock in
     * hand. Days before the first movement that can be explained are left out.
     *
     * @return list<array{date: string, balance: float}>
     */
    public function balanceHistory(int $labId, InventoryItem $item, int $days = self::WINDOW_DAYS): array
    {
        $balance = (float) Inventory::query()->where('lab_id', $labId)->where('item_id', $item->id)->sum('qty_available');
        $movements = InventoryTransaction::query()->where('lab_id', $labId)->where('item_id', $item->id)
            ->where('created_at', '>=', today()->subDays($days))->with('type:id,code')->latest('created_at')->latest('id')
            ->get(['id', 'type_id', 'qty', 'notes', 'created_at'])
            ->groupBy(fn (InventoryTransaction $movement): string => $movement->created_at->toDateString());
        if ($movements->isEmpty()) {
            return [];
        }

        $history = [];
        for ($day = today(); $day->gte(today()->subDays($days)); $day = $day->copy()->subDay()) {
            $date = $day->toDateString();
            $history[] = ['date' => $date, 'balance' => round($balance, 4)];
            foreach ($movements->get($date, []) as $movement) {
                $change = $this->change($movement);
                if ($change === null) {
                    return array_reverse($history);
                }
                $balance -= $change;
            }
            if ($balance < -0.00005) {
                // Stock moved without a movement before this day; earlier balances would be invented.
                break;
            }
        }

        return array_reverse($history);
    }

    /** Signed effect of a movement on the balance, null when it cannot be told. */
    private function change(InventoryTransaction $movement): ?float
    {
        if ($movement->is_addition) {
            return (float) $movement->qty;
        }
        if ($movement->is_deduction) {
            return -(float) $movement->qty;
        }
        // A correction stores the counted balance; the one it replaced is in its note.
        if (preg_match('/(?:Saldo anterior|existências anteriores): ([\d.]+?); (?:saldo novo|existências novas): ([\d.]+?)\.(?:\s|$)/u', (string) $movement->notes, $found)) {
            return (float) $found[2] - (float) $found[1];
        }

        return null;
    }
}
