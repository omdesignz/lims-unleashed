<?php

namespace App\Http\Resources;

use App\Models\AgentRequest;
use App\Models\ISOActivityLog;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SystemActivityDetailResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...$this->resource->attributesToArray(),
            'causer' => $this->identity($this->resource->causer),
            'agent' => AgentRequest::agentsBehind([$this->resource->id])->first(),
            'subject' => $this->identity($this->resource->subject),
            'is_retained' => in_array($this->log_name, ISOActivityLog::RETAINED_LOGS, true),
        ];
    }

    /** @return array<string,mixed>|null */
    private function identity(?Model $model): ?array
    {
        if ($model instanceof User) {
            return $model->only(['id', 'name']);
        }

        if ($model instanceof MethodValidation || $model instanceof MethodValidationStudy) {
            return $model->only(['id', 'title']);
        }

        return $model?->toArray();
    }
}
