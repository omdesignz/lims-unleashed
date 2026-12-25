<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PortalServiceInvitation;
use App\Models\Quote;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class PortalServiceDestinations
{
    public function __construct(private readonly PortalDocumentAccess $documents) {}

    /** @return Collection<int, VAPLab> */
    public function availableTo(Warehouse $warehouse): Collection
    {
        $laboratoryIds = collect($this->relationships($warehouse))
            ->flatMap(fn (Builder $query) => $query->pluck('lab_id'))->unique();

        return VAPLab::query()->whereIn('id', $laboratoryIds)->orderBy('name')->get(['id', 'name', 'email', 'contact', 'extension']);
    }

    /** Called inside the submission transaction after locking the current site/customer. */
    public function resolve(Warehouse $warehouse, int $laboratoryId): VAPLab
    {
        $laboratory = VAPLab::query()->lockForUpdate()->find($laboratoryId);
        if ($laboratory) {
            foreach ($this->relationships($warehouse) as $query) {
                if ($query->where('lab_id', $laboratory->id)->lockForUpdate()->first()) {
                    return $laboratory;
                }
            }
        }

        throw ValidationException::withMessages([
            'destination_lab_id' => 'Seleccione um laboratório com histórico nesta conta ou utilize um convite válido.',
        ]);
    }

    /** @return list<Builder> */
    private function relationships(Warehouse $warehouse): array
    {
        return [
            VAPSampleEntry::query()->customerOrigin()->where('warehouse_id', $warehouse->id)->where('customer_id', $warehouse->customer_id),
            $this->documents->query(Invoice::class, $warehouse),
            $this->documents->query(Quote::class, $warehouse),
            PortalServiceInvitation::query()->where('warehouse_id', $warehouse->id)->where('customer_id', $warehouse->customer_id)
                ->whereNotNull('consumed_at')->whereNotNull('customer_request_id')->whereNull('revoked_at'),
        ];
    }
}
