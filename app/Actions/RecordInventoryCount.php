<?php

namespace App\Actions;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItemWarehouse;
use App\Models\User;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Brings the balances of one warehouse in line with a physical count. Every
 * difference becomes a stock correction; nothing is written when one line fails.
 */
class RecordInventoryCount
{
    public function __construct(private readonly AdjustInventoryItemStock $adjustStock) {}

    /**
     * @param  list<array{inventory_id: int, batch_id?: ?int, expected: string|int|float, counted: string|int|float, notes?: ?string}>  $lines
     * @return array{counted: int, corrected: int}
     */
    public function execute(int $labId, User $operator, InventoryItemWarehouse $warehouse, array $lines): array
    {
        return DB::transaction(function () use ($labId, $operator, $warehouse, $lines): array {
            $positions = Inventory::query()->forLaboratory($labId)->where('warehouse_id', $warehouse->id)
                ->whereKey(array_column($lines, 'inventory_id'))->with(['item.unit', 'batches'])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $corrected = 0;

            // Lots first: what is left outside them can only be set once they are right.
            foreach (collect($lines)->sortBy(fn (array $line): int => isset($line['batch_id']) ? 0 : 1) as $index => $line) {
                $position = $positions->get($line['inventory_id']);
                if (! $position?->item) {
                    throw ValidationException::withMessages(["lines.{$index}.counted" => 'Este item já não está neste armazém.']);
                }
                $batch = isset($line['batch_id']) ? $position->batches->firstWhere('id', $line['batch_id']) : null;
                if (isset($line['batch_id']) && ! $batch) {
                    throw ValidationException::withMessages(["lines.{$index}.counted" => 'Este lote já não está neste armazém.']);
                }
                $recorded = $batch ? $batch->qty_remaining : self::loose($position);
                if (InventoryQuantity::compare($recorded, $line['expected']) !== 0) {
                    throw ValidationException::withMessages(["lines.{$index}.counted" => 'O saldo mudou para '.self::display($recorded).' enquanto contava. Confirme a quantidade.']);
                }
                if (InventoryQuantity::compare($recorded, $line['counted']) === 0) {
                    continue;
                }

                try {
                    $this->adjustStock->execute($labId, $operator, $position->item, [
                        'warehouse_id' => $warehouse->id,
                        'adjustment_type' => 'set',
                        'quantity' => $batch ? (string) $line['counted'] : InventoryQuantity::add($line['counted'], self::inBatches($position->batches()->get())),
                        'reason' => 'physical_count',
                        'notes' => trim('Contagem física. '.($line['notes'] ?? '')),
                        'batch_id' => $batch?->id,
                    ], expectedInventoryId: $position->id);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(["lines.{$index}.counted" => collect($exception->errors())->flatten()->first()]);
                }
                $corrected++;
            }

            return ['counted' => count($lines), 'corrected' => $corrected];
        });
    }

    /** What the position holds outside any lot. */
    public static function loose(Inventory $position): string
    {
        return InventoryQuantity::subtract($position->qty_available, self::inBatches($position->batches));
    }

    /** @param Collection<int, InventoryBatch> $batches */
    private static function inBatches(Collection $batches): string
    {
        return $batches->reduce(fn (string $sum, InventoryBatch $batch): string => InventoryQuantity::add($sum, $batch->qty_remaining), '0');
    }

    private static function display(string $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 4, ',', ' '), '0'), ',');
    }
}
