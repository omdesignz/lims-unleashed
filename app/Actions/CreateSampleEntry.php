<?php

namespace App\Actions;

use App\Models\CustomerRequest;
use App\Models\Proposal;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Support\SampleEntryCollectionFlowService;

class CreateSampleEntry
{
    public function __construct(
        private readonly PrepareSampleEntryPayload $preparePayload,
        private readonly SampleEntryCollectionFlowService $collectionFlow,
    ) {}

    /**
     * The caller holds the laboratory lock and has confirmed the operator's qualification.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $snapshot
     */
    public function execute(User $operator, array $payload, ?CustomerRequest $portalRequest = null, ?Proposal $proposal = null, ?array $snapshot = null, ?int $stockLot = null): VAPSampleEntry
    {
        $sample = VAPSampleEntry::query()->create([
            ...$this->preparePayload->execute($payload, $portalRequest, proposal: $proposal, approvedSnapshot: $snapshot),
            'inventory_batch_id' => $stockLot,
            'received_by_id' => $operator->id,
            'received_by_label' => $operator->name,
            'sample_year' => now()->year,
        ]);
        $this->collectionFlow->sync($sample->fresh());

        return $sample;
    }
}
