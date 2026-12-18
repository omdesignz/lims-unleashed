<?php

namespace App\Actions;

use App\Http\Requests\RegularizeMissingAnalyticalScopeRequest;
use App\Models\Analysis;
use App\Models\CollectionProduct;
use App\Models\LabCode;
use App\Models\QualityCertificate;
use App\Models\Result;
use App\Models\Sample;
use App\Models\VAPSampleEntry;
use App\Services\IssuedAnalyticalScope;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\PersonnelQualificationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

class RegularizeMissingAnalyticalScope
{
    public function __construct(
        private readonly PrepareSampleEntryPayload $payload,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly PersonnelQualificationGate $qualifications,
        private readonly IssuedAnalyticalScope $issuedScope,
    ) {}

    /** @return array{scope: array<string,mixed>, fingerprint: string} */
    public function preview(int $labId, Analysis $analysis): array
    {
        $product = $this->ownership->collectionProductsForLaboratory($labId)->with('sampleEntry')->findOrFail($analysis->sample->collection->collection_id);
        $entry = $product->sampleEntry;
        $codes = LabCode::query()->where('collection_id', $product->id)->pluck('id');
        $roots = Analysis::query()->whereIn('cl_id', $codes)->orderBy('id')->get();
        $samples = Sample::withTrashed()->whereIn('cl_id', $codes)->pluck('id');
        $info = $entry->client_submitted_info ?? [];
        $profileIds = $roots->pluck('profile_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        if (($info['required_parameters'] ?? null) !== null || $roots->isEmpty()
            || $samples->count() !== $roots->count()
            || $roots->pluck('sample_id')->sort()->values()->all() !== $samples->sort()->values()->all()
            || (isset($info['product_id']) && (int) $info['product_id'] !== (int) $product->product_id)
            || $roots->contains(fn (Analysis $root): bool => $root->init_date || $root->end_date || $root->status
                || (int) $root->department_id !== (int) $entry->department_id
                || (int) $root->product_id !== (int) $product->product_id)
            || Result::withTrashed()->where(fn ($query) => $query->whereIn('sample_id', $samples)->orWhereIn('code_id', $codes)->orWhere('collection_id', $product->id))->exists()
            || QualityCertificate::withTrashed()->where('collection_id', $product->id)->whereNotNull('validated_at')->exists()) {
            throw ValidationException::withMessages(['scope' => 'Este registo exige investigação técnica: já contém âmbito, trabalho iniciado ou evidência emitida.']);
        }
        $requested = collect($info['requested_profile_ids'] ?? [])->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $resolvedBefore = collect($info['resolved_profile_ids'] ?? [])->map(fn ($id): int => (int) $id)->sort()->values()->all();
        if (($requested !== [] && $requested !== $profileIds) || ($resolvedBefore !== [] && $resolvedBefore !== $profileIds)) {
            throw ValidationException::withMessages(['scope' => 'Os perfis ligados já não correspondem ao pedido original.']);
        }
        $scope = $this->payload->proposedScopeForLegacyReview(array_replace($info, [
            'product_id' => $product->product_id, 'requested_profile_ids' => $profileIds,
        ]), $entry->department_id);
        $resolved = collect($scope['resolved_profile_ids'] ?? [])->map(fn ($id): int => (int) $id)->sort()->values()->all();
        if ($resolved !== $profileIds || empty($scope['required_parameters'])) {
            throw ValidationException::withMessages(['scope' => 'O catálogo actual não permite propor o âmbito completo desta amostra.']);
        }
        $proposedEntry = clone $entry;
        $proposedEntry->client_submitted_info = array_replace($info, $scope);
        $product->setRelation('sampleEntry', $proposedEntry);
        foreach ($roots as $root) {
            $this->issuedScope->parametersFor($root, $product);
        }

        return ['scope' => $scope, 'fingerprint' => hash('sha256', json_encode([
            'entry' => $entry->getRawOriginal(), 'roots' => $roots->map->getRawOriginal()->all(), 'scope' => $scope,
        ], JSON_THROW_ON_ERROR))];
    }

    /** @param array{source_reference: string, reason: string, confirmation: mixed, fingerprint: string} $data */
    public function execute(int $labId, int $userId, int $analysisId, array $data): void
    {
        $data = Validator::make($data, (new RegularizeMissingAnalyticalScopeRequest)->rules())->validate();
        DB::transaction(function () use ($labId, $userId, $analysisId, $data): void {
            $operator = $this->access->operator($userId, $labId, 'approve_results');
            abort_unless($operator->can('edit_analysis'), 403);
            $analysis = $this->ownership->analysesForLaboratory($labId)->lockForUpdate()->findOrFail($analysisId);
            $this->qualifications->ensure($operator, 'approve_results', $analysis->department_id, $labId);
            $sample = Sample::query()->lockForUpdate()->findOrFail($analysis->sample_id);
            $code = LabCode::query()->lockForUpdate()->findOrFail($sample->cl_id);
            $product = CollectionProduct::query()->lockForUpdate()->findOrFail($code->collection_id);
            $entry = VAPSampleEntry::query()->where('lab_id', $labId)->where('collection_product_id', $product->id)->lockForUpdate()->firstOrFail();
            $proposal = $this->preview($labId, $analysis);
            if (! hash_equals($proposal['fingerprint'], $data['fingerprint'])) {
                throw ValidationException::withMessages(['scope' => 'O registo ou o catálogo mudou. Reabra a revisão antes de confirmar.']);
            }
            $before = $entry->client_submitted_info ?? [];
            $after = array_replace($before, $proposal['scope']);
            // This exceptional, audited repair leaves normal accession identity protection intact.
            $updated = VAPSampleEntry::query()->whereKey($entry->id)->update(['client_submitted_info' => json_encode($after, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new LogicException('Analytical scope regularization was not persisted.');
            }
            $audit = activity('analytical_scope_regularization')->causedBy($operator)->performedOn($entry)
                ->withProperties(['old' => $before, 'new' => $after, 'source_reference' => $data['source_reference'],
                    'change_reason' => $data['reason'], 'user_id' => $operator->id, 'timestamp' => now()->toIso8601String(),
                    'lab_id' => $labId, 'analysis_id' => $analysisId, 'review_fingerprint' => $data['fingerprint']])
                ->log('Regularização confirmada de âmbito analítico ausente antes do início dos ensaios.');
            if (! $audit?->exists) {
                throw new LogicException('Analytical scope regularization audit was not persisted.');
            }
        });
    }
}
