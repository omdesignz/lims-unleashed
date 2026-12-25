<?php

namespace App\Actions;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryOrder;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\InventoryAvailability;
use App\Services\InventoryCatalogueAccess;
use App\Services\InventoryLotRegister;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\RawMaterialControl;
use App\Services\ReagentQualityControl;
use App\Services\ReagentTraceability;
use App\Services\ReferenceMaterialRegister;
use App\Services\SupplierConnections;
use App\Support\InventoryQuantity;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ControlInventoryLot
{
    public function __construct(
        private readonly InventoryLotRegister $register,
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly InventoryCatalogueAccess $catalogue,
        private readonly AdjustInventoryItemStock $adjust,
    ) {}

    private function operator(int $lab, int $user, bool $report = false, bool $supplier = false): User
    {
        abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
        $actor = $this->access->operator($user, $lab, 'edit_inventory');
        abort_unless($actor->can('view_inventory'), 403);
        abort_if($report && (! $actor->can('view_occurrences') || ! $actor->can('add_occurrences')), 403);
        abort_if($supplier && (! $actor->can('view_isuppliers') || ! $actor->can('view_iorders')), 403);

        return $actor;
    }

    /** Identify part of an existing loose balance. This is not a second receipt.
     * @param array<string,mixed> $values */
    public function register(int $lab, int $user, int $positionId, array $values): InventoryBatch
    {
        return DB::transaction(function () use ($lab, $user, $positionId, $values): InventoryBatch {
            $actor = $this->operator($lab, $user);
            $position = Inventory::forLaboratory($lab)->whereHas('warehouse')->whereHas('item')->lockForUpdate()->findOrFail($positionId);
            $item = $position->item;
            $this->catalogue->authorize($actor, $item, 'view');
            $position->setRelation('batches', $position->batches()->lockForUpdate()->get());
            InventoryAvailability::describe($position, $item);
            if (InventoryQuantity::compare($values['expected_loose'], $position->loose_quantity) !== 0
                || InventoryQuantity::compare($values['quantity'], $position->loose_quantity) > 0) {
                throw ValidationException::withMessages(['quantity' => 'O saldo sem lote mudou ou é insuficiente. Actualize a ficha.']);
            }
            $lot = new InventoryBatch([
                'inventory_id' => $position->id, 'lab_id' => $lab, 'batch_number' => $values['batch_number'],
                'qty_received' => $values['quantity'], 'qty_remaining' => $values['quantity'],
                'received_date' => $values['received_date'] ?? null, 'expiry_date' => $values['expiry_date'] ?? null,
            ]);
            $lot->is_reference_material = $item->consumption_mode === 'reference' || ($values['is_reference_material'] ?? false);
            if ($lot->is_reference_material && (! $item->canIdentifyReference() || ! $lot->received_date)) {
                throw ValidationException::withMessages(['received_date' => 'Indique a data de recepção e escolha um material com consumo por lote.']);
            }
            $expiry = InventoryAvailability::expiry($item, $lot);
            if ($lot->is_reference_material || ($values['quarantine'] ?? false) || ($expiry && $expiry < today()->toDateString()) || ($item->is_reagent && ! $expiry)) {
                $lot->release_state = 'held';
            }
            $lot->control_required = ! $lot->is_reference_material && RawMaterialControl::required($item);
            $controlOnly = $lot->control_required && $lot->release_state === 'released';
            if ($lot->control_required) {
                $lot->release_state = 'held';
            }
            $lot->recordDecision($actor, 'identify', $values['reason'], ['by_control' => $controlOnly]);
            abort_unless($lot->save() && $position->fresh()?->qty_available === $position->qty_available, 409);
            $this->catalogue->authorize($this->operator($lab, $user), $item, 'view');

            return $lot;
        });
    }

    /** @param array<string,mixed> $values */
    public function execute(int $lab, int $user, int $id, array $values): ?VAPNonConformity
    {
        return DB::transaction(function () use ($lab, $user, $id, $values): ?VAPNonConformity {
            $operation = $values['operation'];
            $report = $operation === 'report';
            $supplier = $report && ($values['supplier_related'] ?? false);
            $actor = $this->operator($lab, $user, $report, $supplier);
            $context = $this->register->context($lab, $actor, $id, true);
            $lot = $context['lot'];
            $item = $lot->inventory->item;
            $family = $context['family'];
            $active = $context['cases']->contains(fn (VAPNonConformity $case): bool => $case->status !== 'closed');
            abort_if($item->trashed() || $lot->inventory->warehouse->trashed(), 409);
            if (! hash_equals($context['revision'], $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'O lote, o saldo ou a decisão de qualidade mudou. Actualize a ficha.']);
            }
            $case = null;
            if ($report) {
                if ($active) {
                    throw ValidationException::withMessages(['operation' => 'Já existe uma investigação em curso para este lote.']);
                }
                $case = $this->report($actor, $lot, $supplier ? $context['order'] : null, $values);
                $context['root']->cases()->attach($case, ['lab_id' => $lab]);
                self::hold($family, $actor, 'report', 'Não conformidade '.$case->nc_number);
            } elseif ($operation === 'identify_material') {
                abort_unless($actor->can('view_iitems'), 403);
                if (! ReferenceMaterialRegister::canIdentify($context)) {
                    throw ValidationException::withMessages(['operation' => 'Escolha uma recepção identificada, ainda fechada, sem consumos ou transferências.']);
                }
                $lot->is_reference_material = true;
                $lot->release_state = 'held';
                $lot->recordDecision($actor, 'identify_material', $values['reason']);
                abort_unless($lot->save(), 409);
            } elseif ($operation === 'open') {
                $this->open($lot, $family, $actor, $values);
            } elseif ($operation === 'hold' && $lot->release_state === 'released') {
                self::hold($family, $actor, 'hold', $values['reason']);
            } elseif ($operation === 'release' && $lot->release_state === 'held') {
                if ($active || $context['block']) {
                    throw ValidationException::withMessages(['operation' => $active
                        ? 'Conclua e encerre a investigação antes da libertação.' : 'Regularize a qualificação do fornecedor antes da libertação.']);
                }
                if ($problem = RawMaterialControl::releaseBlock($context['root'])) {
                    throw ValidationException::withMessages(['operation' => $problem]);
                }
                if ($context['root']->is_reference_material && ($problem = ReferenceMaterialRegister::releaseBlock($context['root']))) {
                    throw ValidationException::withMessages(['operation' => $problem]);
                }
                if ($context['root']->preparation) {
                    if ($problem = ReagentTraceability::releaseBlock($context['root'], $actor)) {
                        throw ValidationException::withMessages(['operation' => $problem]);
                    }
                    if (blank($values['evidence'] ?? null)) {
                        throw ValidationException::withMessages(['evidence' => 'Indique a referência da verificação desta preparação.']);
                    }
                }
                $this->release($family, $actor, $item, $values);
            } elseif ($operation === 'withdraw') {
                $this->withdraw($lot, $actor, $values['reason']);
            } else {
                throw ValidationException::withMessages(['operation' => 'A operação não está disponível para este lote.']);
            }
            $this->catalogue->authorize($this->operator($lab, $user, $report, $supplier), $item, 'view');

            return $case;
        });
    }

    /** @param Collection<int,InventoryBatch> $family */
    private static function hold(Collection $family, User $actor, string $action, string $reason): void
    {
        foreach ($family as $part) {
            if ($part->release_state !== 'withdrawn') {
                $part->release_state = 'held';
                $part->recordDecision($actor, $action, $reason);
                abort_unless($part->save(), 409);
            }
        }
        if ($family->isNotEmpty()) {
            ReagentTraceability::flagSource($family->first(), $actor);
        }
    }

    /**
     * @param  Collection<int,InventoryBatch>  $family
     * @param  array<string,mixed>  $values
     */
    private function open(InventoryBatch $lot, Collection $family, User $actor, array $values): void
    {
        $item = $lot->inventory->item;
        $date = $values['opened_on'];
        $limit = $values['expiry_date'];
        $expiry = InventoryAvailability::expiry($item, $lot);
        if ((! $item->is_reagent && ! $lot->is_reference_material) || ! $expiry || $lot->opened_on || InventoryQuantity::compare($lot->qty_remaining, 0) <= 0
            || InventoryAvailability::block($item, $lot->inventory, $lot)) {
            throw ValidationException::withMessages(['operation' => 'A abertura exige um lote disponível com validade confirmada.']);
        }
        if ($lot->material_released_on && $date < $lot->material_released_on->toDateString()) {
            throw ValidationException::withMessages(['opened_on' => 'A abertura não pode ser anterior à libertação do material.']);
        }
        if ($lot->received_date && $date < $lot->received_date->toDateString()) {
            throw ValidationException::withMessages(['opened_on' => 'A abertura não pode ser anterior à entrada neste armazém.']);
        }
        if ($limit < $date || $limit > $expiry) {
            throw ValidationException::withMessages(['expiry_date' => 'Indique uma data entre a abertura e a validade actual.']);
        }
        foreach ($family as $part) {
            if ($part->opened_on || ($part->expiry_date && $part->expiry_date->toDateString() < $limit)) {
                throw ValidationException::withMessages(['operation' => 'Confirme o histórico de abertura e validade das parcelas deste lote.']);
            }
            $part->opened_on = $date;
            $part->sealed_expiry_date = $part->expiry_date;
            $part->expiry_date = $limit;
            $part->recordDecision($actor, 'open', $values['reason'], ['opened_on' => $date, 'previous_expiry' => $expiry]);
            abort_unless($part->save(), 409);
        }
        if ($limit < today()->toDateString()) {
            ReagentTraceability::flagSource($lot, $actor, $limit);
        }
    }

    public static function flagAgain(VAPNonConformity $case, User $actor): void
    {
        $roots = DB::table('inventory_batch_cases')->where('lab_id', $case->lab_id)->where('non_conformity_id', $case->id)->pluck('batch_id');
        foreach ($roots as $root) {
            $lots = InventoryBatch::fromReceipt($case->lab_id, $root)->orderBy('id')->lockForUpdate()->get();
            self::hold($lots, $actor, 'reopened', 'Investigação retomada · '.$case->nc_number);
        }
    }

    /** @param Collection<int,InventoryBatch> $family
     * @param array<string,mixed> $values */
    private function release(Collection $family, User $actor, InventoryItem $item, array $values): void
    {
        foreach ($family as $part) {
            if ($part->release_state !== 'held') {
                continue;
            }
            if (! empty($values['expiry_date'])) {
                if ($part->expiry_date && $part->expiry_date->toDateString() !== $values['expiry_date']) {
                    throw ValidationException::withMessages(['expiry_date' => 'A libertação não pode alterar uma validade já registada.']);
                }
                $part->expiry_date = $values['expiry_date'];
            }
            $expiry = InventoryAvailability::expiry($item, $part);
            if (($item->is_reagent && ! $expiry) || ($expiry && $expiry < today()->toDateString())) {
                throw ValidationException::withMessages(['expiry_date' => 'Confirme uma validade em vigor. Um lote vencido não pode ser libertado.']);
            }
            if ($part->is_reference_material) {
                $part->material_released_on = today();
            }
            $part->release_state = 'released';
            $part->recordDecision($actor, 'release', $values['reason'], ['evidence' => $values['evidence'] ?? null]);
            abort_unless($part->save(), 409);
        }
    }

    private function withdraw(InventoryBatch $lot, User $actor, string $reason): void
    {
        $position = $lot->inventory;
        $expiry = InventoryAvailability::expiry($position->item, $lot);
        if (InventoryQuantity::compare($lot->qty_remaining, 0) <= 0 ||
            ($lot->release_state !== 'held' && (! $expiry || $expiry >= today()->toDateString()))) {
            throw ValidationException::withMessages(['operation' => 'A retirada exige saldo e um lote vencido ou em quarentena.']);
        }
        $quantity = $lot->qty_remaining;
        $this->adjust->execute($lot->lab_id, $actor, $position->item, [
            'warehouse_id' => $position->warehouse_id, 'batch_id' => $lot->id, 'adjustment_type' => 'remove',
            'quantity' => $quantity, 'reason' => 'Retirada do lote #'.$lot->id, 'notes' => $reason,
        ], expectedInventoryId: $position->id);
        $lot->refresh();
        abort_unless(InventoryQuantity::compare($lot->qty_remaining, 0) === 0, 409);
        if ($lot->release_state === 'held') {
            ReagentQualityControl::markBatches($lot->lab_id, [$lot->originId()]);
        }
        $lot->release_state = 'withdrawn';
        $lot->recordDecision($actor, 'withdraw', $reason, ['quantity' => $quantity]);
        abort_unless($lot->save(), 409);
    }

    /** @param array<string,mixed> $values */
    private function report(User $actor, InventoryBatch $lot, ?InventoryOrder $order, array $values): VAPNonConformity
    {
        if (($values['supplier_related'] ?? false) && ! $order?->supplier_id) {
            throw ValidationException::withMessages(['supplier_related' => 'Este lote não tem uma compra confirmada.']);
        }
        $item = $lot->inventory->item;
        $warehouse = $lot->inventory->warehouse;
        $severity = $values['severity'];
        $case = new VAPNonConformity([
            'lab_id' => $lot->lab_id, 'department_id' => $item->department_id,
            'nc_number' => (new VAPNonConformity)->generateNcNumber($lot->lab_id),
            'title' => $values['title'], 'severity' => $severity, 'status' => 'opened', 'category' => 'quality',
            'description' => $values['reason']."\n\n{$item->name} · lote {$lot->batch_number} · {$warehouse->name} · saldo {$lot->qty_remaining}",
            'batch_number' => $lot->batch_number, 'occurrence_area' => 'inventory_lot',
            'reported_by_id' => $actor->id, 'reported_by' => $actor->name, 'reported_at' => now(),
            'due_date' => now()->addDays(in_array($severity, ['critical', 'high'], true) ? 7 : 14),
            'containment' => 'Utilização suspensa nos armazéns com existências desta recepção. Rever os consumos e as transferências.',
            'evidence' => json_encode([
                'inventory_item_id' => $item->id, 'batch_id' => $lot->id, 'root_batch_id' => $lot->originId(), 'warehouse_id' => $warehouse->id,
                'qty_remaining' => $lot->qty_remaining, 'expiry_date' => InventoryAvailability::expiry($item, $lot),
                'order_id' => $order?->id, 'supplier_id' => $order?->supplier_id,
            ], JSON_THROW_ON_ERROR),
        ]);
        $case->plan_started_at = now();
        if ($order) {
            SupplierConnections::receipt($order, $actor, $case);
            $case->supplier_link = [...$case->supplier_link, 'kind' => 'inventory_lot'];
        }
        abort_unless($case->save(), 409);
        if ($order) {
            app(SupplierAssessmentNotifier::class)->notifyDeviation($case, $actor);
        }

        return $case;
    }
}
