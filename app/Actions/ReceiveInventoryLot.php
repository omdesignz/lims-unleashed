<?php

namespace App\Actions;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\InventoryTransaction;
use App\Models\InventoryTransactionType;
use App\Models\User;
use App\Services\InventoryAvailability;
use App\Services\RawMaterialControl;
use App\Support\InventoryQuantity;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ReceiveInventoryLot
{
    /**
     * Called once per locked line inside the order receipt transaction.
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $receipt
     */
    public function execute(InventoryOrder $order, InventoryOrderDetail $line, User $operator, string $quantity, array $input, array $receipt, ?string $supplierBlock): InventoryBatch
    {
        $position = Inventory::forLaboratory($order->lab_id)->where('item_id', $line->item_id)
            ->where('warehouse_id', $line->warehouse_id)->lockForUpdate()->first();
        if (! $position) {
            $position = new Inventory([
                'lab_id' => $order->lab_id, 'item_id' => $line->item_id, 'warehouse_id' => $line->warehouse_id,
                'qty_available' => 0, 'min_stock_level' => 0, 'reorder_point' => 0, 'status' => 'AVAILABLE',
            ]);
            if (! $position->save()) {
                throw new RuntimeException('Receipt stock creation was rejected.');
            }
        }
        $total = InventoryQuantity::toScaled($position->qty_available) + InventoryQuantity::toScaled($quantity);
        if ($total > InventoryQuantity::MAX_SCALED) {
            throw ValidationException::withMessages(['items' => 'A recepção ultrapassa o saldo máximo deste armazém.']);
        }

        $batch = new InventoryBatch([
            'lab_id' => $order->lab_id, 'inventory_id' => $position->id, 'order_detail_id' => $line->id,
            'batch_number' => $input['batch_number'] ?? 'REC-'.$line->id.'-'.strtoupper(substr($receipt['request_id'], 0, 8)),
            'qty_received' => $quantity, 'qty_remaining' => $quantity, 'received_date' => $receipt['receive_date'],
            'expiry_date' => $input['expiry_date'] ?? null,
        ]);
        $batch->is_reference_material = $line->item->consumption_mode === 'reference' || ($input['is_reference_material'] ?? false);
        if ($batch->is_reference_material && (! $line->item->canIdentifyReference() || blank($input['batch_number'] ?? null))) {
            throw ValidationException::withMessages(['items' => 'Indique o lote do produtor e escolha um material com consumo por lote para verificar o certificado.']);
        }
        $batch->control_required = ! $batch->is_reference_material && RawMaterialControl::required($line->item);
        $expiry = InventoryAvailability::expiry($line->item, $batch);
        $reasons = array_filter([
            $supplierBlock,
            $batch->is_reference_material ? 'Certificado do material de referência por verificar.' : null,
            ($receipt['register_non_conformity'] ?? false) ? 'Não conformidade na recepção.' : null,
            $expiry && $expiry < today()->toDateString() ? 'Validade ultrapassada.' : null,
            ! $expiry && $line->item->is_reagent ? 'Confirme a validade do reagente.' : null,
            ($input['quarantine'] ?? false) ? ($input['inspection'] ?? 'Inspecção pendente.') : null,
            $batch->control_required ? RawMaterialControl::PENDING : null,
        ]);
        $batch->release_state = $reasons ? 'held' : 'released';
        $batch->recordDecision($operator, 'receipt', $reasons ? implode(' ', $reasons) : 'Recepção aceite.', [
            'inspection' => $input['inspection'] ?? null, 'internal_number' => empty($input['batch_number']),
            'order_reference' => $order->reference, 'unit_price' => $input['unit_price'] ?? $line->unit_price,
            'currency' => $line->currency, 'request_id' => $receipt['request_id'],
            'by_control' => $batch->control_required && count($reasons) === 1,
        ]);
        if (! $batch->save()) {
            throw new RuntimeException('Receipt lot persistence was rejected.');
        }

        $type = InventoryTransactionType::firstOrCreate(['code' => 'RECEIPT'], [
            'name' => 'Recepção', 'description' => 'Recepção de existências provenientes de pedidos de compra',
        ]);
        if (! $type->exists) {
            throw new RuntimeException('Receipt transaction type creation was rejected.');
        }
        $unitPrice = $input['unit_price'] ?? $line->unit_price;
        $totalCost = BigDecimal::of($unitPrice)->multipliedBy($quantity)->strippedOfTrailingZeros();
        $movement = new InventoryTransaction([
            'lab_id' => $order->lab_id, 'inventory_id' => $position->id, 'user_id' => $operator->id,
            'warehouse_id' => $line->warehouse_id, 'item_id' => $line->item_id, 'type_id' => $type->id,
            'batch_id' => $batch->id, 'qty' => $quantity, 'reason' => $receipt['reason'] ?? 'Recepção do pedido',
            'notes' => $receipt['notes'] ?? "Pedido {$order->reference} · lote {$batch->batch_number} · {$quantity} ao preço unitário de {$unitPrice} {$line->currency} (total: {$totalCost})",
            'created_at' => $receipt['receive_date'], 'updated_at' => $receipt['receive_date'],
        ]);
        $position->qty_available = InventoryQuantity::fromScaled($total);
        if (! $movement->save() || ! $position->save()
            || $position->fresh()?->qty_available !== InventoryQuantity::fromScaled($total)
            || $batch->fresh()?->qty_remaining !== $quantity || $movement->fresh()?->batch_id !== $batch->id) {
            throw new RuntimeException('Receipt ledger or stock persistence was rejected.');
        }

        return $batch;
    }
}
