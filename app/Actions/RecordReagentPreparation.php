<?php

namespace App\Actions;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryTransaction;
use App\Models\InventoryTransactionType;
use App\Models\User;
use App\Services\CalibrationTraceUsage;
use App\Services\InventoryAvailability;
use App\Services\InventoryUsage;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\RawMaterialControl;
use App\Services\ReagentRegister;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RecordReagentPreparation
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly CalibrationTraceUsage $references,
        private readonly ConsumeInventoryReagent $consume,
        private readonly ReagentRegister $register,
    ) {}

    private function actor(int $lab, int $user, bool $references): User
    {
        $actor = $this->access->operator($user, $lab, 'edit_inventory');
        abort_unless(ReagentRegister::canPrepare($actor) && (! $references || $actor->can('view_calibrations')), 403);

        return $actor;
    }

    /** @param array<string,mixed> $values */
    public function execute(int $lab, int $user, array $values): InventoryBatch
    {
        return DB::transaction(function () use ($lab, $user, $values): InventoryBatch {
            $ids = array_map('intval', $values['reference_ids'] ?? []);
            $actor = $this->actor($lab, $user, (bool) $ids);
            $request = strtolower($values['request_id']);
            $signature = hash('sha256', json_encode([$lab, $user, $values], JSON_THROW_ON_ERROR));
            $saved = InventoryBatch::where('lab_id', $lab)->where('preparation_request_id', $request)->lockForUpdate()->first();
            if ($saved) {
                if (! hash_equals($saved->preparation['signature'], $signature)) {
                    throw ValidationException::withMessages(['request_id' => 'Este formulário já foi usado para outra preparação. Abra um novo registo.']);
                }

                return $saved;
            }

            $product = $this->register->products($lab)->lockForUpdate()->find($values['item_id']);
            if (! $product) {
                throw ValidationException::withMessages(['item_id' => 'Escolha um reagente activo deste laboratório com unidade definida.']);
            }
            $date = $values['prepared_on'];
            if ($product->reagent_expiry_date && $values['expiry_date'] > $product->reagent_expiry_date->toDateString()) {
                throw ValidationException::withMessages(['expiry_date' => 'A validade ultrapassa o limite indicado na ficha do item.']);
            }
            $warehouse = InventoryItemWarehouse::where('lab_id', $lab)->lockForUpdate()->find($values['warehouse_id']);
            if (! $warehouse) {
                throw ValidationException::withMessages(['warehouse_id' => 'Indique um armazém activo deste laboratório.']);
            }
            $number = $values['batch_number'] ?? 'PR-'.str_replace('-', '', $date).'-'.strtoupper(substr($request, 0, 8));
            if (InventoryBatch::where('lab_id', $lab)->whereHas('inventory', fn ($query) => $query->where('item_id', $product->id))
                ->whereRaw('LOWER(batch_number) = LOWER(?)', [$number])->exists()) {
                throw ValidationException::withMessages(['batch_number' => 'Este número de lote já existe para o reagente.']);
            }

            $equipment = isset($values['equipment_id']) ? (int) $values['equipment_id'] : null;
            $equipmentVersion = $equipment ? InventoryUsage::checkEquipment($lab, $user, $equipment, $product->id) : null;
            $certificates = $ids ? $this->references->resolve($lab, $ids, $date) : collect();
            $inputs = $this->sources($lab, $actor, $values['sources'], $date);
            $position = Inventory::forLaboratory($lab)->where('item_id', $product->id)
                ->where('warehouse_id', $warehouse->id)->lockForUpdate()->first()
                ?? new Inventory(['lab_id' => $lab, 'item_id' => $product->id, 'warehouse_id' => $warehouse->id,
                    'qty_available' => 0, 'min_stock_level' => 0, 'reorder_point' => 0, 'status' => 'AVAILABLE']);
            $quantity = InventoryQuantity::fromScaled(InventoryQuantity::toScaled($values['quantity']));
            $balance = InventoryQuantity::toScaled($position->qty_available) + InventoryQuantity::toScaled($quantity);
            if ($balance > InventoryQuantity::MAX_SCALED) {
                throw ValidationException::withMessages(['quantity' => 'O saldo final ultrapassa o limite do armazém.']);
            }

            $position->qty_available = InventoryQuantity::fromScaled($balance);
            if (! $position->save()) {
                throw new RuntimeException('Prepared stock was not saved.');
            }
            $batch = new InventoryBatch([
                'lab_id' => $lab, 'inventory_id' => $position->id, 'batch_number' => $number,
                'qty_received' => $quantity, 'qty_remaining' => $quantity, 'received_date' => $date,
                'expiry_date' => $values['expiry_date'], 'release_state' => 'held',
            ]);
            $batch->prepared_by_id = $actor->id;
            $batch->preparation_request_id = $request;
            $proof = [
                'signature' => $signature, 'reference' => $values['reference'], 'storage' => $values['storage'] ?? null,
                'notes' => $values['notes'] ?? null, 'operator' => $actor->name, 'item' => $product->name,
                'unit' => $product->unit->code, 'equipment_id' => $equipment, 'equipment_revision' => $equipmentVersion,
                'certificates' => $certificates->map(fn (array $ref): array => [
                    'id' => $ref['certificate']['id'], 'code' => $ref['code'], 'number' => $ref['certificate']['number'],
                    'version' => $ref['version'], 'chain' => $ref['chain'],
                ])->values()->all(),
                'sources' => $inputs->map(fn (InventoryBatch $lot): array => [
                    'id' => $lot->id, 'number' => $lot->batch_number, 'item' => $lot->inventory->item->name,
                    'unit' => $lot->inventory->item->unit->code, 'expiry' => InventoryAvailability::expiry($lot->inventory->item, $lot),
                ])->values()->all(),
            ];
            $batch->preparation = $proof;
            $batch->control_required = RawMaterialControl::required($product);
            $batch->recordDecision($actor, 'prepare', 'Preparação registada. Aguarda verificação para libertação.');
            $decision = $batch->quality_log;
            if (! $batch->save()) {
                throw new RuntimeException('Prepared lot was not saved.');
            }

            $ledger = $this->movement($position, $actor, $batch);
            foreach ($inputs as $index => $source) {
                try {
                    $this->consume->execute($lab, $actor, $source->inventory->item, [
                        'warehouse_id' => $source->inventory->warehouse_id, 'batch_id' => $source->id,
                        'material_certificate_id' => $values['sources'][$index]['material_certificate_id'] ?? null,
                        'quantity_used' => $values['sources'][$index]['quantity'], 'date' => $date, 'used_by' => $actor->name,
                        'usage_type' => 'preparation', 'equipment_id' => $equipment, 'remarks' => 'Preparação do lote '.$number.' #'.$batch->id,
                    ], $batch);
                } catch (ValidationException $exception) {
                    $field = isset($exception->errors()['quantity_used']) ? 'quantity' : 'batch_id';
                    throw ValidationException::withMessages(["sources.$index.$field" => collect($exception->errors())->flatten()->first()]);
                }
                if ($source->inventory_id === $position->id) {
                    $balance -= InventoryQuantity::toScaled($values['sources'][$index]['quantity']);
                }
            }
            $this->references->record($lab, $ids, $user, $date, ['purpose' => $values['reference'], 'batch_id' => $batch->id]);
            if ($ids && $this->references->resolve($lab, $ids, $date)->pluck('version')->all() !== $certificates->pluck('version')->all()) {
                throw ValidationException::withMessages(['reference_ids' => 'A referência mudou. Confirme a selecção.']);
            }
            if ($equipment && $equipmentVersion !== InventoryUsage::checkEquipment($lab, $user, $equipment, $product->id)) {
                throw ValidationException::withMessages(['equipment_id' => 'O estado do equipamento mudou. Confirme a preparação.']);
            }
            $this->actor($lab, $user, (bool) $ids);
            $stored = InventoryBatch::whereKey($batch->id)->where([
                'lab_id' => $lab, 'inventory_id' => $position->id, 'batch_number' => $number, 'prepared_by_id' => $user,
                'qty_received' => $quantity, 'qty_remaining' => $quantity, 'release_state' => 'held',
                'preparation_request_id' => $request, 'preparation' => json_encode($proof, JSON_THROW_ON_ERROR),
            ])->first();
            $credited = InventoryTransaction::forLaboratory($lab)->whereKey($ledger->id)->where([
                'batch_id' => $batch->id, 'inventory_id' => $position->id, 'item_id' => $product->id, 'warehouse_id' => $warehouse->id,
                'user_id' => $user, 'qty' => $quantity,
            ])->whereHas('type', fn ($query) => $query->where('code', 'reagent_preparation'))->exists();
            $reconciled = Inventory::forLaboratory($lab)->whereKey($position->id)->where([
                'item_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty_available' => InventoryQuantity::fromScaled($balance),
            ])->exists();
            if (! $stored || ! $credited || ! $reconciled || $stored->received_date->toDateString() !== $date
                || $stored->expiry_date->toDateString() !== $values['expiry_date'] || $stored->quality_log !== $decision
                || $stored->inputs()->whereIn('batch_id', $inputs->pluck('id'))->distinct()->count('batch_id') !== $inputs->count()) {
                throw new RuntimeException('Reagent preparation evidence changed.');
            }

            return $stored;
        });
    }

    /** @param list<array{batch_id:int,quantity:string,material_certificate_id?:int|null}> $rows
     * @return Collection<int,InventoryBatch> */
    private function sources(int $lab, User $actor, array $rows, string $date): Collection
    {
        $lots = $this->register->sources($lab, $actor)->whereKey(array_column($rows, 'batch_id'))
            ->orderBy('i_inventory_batches.id')->lockForUpdate()->get()->keyBy('id');

        return collect($rows)->map(function (array $row, int $index) use ($lots, $date): InventoryBatch {
            $lot = $lots->get($row['batch_id']);
            if (! $lot || ($problem = ReagentRegister::unavailable($lot, $date))) {
                throw ValidationException::withMessages(["sources.$index.batch_id" => $lot ? $problem : 'Seleccione um lote de origem disponível.']);
            }
            if (InventoryQuantity::compare($lot->qty_remaining, $row['quantity']) < 0) {
                throw ValidationException::withMessages(["sources.$index.quantity" => 'O lote não tem saldo suficiente.']);
            }

            return $lot;
        });
    }

    private function movement(Inventory $position, User $actor, InventoryBatch $batch): InventoryTransaction
    {
        $type = InventoryTransactionType::withTrashed()->firstOrCreate(['code' => 'reagent_preparation'], [
            'name' => 'Preparação de reagente', 'description' => 'Entrada de lote preparado internamente.',
        ]);
        if (! $type->exists || $type->trashed()) {
            throw ValidationException::withMessages(['quantity' => 'O movimento de preparação está indisponível.']);
        }
        $movement = new InventoryTransaction([
            'lab_id' => $position->lab_id, 'inventory_id' => $position->id, 'warehouse_id' => $position->warehouse_id,
            'item_id' => $position->item_id, 'batch_id' => $batch->id, 'user_id' => $actor->id,
            'qty' => $batch->qty_received, 'type_id' => $type->id, 'reason' => 'Preparação de reagente',
            'notes' => 'Lote '.$batch->batch_number.' · '.$batch->preparation['reference'],
            'created_at' => $batch->received_date, 'updated_at' => now(),
        ]);
        if (! $movement->save()) {
            throw new RuntimeException('Preparation movement was not saved.');
        }

        return $movement;
    }
}
