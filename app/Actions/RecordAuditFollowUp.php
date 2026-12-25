<?php

namespace App\Actions;

use App\Http\Requests\AuditFollowUpRequest;
use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\AuditFindings;
use App\Services\CompetenceSources;
use App\Services\DocumentQualityLinks;
use App\Services\EquipmentLinks;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Support\AuditFindingStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordAuditFollowUp
{
    private const EVENTS = [
        'plan' => 'Planeou o seguimento',
        'note' => 'Registou uma evidência de seguimento',
        'link' => 'Ligou uma não conformidade',
        'unlink' => 'Retirou a ligação à não conformidade',
        'complete' => 'Concluiu o seguimento',
        'reopen' => 'Reabriu o seguimento',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly AuditFindings $findings,
        private readonly NonConformityEvidence $evidence,
    ) {}

    public function execute(AuditFollowUpRequest $request, int $auditId, int $id): AuditCheck
    {
        $labId = $request->integer('context_lab_id');
        $operation = $request->validated('operation');
        $permission = $operation === 'note' && ! $request->user()->can(InternalAudit::MANAGE) ? 'view_occurrences' : InternalAudit::MANAGE;

        return DB::transaction(function () use ($request, $labId, $operation, $permission, $auditId, $id): AuditCheck {
            $actor = $this->access->operator($request->user()->id, $labId, $permission);
            $check = $this->lockFinding($labId, $auditId, $id);
            if ($permission !== InternalAudit::MANAGE) {
                abort_unless($check->follow_up_owner_id === $actor->id, 403);
            }
            if ($check->revision() !== $request->validated('revision')) {
                throw ValidationException::withMessages(['revision' => 'A constatação mudou. Reveja o seguimento antes de continuar.']);
            }
            $case = $check->non_conformity_id ? $this->findings->cases($labId)->withTrashed()->lockForUpdate()->findOrFail($check->non_conformity_id) : null;
            if ($operation === 'link') {
                abort_unless($actor->can('view_occurrences'), 403);
                if ($case) {
                    throw ValidationException::withMessages(['non_conformity_id' => 'A constatação já tem uma não conformidade.']);
                }
                $case = $this->findings->cases($labId)->lockForUpdate()->find($request->integer('non_conformity_id'));
                if (! $case || (! in_array($case->status, ['opened', 'in_progress'], true)
                    && ($this->findings->linked($labId, collect([$check]))[$check->id]->id ?? null) !== $case->id)) {
                    throw ValidationException::withMessages(['non_conformity_id' => 'Escolha uma não conformidade activa deste laboratório.']);
                }
            }
            if ($case && in_array($operation, ['complete', 'link', 'unlink'], true)) {
                abort_unless($actor->can('view_occurrences'), 403);
                if (! $request->has('case_revision') || $request->integer('case_revision') !== $case->workflow_revision) {
                    throw ValidationException::withMessages(['case_revision' => 'O dossier mudou. Consulte a versão actual e reveja as acções.']);
                }
            }
            $done = AuditFindingStatus::completed($check, $operation === 'link' ? null : $case);
            if ($done !== ($operation === 'reopen')) {
                throw ValidationException::withMessages(['operation' => $done ? 'Reabra o seguimento para o alterar.' : 'O seguimento já está em aberto.']);
            }
            $before = $check->getRawOriginal();
            if ($operation === 'complete') {
                $check->audit->ensureIndependent($actor);
                EquipmentLinks::ensureAnswered($labId, 'audit_check', $check->id, 'operation');
                CompetenceSources::ensureAnswered($labId, 'audit_check', $check->id, 'operation');
                DocumentQualityLinks::ensureAnswered($labId, 'audit_check', $check->id, 'operation');
                if (! AuditFindingStatus::ready($check, $case)) {
                    throw ValidationException::withMessages(['operation' => 'Ligue a não conformidade, verifique a eficácia das acções e encerre o dossier antes de concluir.']);
                }
                $check->followed_up_at = now();
                $check->reviewed_revision = $case?->workflow_revision;
            } elseif ($operation === 'plan') {
                $owner = $this->ownership->eligibleUsers($labId)->lockForUpdate()->find($request->integer('owner_id'));
                if (! $owner?->canAny(InternalAudit::READ)) {
                    throw ValidationException::withMessages(['owner_id' => 'Escolha um membro activo com acesso às auditorias deste laboratório.']);
                }
                $check->follow_up_owner_id = $owner->id;
                $check->follow_up_due_on = $request->validated('due_on');
                $check->follow_up_plan = $request->validated('note');
            } elseif ($operation === 'link') {
                $check->non_conformity_id = $case->id;
            } elseif ($operation === 'unlink') {
                if (! $case || ! in_array($check->audit->status, InternalAudit::OPEN, true)) {
                    throw ValidationException::withMessages(['operation' => 'Só pode retirar uma ligação numa auditoria em curso.']);
                }
                $check->non_conformity_id = null;
            }
            if (in_array($operation, ['reopen', 'unlink'], true)) {
                $check->followed_up_at = null;
                $check->reviewed_revision = null;
            }
            $files = $this->evidence->add($check, $request->validated('attachment_files') ?? []);
            $this->record($check, $actor, $operation, $request->validated('note'), $case, $before, $files);
            $operator = $this->access->operator($actor->id, $labId, $permission);
            if ($case && in_array($operation, ['complete', 'link', 'unlink'], true)) {
                abort_unless($operator->can('view_occurrences'), 403);
            }

            return $check;
        }, 3);
    }

    /** @param array{kind:string,id:int,revision:string} $source */
    public function reserve(int $labId, User $actor, array $source): AuditCheck
    {
        abort_unless($actor->can(InternalAudit::MANAGE) && $actor->can('view_occurrences') && $actor->can('add_occurrences'), 403);
        $auditId = AuditCheck::query()->where('lab_id', $labId)->findOrFail($source['id'])->audit_id;
        $check = $this->lockFinding($labId, $auditId, $source['id']);
        if ($check->non_conformity_id || $check->followed_up_at || $check->sourceRevision() !== $source['revision']) {
            throw ValidationException::withMessages(['source' => 'A constatação mudou ou já foi tratada. Volte à auditoria antes de registar.']);
        }

        return $check;
    }

    public function attach(AuditCheck $check, User $actor, VAPNonConformity $case): void
    {
        abort_unless($check->lab_id === (int) $case->lab_id && $actor->can(InternalAudit::MANAGE), 403);
        $before = $check->getRawOriginal();
        $check->non_conformity_id = $case->id;
        $this->record($check, $actor, 'link', 'Não conformidade criada a partir da constatação.', $case, $before);
    }

    private function lockFinding(int $labId, int $auditId, int $id): AuditCheck
    {
        $audit = InternalAudit::query()->where('lab_id', $labId)->lockForUpdate()->findOrFail($auditId);
        $check = $audit->checks()->where('lab_id', $labId)->lockForUpdate()->findOrFail($id);
        if ($audit->status === InternalAudit::CANCELLED || ! $check->isFinding() || blank($check->evidence)) {
            throw ValidationException::withMessages(['source' => 'Escolha uma constatação com evidência de uma auditoria não cancelada.']);
        }

        return $check->setRelation('audit', $audit);
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  list<array{id:int,name:string,sha256:string,size:int}>  $files
     */
    private function record(AuditCheck $check, User $actor, string $operation, string $note, ?VAPNonConformity $case, array $before, array $files = []): void
    {
        $event = [
            'operation' => $operation, 'label' => self::EVENTS[$operation], 'note' => $note, 'files' => $files,
            'at' => now()->toIso8601String(), 'by' => $actor->name, 'user_id' => $actor->id,
            'owner_id' => $check->follow_up_owner_id, 'due_on' => $check->follow_up_due_on?->toDateString(),
            'owner' => $check->follow_up_owner_id ? $check->followUpOwner()->value('name') : null,
            'case' => $case ? [
                'id' => $case->id, 'number' => $case->nc_number, 'revision' => (int) $case->workflow_revision,
                'status' => $case->status, 'verified_at' => $case->verified_at?->toIso8601String(),
                'actions' => $operation === 'complete' ? $case->actions->modelKeys() : [],
            ] : null,
        ];
        $check->follow_up_history = [...($check->follow_up_history ?? []), $event];
        abort_unless($check->save(), 409);
        ISOActivityLog::recordQualityChange($check->refresh(), $actor, 'follow_up_'.$operation, self::EVENTS[$operation].' · '.$check->reference(), $before, $note);
    }
}
