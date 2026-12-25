<?php

namespace App\Http\Resources;

use App\Services\ReagentRegister;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryReagentConsumptionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = $this->item;
        $itemData = $item ? (new InventoryReagentChoiceResource($item))->resolve($request) : null;
        if ($itemData !== null && $request->routeIs('vap-inventory.reagents.consumption.show')) {
            $itemData += $item->only(['internal_code', 'brand', 'model', 'serial_number']);
            $itemData['supplier'] = $item->supplier ? ['id' => $item->supplier->id, 'name' => $item->supplier->name] : null;
        }
        $warehouse = $this->warehouse ? ['id' => $this->warehouse->id, 'name' => $this->warehouse->name] : null;
        if ($warehouse !== null && $this->warehouse->relationLoaded('location')) {
            $warehouse['location'] = $this->warehouse->location ? ['id' => $this->warehouse->location->id, 'name' => $this->warehouse->location->name] : null;
        }
        $reversal = $this->reversal;

        $target = [];
        if ($this->preparation_batch_id || $this->sample_entry_id) {
            $target = ['can_reverse' => false, 'expiry_at_use' => $this->expiry_at_use];
            if (ReagentRegister::readable($request->user())) {
                if ($this->preparation_batch_id && $this->preparationLot?->lab_id === $this->lab_id) {
                    $target['destination'] = ['label' => 'Preparação · '.$this->preparationLot->batch_number,
                        'url' => route('vap-inventory.lots.show', $this->preparation_batch_id), 'kind' => 'preparation'];
                }
                if ($this->sample_entry_id && $request->user()->can('view_samples') && $this->qualityEntry?->lab_id === $this->lab_id) {
                    $target['destination'] = ['label' => 'CQ interno #'.$this->sample_entry_id, 'kind' => 'quality',
                        'url' => route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $this->sample_entry_id])];
                    $target['can_reverse'] = $request->user()->can('edit_samples') && $this->qualityEntry->status !== 'CANCELADO'
                        && $this->qualityEntry->retention_status !== 'discarded';
                }
            }
        }

        if ($this->material_certificate_id && ReagentRegister::readable($request->user()) && $this->materialCertificate?->lab_id === $this->lab_id) {
            $target['certificate'] = [...$this->materialCertificate->identity($this->batch_id), 'withdrawn' => $this->materialCertificate->decision === 'withdrawn'];
            $target['expiry_at_use'] = $this->expiry_at_use;
        }

        return $target + $this->resource->only(['id', 'reagent_id', 'reagent_name', 'quantity_used', 'used_by', 'used_at', 'remarks', 'date', 'user_id', 'warehouse_id', 'created_at']) + [
            'batch' => $this->batch ? [...$this->batch->only('id', 'batch_number', 'release_state'),
                'expiry_date' => $this->batch->expiry_date?->toDateString()] : null,
            'equipment' => $request->user()->can('view_iequipments') ? $this->equipment?->only('id', 'name', 'internal_code') : null,
            'item' => $itemData,
            'warehouse' => $warehouse,
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'reversal' => $reversal ? $reversal->only(['id', 'consumption_id', 'inventory_transaction_id', 'user_id', 'reversed_at']) + [
                'user' => $reversal->user ? ['id' => $reversal->user->id, 'name' => $reversal->user->name] : null,
            ] : null,
        ];
    }
}
