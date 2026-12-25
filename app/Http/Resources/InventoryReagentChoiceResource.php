<?php

namespace App\Http\Resources;

use App\Services\ReagentRegister;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryReagentChoiceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id, 'name' => $this->name, 'code' => $this->code,
            'category' => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name] : null,
            'unit' => $this->unit ? ['id' => $this->unit->id, 'code' => $this->unit->code] : null,
            'reagent_expiry_date' => $this->reagent_expiry_date,
            'is_archived' => $this->resource->trashed(),
        ];
        if ($this->resource->relationLoaded('inventory')) {
            $data['inventory'] = $this->inventory->map(fn ($stock): array => $stock->only(['warehouse_id', 'qty_available']))->all();
            if ($request->routeIs('vap-inventory.reagents.consumption.create')) {
                $read = ReagentRegister::readable($request->user());
                $data['reagent'] = $this->resource->is_reagent;
                $data['material'] = $this->category?->inventory_type?->value === 'material';
                $data['positions'] = $this->inventory->map(fn ($stock): array => [
                    ...$stock->only('warehouse_id', 'qty_available', 'usable_quantity', 'blocked_quantity', 'loose_quantity', 'issue_block', 'loose_issue_block'),
                    'batches' => $stock->batches->map(fn ($lot) => $lot->only('id', 'batch_number', 'qty_remaining', 'issue_block', 'effective_expiry', 'release_state')
                        + ($lot->is_reference_material ? [
                            'is_reference_material' => true, 'material_released_on' => $lot->material_released_on?->toDateString(),
                            'certificate' => $read ? $lot->materialCertificate?->identity() : null,
                        ] : [])
                        + ['received_date' => $lot->received_date?->toDateString(), 'expiry_date' => $lot->expiry_date?->toDateString()]),
                ]);
            }
            $data['total_stock'] = $this->inventory->sum('qty_available');
        }

        return $data;
    }
}
