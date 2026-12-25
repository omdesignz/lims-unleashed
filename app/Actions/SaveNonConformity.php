<?php

namespace App\Actions;

use App\Http\Requests\SaveNonConformityRequest;
use App\Models\InternalAudit;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use App\Services\ComplaintConnections;
use App\Services\EquipmentLinks;
use App\Services\EquipmentServiceHistory;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\ObjectiveConnections;
use App\Services\QualityControlDeviations;
use App\Services\SupplierConnections;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveNonConformity
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly NonConformityEvidence $evidence,
        private readonly QualityControlDeviations $quality,
        private readonly RecordAuditFollowUp $auditFollowUp,
        private readonly RecordRiskTreatment $risks,
        private readonly RecordObjectiveProgress $objectives,
        private readonly ComplaintConnections $complaints,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(int $userId, int $labId, array $data, ?int $recordId = null): VAPNonConformity
    {
        return DB::transaction(function () use ($userId, $labId, $data, $recordId): VAPNonConformity {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $permission = ($recordId ? 'edit' : 'add').'_occurrences';
            $operator = $this->access->operator($userId, $labId, $permission);
            abort_unless($operator->can('view_occurrences'), 403);
            $record = $recordId
                ? VAPNonConformity::where('lab_id', $labId)->lockForUpdate()->findOrFail($recordId)
                : new VAPNonConformity;
            $validated = Validator::make($data, SaveNonConformityRequest::authoringRules($labId, $recordId, $record->status))->validate();
            if ($recordId && ($record->tracksActions() || isset($validated['workflow_revision']))
                && $record->workflow_revision !== (int) ($validated['workflow_revision'] ?? 0)) {
                throw ValidationException::withMessages(['workflow_revision' => 'O dossier mudou. Consulte a versão actual antes de aplicar as suas alterações.']);
            }
            $before = $record->only($record->getFillable());
            $wasResolved = $record->status === 'resolved';
            $record->fill(Arr::except($validated, ['actions', 'attachment_files', 'workflow_revision', 'source']));
            if ($record->assigned_to_id && $record->isDirty(['assigned_to_id', 'assigned_to'])) {
                $owner = $this->ownership->eligibleUsers($labId)->whereKey($record->assigned_to_id)->lockForUpdate()->first(['id', 'name']);
                if (! $owner && $record->isDirty('assigned_to_id')) {
                    throw ValidationException::withMessages(['assigned_to_id' => 'Escolha um membro activo deste laboratório.']);
                }
                $record->assigned_to = $owner?->name ?? $record->getOriginal('assigned_to');
            }
            $triaged = $record->isDirty(['assigned_to_id', 'assigned_to', 'due_date']);
            $coreChanged = count(Arr::except($record->getDirty(), ['comments'])) > 0;
            $changed = $record->isDirty();
            if ($record->exists && $record->tracksActions() && $wasResolved && ($coreChanged || isset($validated['actions']) || ! empty($validated['attachment_files']))) {
                throw ValidationException::withMessages(['status' => 'Reabra o dossier para alterar o trabalho já resolvido.']);
            }
            $finding = null;
            $fromSupplier = in_array($validated['source']['kind'] ?? null, SupplierConnections::SOURCES, true);
            $fromTrace = ($validated['source']['kind'] ?? null) === 'calibration_trace';
            $fromEnvironment = ($validated['source']['kind'] ?? null) === 'environmental_condition';
            $fromProficiency = ($validated['source']['kind'] ?? null) === 'proficiency_test';
            $fromEquipment = ($validated['source']['kind'] ?? null) === 'equipment';
            $fromComplaint = ($validated['source']['kind'] ?? null) === 'complaint';
            $fromObjective = ($validated['source']['kind'] ?? null) === 'quality_objective';
            $fromRisk = ($validated['source']['kind'] ?? null) === 'risk';
            if (! $record->exists) {
                $record->plan_started_at = now();
                $record->lab_id = $labId;
                $record->reported_by_id = $userId;
                if (($validated['source']['kind'] ?? null) === 'audit_check') {
                    $finding = $this->auditFollowUp->reserve($labId, $operator, $validated['source']);
                } elseif (isset($validated['source']) && ! $fromSupplier && ! $fromTrace && ! $fromEnvironment && ! $fromProficiency && ! $fromEquipment && ! $fromRisk && ! $fromObjective && ! $fromComplaint) {
                    $this->quality->attach($record, $operator, $validated['source']);
                }
            }
            if (! $record->exists || $record->isDirty()) {
                abort_unless($record->save(), 409, 'Não foi possível guardar a não conformidade.');
            }

            if ($finding) {
                $this->auditFollowUp->attach($finding, $operator, $record);
            }

            if ($fromSupplier) {
                app(SupplierConnections::class)->attach($operator, $record, $validated['source']);
            }
            if ($fromTrace) {
                app(HandleCalibrationTraceIssue::class)->attachCase($operator, $record, $validated['source']);
            }
            if ($fromEnvironment) {
                app(HandleEnvironmentalDeviation::class)->attachCase($operator, $record, $validated['source']);
            }
            if ($fromProficiency) {
                app(HandleProficiencyFinding::class)->attachCase($operator, $record, $validated['source']);
            }
            if ($fromEquipment) {
                app(EquipmentLinks::class)->attachCase($operator, $record, $validated['source'], app(EquipmentServiceHistory::class));
            }
            if ($fromComplaint) {
                $this->complaints->attachCase($operator, $record, $validated['source']);
            }
            if ($fromObjective) {
                $this->objectives->attachCase($operator, $record, $validated['source']);
            }
            if ($fromRisk) {
                $this->risks->attachCase($operator, $record, $validated['source']);
            }

            if (array_key_exists('actions', $validated)) {
                $existing = $record->actions()->where('lab_id', $labId)->lockForUpdate()->get()->keyBy('id');
                $retainedIds = [];
                foreach ($validated['actions'] ?? [] as $actionData) {
                    $action = isset($actionData['id']) ? $existing->get($actionData['id']) : new VAPNonConformityAction;
                    abort_unless($action, 404);
                    $action->fill(Arr::only($actionData, ['correction', 'corrective_action', 'due_at']));
                    if ($action->exists && ($action->effectiveness_criterion || $action->implemented_at) && $action->isDirty()) {
                        throw ValidationException::withMessages(['actions' => 'Altere a acção no plano de trabalho do dossier.']);
                    }
                    if (! $action->exists) {
                        $action->lab_id = $labId;
                        $action->nc_id = $record->id;
                    }
                    if (! $action->exists || $action->isDirty()) {
                        $coreChanged = true;
                        abort_unless($action->save(), 409, 'Não foi possível guardar a acção correctiva.');
                    }
                    $retainedIds[] = $action->id;
                }
                foreach ($existing->except($retainedIds) as $removed) {
                    if ($removed->effectiveness_criterion || $removed->implemented_at) {
                        throw ValidationException::withMessages(['actions' => 'Use o plano para justificar a retirada desta acção.']);
                    }
                    $coreChanged = true;
                    if (ComplaintConnections::usesAction($labId, $removed->id)) {
                        throw ValidationException::withMessages(['actions' => 'Retire primeiro a ligação à reclamação.']);
                    }
                    if (ObjectiveConnections::usesAction($labId, $removed->id)) {
                        throw ValidationException::withMessages(['actions' => 'Retire primeiro a ligação ao objectivo da qualidade.']);
                    }
                    abort_unless($removed->delete(), 409, 'Não foi possível arquivar a acção correctiva.');
                }
            }
            $this->evidence->add($record, $validated['attachment_files'] ?? []);
            $coreChanged = $coreChanged || filled($validated['attachment_files'] ?? []);
            if ($recordId && ($changed || $coreChanged)) {
                $record->workflow_revision++;
                $history = $record->workflow_history ?? [];
                $event = match (true) {
                    $wasResolved && $coreChanged => 'verification_invalidated',
                    $triaged => 'triage',
                    default => 'edited',
                };
                $history[] = ['action' => $event,
                    'revision' => $record->workflow_revision, 'actor_id' => $userId, 'actor_name' => $operator->name,
                    'at' => now()->toIso8601String(), 'from' => $before['status'], 'to' => $record->status,
                    'evidence' => match ($event) {
                        'verification_invalidated' => 'Dossier alterado. Exige nova verificação.',
                        'triage' => ($record->assigned_to ?: 'Sem responsável').' · '.($record->due_date ? 'Prazo '.$record->due_date->format('d/m/Y H:i') : 'Sem prazo')
                            .' · Severidade '.(['low' => 'baixa', 'medium' => 'média', 'high' => 'alta', 'critical' => 'crítica'][$record->severity] ?? $record->severity),
                        default => 'Observações ou dados actualizados.',
                    },
                    'before' => $before, 'after' => $record->only($record->getFillable())];
                $record->workflow_history = $history;
                if ($wasResolved && $coreChanged) {
                    $record->verified_at = null;
                    $record->verification_evidence = null;
                    $record->was_effective = null;
                    $record->effective_at = null;
                }
                abort_unless($record->save(), 409, 'Não foi possível guardar o histórico.');
            }
            $current = $this->access->operator($userId, $labId, $permission);
            if ($fromSupplier) {
                SupplierConnections::authorizeSource($current, $validated['source']['kind']);
            }
            if ($fromComplaint) {
                abort_unless($current->can('edit_occurrences') && $current->can('view_occurrences'), 403);
            }
            if ($fromObjective) {
                abort_unless($current->can(QualityObjective::MANAGE) && $current->can('view_occurrences'), 403);
            }
            if ($fromRisk) {
                abort_unless($current->can(QualityRisk::MANAGE) && $current->can('view_occurrences'), 403);
            }
            if ($finding) {
                abort_unless($current->can(InternalAudit::MANAGE) && $current->can('view_occurrences'), 403);
            }

            if ($record->qualification_supplier_id && (! $recordId || ($before['severity'] ?? null) !== $record->severity
                || (! empty($before['verified_at']) && ! $record->verified_at))) {
                app(SupplierAssessmentNotifier::class)->notifyDeviation($record, $operator);
            }

            return $record;
        }, 3);
    }
}
