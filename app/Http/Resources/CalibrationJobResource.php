<?php

namespace App\Http\Resources;

use App\Models\CalibrationJob;
use App\Services\CalibrationTraceability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A job as lists and boards show it. @mixin CalibrationJob */
class CalibrationJobResource extends JsonResource
{
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $instrument = $this->instrument_snapshot ?? $this->instrument?->snapshot() ?? [];
        $certificate = $this->resource->relationLoaded('currentCertificate') ? $this->currentCertificate : null;
        $key = 'calibration.held.'.$this->lab_id;
        if ($certificate && ! $request->attributes->has($key)) {
            $request->attributes->set($key, array_fill_keys(CalibrationTraceability::heldCertificates($this->lab_id), true));
        }

        return [
            'id' => $this->id, 'number' => $this->number, 'status' => $this->status,
            'instrument' => $instrument['name'] ?? null, 'instrument_id' => $this->calibration_instrument_id,
            'instrument_code' => $instrument['code'] ?? null,
            'serial_number' => $instrument['serial_number'] ?? null, 'customer_tag' => $instrument['customer_tag'] ?? null,
            'customer' => $this->customer?->name, 'technician' => $this->technician?->name,
            'customer_reference' => $this->customer_reference, 'site' => $this->site,
            'received_at' => $this->received_at?->toDateString(), 'due_at' => $this->due_at?->toDateString(),
            'calibrated_at' => $this->calibrated_at?->toDateString(), 'is_overdue' => $this->isOverdue(),
            'amending' => filled($this->amendment_reason),
            'conformity' => $certificate?->payload['conformity'] ?? null,
            'certificate' => $certificate ? [
                'id' => $certificate->id, 'number' => $certificate->number, 'issued_at' => $certificate->issued_at->toDateString(),
                'held' => isset($request->attributes->get($key)[$certificate->id]),
            ] : null,
        ];
    }
}
