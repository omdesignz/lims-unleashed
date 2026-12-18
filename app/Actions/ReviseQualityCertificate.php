<?php

namespace App\Actions;

use App\Models\ISOActivityLog;
use App\Models\QualityCertificate;
use App\Models\QualityCertificateRevision;
use App\Models\Result;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviseQualityCertificate
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(int $labId, int $actorId, int $certificateId, array $data, ?int $sourceId = null): QualityCertificateRevision
    {
        return DB::transaction(function () use ($labId, $actorId, $certificateId, $data, $sourceId): QualityCertificateRevision {
            $actor = $this->access->operator($actorId, $labId, 'validate_quality_certificates');
            abort_unless($actor->can('view_quality_certificates'), 403);

            $collectionId = QualityCertificate::query()->whereKey($certificateId)->firstOrFail()->collection_id;
            $this->ownership->collectionProductsForLaboratory($labId)->lockForUpdate()->findOrFail($collectionId);
            $certificate = QualityCertificate::query()->where('collection_id', $collectionId)->lockForUpdate()->findOrFail($certificateId);
            $previous = $certificate->currentRevision()->lockForUpdate()->first();
            $certificate->setRelation('currentRevision', $previous);
            if (isset($data['expected_version']) && ! hash_equals($certificate->revisionKey(), $data['expected_version'])) {
                throw ValidationException::withMessages(['expected_version' => 'O boletim foi alterado. Volte a abrir a versão em vigor antes de confirmar.']);
            }

            $approval = $data['approval_data'] ?? $data;
            $reason = $data['change_reason'] ?? $data['restore_reason'];
            $type = $data['change_type'] ?? ($approval['change_category'] === 'REISSUE' ? 'REISSUED' : 'CORRECTED');
            $fields = $data['fields'] ?? [];
            $metadata = [
                'iso_section' => $approval['iso_section'],
                'risk_assessment' => $approval['risk_assessment'] ?? 'MEDIUM',
                'change_category' => $approval['change_category'] ?? $type,
                'approval_workflow' => 'DIRECT',
                'previous_revision_id' => $previous?->id,
            ];
            if ($sourceId !== null) {
                $source = $certificate->revisions()->lockForUpdate()->findOrFail($sourceId);
                $original = $source->snapshot_data['certificate'] ?? [];
                if ($source->is_current || (int) ($original['id'] ?? 0) !== $certificateId) {
                    throw ValidationException::withMessages(['restore_reason' => 'Só pode repor uma versão histórica deste boletim.']);
                }
                if (isset($source->compliance_metadata['evidence_version']) && ! $source->hasMatchingEvidence()) {
                    throw ValidationException::withMessages(['restore_reason' => 'Não foi possível confirmar a integridade da versão seleccionada.']);
                }
                $scope = $approval['restore_scope'] ?? 'FULL';
                $selected = $scope === 'SELECTIVE' ? $approval['selected_fields'] : ['obs', 'extra_data'];
                $fields = Arr::only($original, $selected);
                if (! $fields || ($scope === 'SELECTIVE' && count($fields) !== count($selected))) {
                    throw ValidationException::withMessages(['restore_reason' => 'A versão não contém os campos seleccionados.']);
                }
                $metadata += ['restored_from_revision' => $source->id, 'restore_scope' => $scope];
            }

            if ($previous?->change_type === 'WITHDRAWN' && $type !== 'REISSUED') {
                throw ValidationException::withMessages(['change_type' => 'Para voltar a publicar um boletim retirado, seleccione Reemissão.']);
            }
            if (in_array($type, ['WITHDRAWN', 'REISSUED'], true) && ! $certificate->validated_at) {
                throw ValidationException::withMessages(['change_type' => 'Apenas um boletim validado pode ser retirado ou reemitido.']);
            }

            $before = $certificate->only(['obs', 'extra_data']);
            $certificate->fill(Arr::only($fields, ['obs', 'extra_data']));
            $changed = array_keys($certificate->getDirty());
            if (! $changed && ! in_array($type, ['WITHDRAWN', 'REISSUED'], true)) {
                throw ValidationException::withMessages(['fields' => 'Os valores indicados são iguais aos da versão em vigor.']);
            }

            $failed = ['revision' => 'Não foi possível conservar o histórico. A revisão foi cancelada.'];
            if ($changed && ! $certificate->save()) {
                throw ValidationException::withMessages($failed);
            }

            $now = now();
            $number = (int) $certificate->revisions()->withTrashed()->max('revision_number') + 1;
            $snapshot = [
                'certificate' => $certificate->attributesToArray(),
                'before' => $before,
                'metadata' => [
                    'snapshot_at' => $now->toISOString(), 'created_by' => $actor->only('id', 'name'),
                    'lab_id' => $labId, 'system_version' => config('app.version'),
                ],
                'relations' => [
                    'collection_product' => $certificate->collection?->only('id', 'code', 'status', 'start_date', 'end_date'),
                    'customer' => $certificate->customer?->only('id', 'name', 'code'),
                    'product' => $certificate->product?->only('id', 'name', 'code'),
                    'warehouse' => $certificate->warehouse?->only('id', 'name', 'address'),
                    'results' => $certificate->results()->orderBy('results.id')->get()->map(fn (Result $result): array => $result->only(
                        'id', 'parameter_id', 'parameter_label', 'inserted_value', 'verified_value', 'approved_value', 'approved_by', 'approved_date'
                    ))->all(),
                ],
            ];

            $labels = array_map(fn (string $key): string => $key === 'obs' ? 'Observações' : 'Dados adicionais', $changed);
            $description = implode(', ', $labels) ?: ($type === 'WITHDRAWN' ? 'Retirada' : 'Reemissão');
            if ($previous && ! $previous->update(['is_current' => false, 'superseded_date' => $now])) {
                throw ValidationException::withMessages($failed);
            }

            $revision = $certificate->revisions()->create([
                'revision_number' => $number,
                'version' => QualityCertificateRevision::calculateVersion($number, $previous?->version),
                'change_reason' => $reason,
                'change_type' => $type,
                'change_description' => $description,
                'created_by_id' => $actor->id,
                'approved_by_id' => $actor->id,
                'is_current' => true,
                'effective_date' => $now,
                'snapshot_data' => $snapshot,
                'compliance_metadata' => ['evidence_version' => 1] + $metadata,
                'revisable_type' => $certificate->getMorphClass(),
                'revisable_id' => $certificateId,
            ]);
            if (! $revision->exists) {
                throw ValidationException::withMessages($failed);
            }

            $properties = [
                'lab_id' => $labId, 'certificate_id' => $certificateId, 'user_id' => $actor->id,
                'timestamp' => $now->toISOString(), 'revision_number' => $number, 'version' => $revision->version,
                'change_reason' => $reason, 'change_type' => $type, 'changed_fields' => $changed,
                'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
                ...$metadata,
            ];
            $expected = [
                'log_name' => QualityCertificateRevision::LOG, 'event' => 'revised', 'description' => 'Revisão do boletim',
                'subject_type' => $revision->getMorphClass(), 'subject_id' => $revision->id,
                'causer_type' => $actor->getMorphClass(), 'causer_id' => $actor->id, 'properties' => $properties,
            ];
            $audit = activity(QualityCertificateRevision::LOG)->performedOn($revision)->causedBy($actor)
                ->event('revised')->withProperties($properties)->log($expected['description']);
            if (! ISOActivityLog::matchesRecord($audit, $expected) || ! $revision->update(['activity_log_ids' => [$audit->id]])) {
                throw ValidationException::withMessages($failed);
            }

            if (! $revision->refresh()->hasMatchingEvidence()) {
                throw ValidationException::withMessages($failed);
            }

            return $revision;
        });
    }
}
