<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProposalResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'proposal_no' => $this->proposal_no,
            'user' => $this->whenLoaded('user', fn (): string => $this->user->name),
            'customer_id' => $this->whenLoaded('customer', fn (): array => $this->customer->only(['id', 'name'])),
            'customer' => $this->whenLoaded('customer', fn (): ?string => $this->customer->name),
            'warehouse_id' => $this->whenLoaded('warehouse', fn (): array => $this->warehouse->only(['id', 'address', 'name'])),
            'warehouse' => $this->whenLoaded('warehouse', fn (): ?string => $this->warehouse->address ?: $this->warehouse->name),
            'discount_category' => $this->whenLoaded('discount_category', fn (): ?string => $this->discount_category->name),
            'template' => $this->whenLoaded('template', fn (): string => $this->template->name),
            'template_id' => $this->template_id,
            'service_location' => $this->service_location,
            'details' => $this->details,
            'status' => $this->resource->getRawOriginal('status'),
            'can_archive' => ! $this->resource->trashed()
                && in_array($this->resource->getRawOriginal('status'), ['PENDING', 'REJECTED'], true),
            'expiry_date' => $this->expiry_date,
            'is_original' => $this->is_original,
            'qr' => $this->whenLoaded('items', fn (): string => $this->qr),
            'discount_type' => $this->discount_type,
            'has_document' => filled($this->file_path),
            'sub_total' => $this->sub_total,
            'total' => $this->total,
            'use_matrix_price' => $this->use_matrix_price,
            'withholding_tax_amount' => $this->withholding_tax_amount,
            'withholding_tax_percentage' => $this->withholding_tax_percentage,
            'global_discount_amount' => $this->global_discount_amount,
            'global_discount_percentage' => $this->global_discount_percentage,
            'withhold_tax' => $this->withhold_tax,
            'converted_to_invoice' => $this->converted_to_invoice,
            'items' => VAPProposalItemResource::collection($this->whenLoaded('items')),
            'user_id' => $this->user_id,
            'tolerance_days' => $this->tolerance_days,
            'obs' => $this->obs,
            'revision_count' => $this->revision_count,
            'last_revision_at' => $this->last_revision_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->deleted_at,
            'deleted' => $this->resource->trashed(),
            'links' => [
                'edit_path' => route('proposals.edit', $this->id),
                'show_path' => route('proposals.show', $this->id),
                'delete_path' => route('proposals.destroy', [
                    'recordIds' => [$this->id],
                ]),
                'restore_path' => route('proposals.restore', [
                    'recordIds' => [$this->id],
                ]),
                'pdf_path' => route('proposals.getPDF', ['id' => $this->id]),
            ],
        ];
    }
}
