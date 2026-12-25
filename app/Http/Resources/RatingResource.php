<?php

namespace App\Http\Resources;

use App\Services\SatisfactionRegister;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RatingResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference(), 'subject' => SatisfactionRegister::subject($this->resource),
            'average' => $this->average(), 'minimum' => $this->lowest_score, 'low' => $this->isLow(), 'reply_requested' => $this->reply_requested,
            'low_criteria' => $this->isLow() ? collect($this->breakdown())->where('score', '<=', 2)->sortBy('score')->take(3)
                ->map(fn (array $item): string => $item['name'].' · '.$item['score'].'/5')->values()->all() : [],
            'recipient' => $this->channel === 'portal' ? $this->invitation?->recipientName() : null,
            'status' => $this->follow_up_status, 'owner' => $this->owner?->name, 'due_on' => $this->due_on?->toDateString(),
            'id' => $this->id, 'rateable_type' => $this->rateable_type, 'rateable_id' => $this->rateable_id,
            'channel' => $this->channel, 'criteria' => $this->criteria, 'review' => $this->review, 'created_at' => $this->created_at,
        ];
    }
}
