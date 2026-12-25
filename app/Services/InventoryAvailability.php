<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class InventoryAvailability
{
    private const ISSUABLE = ['AVAILABLE', 'ON_HAND', 'RECEIVED'];

    public static function expiry(InventoryItem $item, ?InventoryBatch $lot = null): ?string
    {
        $catalogue = $item->reagent_expiry_date?->toDateString();
        $expiry = $lot?->expiry_date?->toDateString();

        return $catalogue && $expiry ? min($catalogue, $expiry) : ($expiry ?? $catalogue);
    }

    /** Today's release decision always applies, including to a backdated entry. */
    public static function block(InventoryItem $item, Inventory $position, ?InventoryBatch $lot, ?string $date = null): ?string
    {
        $today = today()->toDateString();
        $expiry = self::expiry($item, $lot);

        return match (true) {
            ! in_array($position->status?->value, self::ISSUABLE, true) => 'As existências deste armazém estão indisponíveis.',
            $lot?->release_state === 'withdrawn' => 'Este lote foi retirado.',
            $lot && $lot->release_state !== 'released' => 'Este lote está em quarentena.',
            $lot && $item->consumption_mode === 'reference' && ! $lot->is_reference_material => 'Identifique o lote como material de referência.',
            $lot?->is_reference_material && (! $lot->material_certificate_id || ! $lot->material_released_on || ! $expiry) => 'Falta verificar o certificado e libertar o lote.',
            $lot?->material_released_on && $lot->material_released_on->toDateString() > ($date ?? $today) => 'A data é anterior à libertação do material de referência.',
            $lot && $item->consumption_mode === 'reagent' && ! $expiry => 'Confirme a validade do lote antes da utilização.',
            $expiry && $expiry < $today => 'Validade ultrapassada. Não é possível utilizar estas existências.',
            $lot?->received_date && $lot->received_date->toDateString() > ($date ?? $today) => 'A data é anterior à recepção do lote.',
            default => null,
        };
    }

    private static function unlabelledBlock(InventoryItem $item): ?string
    {
        if ($item->consumption_mode === 'reference') {
            return 'Identifique o lote e verifique o certificado antes da saída.';
        }

        return $item->consumption_mode === 'reagent' && ! $item->reagent_expiry_date
            ? 'Confirme a validade do item ou identifique o lote com validade antes da saída.' : null;
    }

    public static function assertIssuable(InventoryItem $item, Inventory $position, ?InventoryBatch $lot, string $date): void
    {
        if ($date > today()->toDateString()) {
            throw ValidationException::withMessages(['date' => 'A data de saída não pode ser futura.']);
        }
        if ($reason = self::block($item, $position, $lot, $date) ?? ($lot ? null : self::unlabelledBlock($item))) {
            throw ValidationException::withMessages([$lot ? 'batch_id' : 'warehouse_id' => $reason]);
        }
        if ($lot?->control_required) {
            $root = $lot->root_batch_id
                ? InventoryBatch::where('lab_id', $lot->lab_id)->findOrFail($lot->originId()) : $lot;
            if ($reason = RawMaterialControl::releaseBlock($root)) {
                throw ValidationException::withMessages(['batch_id' => $reason]);
            }
        }
        if ($lot?->is_reference_material) {
            $root = $lot->root_batch_id
                ? InventoryBatch::where('lab_id', $lot->lab_id)->findOrFail($lot->originId()) : $lot;
            if ($root->material_certificate_id !== $lot->material_certificate_id || ! $root->is_reference_material
                || ! $lot->expiry_date || ! $root->expiry_date || $lot->expiry_date->gt($root->expiry_date)) {
                throw ValidationException::withMessages(['batch_id' => 'A versão ou validade deste lote não coincide com a recepção de origem.']);
            }
            if ($reason = ReferenceMaterialRegister::releaseBlock($root)) {
                throw ValidationException::withMessages(['batch_id' => $reason]);
            }
        }
    }

    /** The recorded balance includes every lot, even when a lot is held. */
    public static function describe(Inventory $position, InventoryItem $item): Inventory
    {
        $physical = InventoryQuantity::toScaled($position->qty_available);
        $loose = $physical;
        $usable = 0;
        $reason = self::block($item, $position, null);
        foreach ($position->batches as $batch) {
            $quantity = InventoryQuantity::toScaled($batch->qty_remaining);
            $loose -= $quantity;
            $batch->setAttribute('effective_expiry', self::expiry($item, $batch));
            $batch->setAttribute('issue_block', self::block($item, $position, $batch));
            if (! $batch->issue_block) {
                $usable += $quantity;
            }
        }
        if ($loose < 0) {
            $reason = 'O saldo dos lotes excede a contagem física. Reconcilie o armazém.';
            $usable = 0;
            foreach ($position->batches as $batch) {
                $batch->setAttribute('issue_block', $reason);
            }
        }
        $unlabelled = self::unlabelledBlock($item);
        $usable += $reason || $unlabelled ? 0 : $loose;
        $position->setAttribute('loose_issue_block', $unlabelled);
        $position->setAttribute('issue_block', $reason);
        $position->setAttribute('loose_quantity', InventoryQuantity::fromScaled(max(0, $loose)));
        $position->setAttribute('usable_quantity', InventoryQuantity::fromScaled($usable));
        $position->setAttribute('blocked_quantity', InventoryQuantity::fromScaled($physical - $usable));

        return $position;
    }

    /**
     * @param  Builder<Inventory>  $positions
     * @param  array<string,mixed>  $filters
     * @return Builder<Inventory>
     */
    public static function shortages(Builder $positions, array $filters): Builder
    {
        $balances = $positions->select('inventory.*')->selectRaw(self::usableSql().' AS usable_quantity');
        $query = Inventory::query()->fromSub($balances, 'inventory')->whereColumn('usable_quantity', '<=', 'reorder_point')
            ->when(($filters['severity'] ?? null) === 'critical', fn (Builder $q) => $q->whereColumn('usable_quantity', '<=', 'min_stock_level'))
            ->when(($filters['severity'] ?? null) === 'low', fn (Builder $q) => $q->whereColumn('usable_quantity', '>', 'min_stock_level'));

        match ($filters['sort_by'] ?? 'severity') {
            'current_stock' => $query->orderBy('usable_quantity'),
            'reorder_point' => $query->orderBy('reorder_point'),
            'item_name' => $query->orderBy(InventoryItem::withTrashed()->select('name')->whereColumn('i_items.id', 'inventory.item_id')),
            default => $query->orderByRaw('CASE WHEN usable_quantity <= 0 THEN 0 WHEN usable_quantity <= min_stock_level THEN 1 ELSE 2 END')
                ->orderByRaw('usable_quantity / NULLIF(reorder_point, 0)'),
        };

        return $query->orderBy('inventory.id');
    }

    /** SQL equivalent of describe() for server-side filters, totals and replenishment before pagination. */
    public static function usableSql(): string
    {
        $today = today()->toDateString();
        $statuses = implode("','", self::ISSUABLE);

        return "(CASE WHEN inventory.status IN ('$statuses')
            AND NOT EXISTS (SELECT 1 FROM i_items AS product WHERE product.id = inventory.item_id AND product.reagent_expiry_date < '$today')
            THEN (SELECT CASE WHEN COALESCE(SUM(lot.qty_remaining), 0) > inventory.qty_available THEN 0
                WHEN EXISTS (SELECT 1 FROM i_items AS product WHERE product.id = inventory.item_id
                     AND product.consumption_mode = 'reference')
                THEN COALESCE(SUM(CASE WHEN lot.is_reference_material AND lot.release_state = 'released' AND lot.expiry_date >= '$today'
                     AND lot.material_released_on <= '$today' AND lot.received_date <= '$today' THEN lot.qty_remaining ELSE 0 END), 0)
                WHEN EXISTS (SELECT 1 FROM i_items AS product WHERE product.id = inventory.item_id
                     AND product.consumption_mode = 'reagent' AND product.reagent_expiry_date IS NULL)
                THEN COALESCE(SUM(CASE WHEN lot.release_state = 'released' AND lot.expiry_date >= '$today'
                     AND (lot.received_date IS NULL OR lot.received_date <= '$today') THEN lot.qty_remaining ELSE 0 END), 0)
                ELSE inventory.qty_available - COALESCE(SUM(CASE WHEN lot.release_state <> 'released' OR lot.expiry_date < '$today'
                    OR lot.received_date > '$today' THEN lot.qty_remaining ELSE 0 END), 0) END
                FROM i_inventory_batches AS lot WHERE lot.inventory_id = inventory.id AND lot.lab_id = inventory.lab_id)
            ELSE 0 END)::numeric(18,4)";
    }
}
