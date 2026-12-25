<?php

namespace App\Observers;

use App\Models\Analysis;
use App\Models\CollectionProduct;
use App\Models\CounterAnalysis;
use App\Models\LabCode;
use App\Models\Result;
use App\Models\Sample;
use App\Models\VAPSampleEntry;

class InternalQualityControlObserver
{
    public function created(Analysis|CollectionProduct|CounterAnalysis|LabCode|Result|Sample $record): void
    {
        if (! $record instanceof CollectionProduct) {
            $this->flagRelease($record);
        }
    }

    public function updated(Analysis|CollectionProduct|CounterAnalysis|LabCode|Result|Sample $record): void
    {
        if ($record instanceof Sample && ! $record->wasChanged(['cl_id', 'deleted_at'])) {
            return;
        }
        if ($record instanceof CollectionProduct && ! $record->wasChanged(['customer_id', 'warehouse_id', 'product_id', 'deleted_at'])) {
            return;
        }
        if ($record instanceof LabCode && ! $record->wasChanged(['collection_id', 'codeable_id', 'codeable_type', 'code', 'deleted_at'])) {
            return;
        }

        $this->flagRelease($record);
    }

    public function deleted(Analysis|CollectionProduct|CounterAnalysis|LabCode|Result|Sample $record): void
    {
        $this->flagRelease($record);
    }

    /**
     * Mark the previously signed release for review without rewriting its evidence.
     * The conditional write never replaces a newer decision or changes the entry's other fields.
     */
    private function flagRelease(Analysis|CollectionProduct|CounterAnalysis|LabCode|Result|Sample $record): void
    {
        $ids = static fn (string $field): array => array_values(array_unique(array_filter([
            $record->getRawOriginal($field), $record->getAttribute($field),
        ])));

        if ($record instanceof CollectionProduct) {
            $products = [$record->getKey()];
        } elseif ($record instanceof LabCode) {
            $products = $ids('collection_id');
        } else {
            // Results belong to the sample's lab code. The legacy result.collection_id can be stale.
            $codes = LabCode::withTrashed()->select('collection_id');
            if ($record instanceof Result || $record instanceof CounterAnalysis) {
                $samples = $record instanceof CounterAnalysis && $ids('result_id')
                    ? Result::withTrashed()->whereKey($ids('result_id'))->select('sample_id')
                    : $ids('sample_id');
                $products = $codes->whereIn('id', Sample::withTrashed()->whereIn('id', $samples)->select('cl_id'));
            } else {
                $products = $codes->whereKey($ids('cl_id'));
            }
        }

        VAPSampleEntry::query()
            ->whereIn('collection_product_id', $products)
            ->whereNull('qc_recheck_required_at')
            ->internalRawMaterialQualityControl()
            ->where('client_submitted_info->qc_release->decision', 'released')
            ->toBase()->update(['qc_recheck_required_at' => now()]);
    }
}
