<?php

namespace App\Services;

use App\Models\Analysis;
use App\Models\LabCode;
use App\Models\QualityCertificate;
use App\Models\Result;
use App\Models\Sample;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class IssuedScopeCompleteness
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly IssuedAnalyticalScope $issuedScope,
    ) {}

    public function forCertificate(int $labId, QualityCertificate $certificate, bool $lock = false): bool
    {
        return $this->forProductCode($labId, (int) $certificate->collection_id, (int) $certificate->cl_id, $lock, certificate: $certificate);
    }

    public function forSampleEntry(int $labId, VAPSampleEntry $entry, bool $lock = false): bool
    {
        if ((int) $entry->lab_id !== $labId || ! $entry->collection_product_id) {
            return false;
        }
        $codes = LabCode::query()->where('collection_id', $entry->collection_product_id)
            ->whereIn('id', Analysis::query()->select('cl_id'))->orderBy('id')->pluck('id');
        if ($codes->count() !== 1) {
            return false;
        }

        return $this->forProductCode($labId, (int) $entry->collection_product_id, (int) $codes->sole(), $lock, (int) $entry->id);
    }

    /**
     * Validate the issued identities, not merely the rows that happen to remain.
     * The operator's laboratory lock serializes release with result mutations.
     */
    private function forProductCode(int $labId, int $productId, int $codeId, bool $lock = false, ?int $entryId = null, ?QualityCertificate $certificate = null): bool
    {
        $product = $this->ownership->collectionProductsForLaboratory($labId)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($productId);
        if (! $product) {
            return false;
        }
        $entry = VAPSampleEntry::query()->where('lab_id', $labId)->where('collection_product_id', $product->id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        $product->setRelation('sampleEntry', $entry);
        $code = LabCode::query()->where('collection_id', $product->id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($codeId);
        if (! $entry || ! $code || ($entryId !== null && (int) $entry->id !== $entryId)) {
            return false;
        }
        if ($code->codeable_type !== (new Analysis)->getMorphClass()
            || (int) $product->customer_id !== (int) $entry->customer_id
            || (int) $product->warehouse_id !== (int) $entry->warehouse_id
            || (int) $product->product_id !== (int) data_get($entry->client_submitted_info, 'product_id')) {
            return false;
        }
        if ($certificate && ((int) $certificate->customer_id !== (int) $product->customer_id
            || (int) $certificate->warehouse_id !== (int) $product->warehouse_id
            || (int) $certificate->product_id !== (int) $product->product_id)) {
            return false;
        }
        $samples = Sample::query()->where('cl_id', $code->id)->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get();
        $analyses = Analysis::query()->where('cl_id', $code->id)->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get();
        $results = Result::query()->whereIn('sample_id', $samples->modelKeys())->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get();
        $expectedProfiles = collect(data_get($entry->client_submitted_info, 'required_parameters', []))
            ->flatMap(fn (mixed $parameter): array => is_array($parameter) && is_array($parameter['profile_ids'] ?? null) ? $parameter['profile_ids'] : [])
            ->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        $actualProfiles = $analyses->pluck('profile_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        if (! $analyses->contains('id', $code->codeable_id) || $samples->isEmpty() || $samples->count() !== $analyses->count() || $expectedProfiles !== $actualProfiles
            || $analyses->pluck('sample_id')->unique()->count() !== $samples->count()
            || $analyses->pluck('sample_id')->diff($samples->modelKeys())->isNotEmpty()) {
            return false;
        }
        foreach ($analyses as $analysis) {
            $issuedProfiles = collect(data_get($entry->client_submitted_info, 'resolved_profiles', []))
                ->filter(fn (mixed $profile): bool => is_array($profile) && (int) ($profile['id'] ?? 0) === (int) $analysis->profile_id);
            if ($issuedProfiles->count() !== 1
                || (int) $analysis->product_id !== (int) $product->product_id
                || (int) $analysis->department_id !== (int) data_get($issuedProfiles->first(), 'department_id')) {
                return false;
            }
            if (! $analysis->status || blank($analysis->end_date)) {
                return false;
            }
            try {
                $expected = $this->issuedScope->parametersFor($analysis, $product)->pluck('id')->sort()->values()->all();
            } catch (ValidationException) {
                return false;
            }
            $actual = $results->where('sample_id', $analysis->sample_id);
            if ($expected !== $actual->pluck('parameter_id')->sort()->values()->all()
                || $actual->contains(fn (Result $result): bool => (int) $result->profile_id !== (int) $analysis->profile_id
                    || (int) $result->code_id !== (int) $code->id
                    || (int) $result->collection_id !== (int) $product->id
                    || (int) $result->product_id !== (int) $product->product_id
                    || (int) $result->resultable_id !== (int) $analysis->id
                    || $result->resultable_type !== $analysis->getMorphClass()
                    || blank($result->approved_date) || blank($result->verified_date) || blank($result->inserted_date))) {
                return false;
            }
        }

        return true;
    }
}
