<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $canContact = $this->resource->relationLoaded('warehouse') && $this->warehouse?->email_verified_at !== null
            && (int) $this->warehouse->customer_id === (int) $this->customer_id
            && $this->lab_id !== null && ! $this->trashed()
            && (! $this->resource->relationLoaded('lab') || $this->lab !== null)
            && (! $this->resource->relationLoaded('customer') || $this->customer !== null);

        $complaint = $canContact && $this->resource->isComplaint() && $this->resource->relationLoaded('complaint') ? $this->complaint : null;
        if ($complaint && ($complaint->lab_id !== $this->lab_id || $complaint->warehouse_id !== $this->warehouse_id || $complaint->customer_id !== $this->customer_id)) {
            $complaint = null;
        }

        return [
            'id' => $this->id,
            'lab_name' => $this->whenLoaded('lab', fn (): ?string => $this->lab?->name),
            'reference' => $this->reference,
            'title' => $this->title,
            'request_type' => $this->request_type,
            'status' => $this->portal_status,
            'intake' => $this->resource->intakeProgress(),
            'complaint' => $complaint ? [
                'reference' => $complaint->reference(), 'status' => $complaint->status, 'feedback' => $complaint->feedback,
                'awaiting_customer' => $complaint->awaiting_customer_since !== null, 'response_due_on' => $complaint->response_due_on?->toDateString(),
                'follow_up_on' => $complaint->follow_up_on?->toDateString(),
                ...(! $request->routeIs('portal.*') && $request->user('web')?->can('view_occurrences') ? ['url' => route('complaints.show', $complaint)] : []),
            ] : null,
            'unread_messages' => $this->whenHas('unread_messages', fn (): int => $canContact ? (int) $this->unread_messages : 0),
            'last_message_at' => $this->when($canContact, fn () => $this->whenHas('last_message_at')),
            'can_contact' => $canContact,
            'priority' => $this->priority,
            'preferred_date' => $this->preferred_date?->format('Y-m-d'),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'response_time' => $this->resolved_at && $this->submitted_at
                ? $this->submitted_at->diffInHours($this->resolved_at)
                : null,
            'category_id' => $this->category_id,
            'category' => CustomerRequestCategoryResource::make($this->whenLoaded('category'))?->name ?? null,
            'customer_id' => $this->customer_id,
            'customer' => CustomerResource::make($this->whenLoaded('customer'))?->name ?? null,
            'warehouse_id' => $this->warehouse_id,
            'warehouse' => $this->whenLoaded('warehouse', fn (): ?string => $this->warehouse->name ?: $this->warehouse->address),
            'contact' => $this->contact,
            'email' => $this->email,
            'description' => $this->description,
            'extra_data' => $request->routeIs('portal.*') || $this->resource->isComplaint() || $this->resource->requiresIntakeReview()
                ? $this->resource->serviceDetails() : $this->extra_data,
            'created_at' => $this->created_at?->toIso8601String(),
            'deleted' => $this->deleted_at ? true : false,
            'action_capabilities' => $this->when(! $request->routeIs('portal.*') && $this->resource->isComplaint(), [
                'edit' => false, 'delete' => false, 'select' => false,
            ]),
            'links' => $this->when(! $request->routeIs('portal.*'), fn (): array => $this->resource->isComplaint() ? [] : [
                'edit_path' => route('customerrequests.edit', $this->id),
                'delete_path' => route('customerrequests.destroy', [
                    'recordIds' => [$this->id],
                ]),
                'restore_path' => route('customerrequests.restore', [
                    'recordIds' => [$this->id],
                ]),
            ]),
        ];
    }
}
