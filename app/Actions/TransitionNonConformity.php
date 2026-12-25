<?php

namespace App\Actions;

use App\Http\Requests\TransitionNonConformityRequest;
use App\Models\VAPNonConformity;
use App\Services\CalibrationQualityLinks;
use App\Services\CompetenceSources;
use App\Services\CorrectiveActionPlan;
use App\Services\DocumentQualityLinks;
use App\Services\EnvironmentalImpacts;
use App\Services\EquipmentLinks;
use App\Services\LaboratoryApprovalChain;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\NonConformityEvidence;
use App\Services\ProficiencyImpacts;
use App\Services\QualityControlDeviations;
use App\Support\QualityModuleNotifier;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TransitionNonConformity
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly QualityModuleNotifier $notifier,
        private readonly LaboratoryApprovalChain $flows,
        private readonly CorrectiveActionPlan $plan,
        private readonly QualityControlDeviations $quality,
        private readonly NonConformityEvidence $files,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(int $userId, int $labId, int $recordId, string $transition, array $data): VAPNonConformity
    {
        abort_unless(in_array($transition, ['resolve', 'verify', 'close', 'reopen'], true), 404);

        return DB::transaction(function () use ($userId, $labId, $recordId, $transition, $data): VAPNonConformity {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $permission = $transition.'_non_conformities';
            $operator = $this->access->operator($userId, $labId, $permission);
            abort_unless($operator->can('view_occurrences'), 403);
            $record = VAPNonConformity::where('lab_id', $labId)->lockForUpdate()->findOrFail($recordId);
            $validated = Validator::make($data, TransitionNonConformityRequest::transitionRules($transition, $record->tracksActions()))->validate();
            $fingerprint = CorrectiveActionPlan::requestFingerprint($validated);
            $history = $record->workflow_history ?? [];
            $previous = collect($history)->firstWhere('request_id', $validated['request_id']);
            $evidence = trim($validated['evidence'] ?? '');
            if ($previous) {
                abort_unless($previous['action'] === $transition && $previous['actor_id'] === $userId && (isset($previous['fingerprint']) ? hash_equals($previous['fingerprint'], $fingerprint) : $previous['evidence'] === $evidence), 409);
                $this->notifyAfterCommit($record, $validated['request_id']);

                return $record;
            }
            abort_unless($record->workflow_revision === (int) $validated['workflow_revision'], 409, 'O dossier foi alterado. Actualize a página antes de continuar.');
            $allowed = match ($transition) {
                'resolve' => in_array($record->status, ['opened', 'in_progress'], true),
                'verify' => $record->status === 'resolved' && filled($record->resolution_evidence) && $record->resolved_at && ! $record->verified_at,
                'close' => $record->status === 'resolved' && filled($record->resolution_evidence) && filled($record->verification_evidence) && $record->verified_at,
                'reopen' => in_array($record->status, ['resolved', 'closed'], true),
            };
            if (! $allowed) {
                throw ValidationException::withMessages(['transition' => 'Esta etapa exige a conclusão da etapa anterior. Reabra o dossier para iniciar um novo ciclo.']);
            }
            $from = $record->status;
            $assessment = [];
            $record->setRelation('actions', $record->actions()->where('lab_id', $labId)->orderBy('id')->lockForUpdate()->get());
            if ($record->tracksActions() && $transition === 'resolve') {
                $this->plan->ensureReady($record);
            }
            if ($transition === 'reopen') {
                $this->quality->assertCanReopen($record);
            }
            if ($transition === 'verify' && $record->tracksActions()) {
                $closure = $this->flows->nonConformityClosure($labId);
                if (isset($validated['closure_steps']) && (int) $validated['closure_steps'] !== $closure->value) {
                    throw ValidationException::withMessages(['transition' => 'O circuito de encerramento mudou. Reveja as etapas do laboratório.']);
                }
                $source = $this->quality->dossier($record, $operator, lock: true);
                abort_if($source && ! $source['can_review'], 403, 'A verificação de eficácia exige acesso à origem de CQ.');
                if ($source && ! hash_equals($source['revision'], $validated['source_revision'] ?? '')) {
                    throw ValidationException::withMessages(['source_revision' => 'A evidência de CQ mudou. Reveja os dados actualizados antes de confirmar.']);
                }
                $result = $this->plan->assess($record, $operator, $validated['checks']);
                $assessment = [
                    'outcome' => $result['effective'] ? 'effective' : 'ineffective',
                    'checks' => $result['checks'],
                    'source_at_review' => $source,
                ];
                $evidence = trim($evidence."\n".$result['evidence']);
            }
            if ($transition === 'close' || ($transition === 'verify' && ($assessment['outcome'] ?? null) !== 'ineffective')) {
                CalibrationQualityLinks::ensureVerified($labId, $recordId);
                EnvironmentalImpacts::ensureRecovered($labId, $recordId);
                EquipmentLinks::ensureAnswered($labId, 'non_conformity', $recordId, 'transition');
                CompetenceSources::ensureAnswered($labId, 'non_conformity', $recordId, 'transition');
                DocumentQualityLinks::ensureAnswered($labId, 'non_conformity', $recordId, 'transition');
            }
            if ($transition === 'resolve') {
                $record->status = 'resolved';
                $record->resolved_at = now();
                $record->resolution_evidence = $evidence;
                $record->verified_at = null;
                $record->verification_evidence = null;
            } elseif ($transition === 'verify' && ($assessment['outcome'] ?? null) !== 'ineffective') {
                $record->was_effective = true;
                $record->effective_at = now();
                $record->verified_at = now();
                $record->verification_evidence = $evidence;
                // Where the laboratory signs non-conformities off in two steps, the verification closes the dossier.
                if ($this->flows->nonConformityClosure($labId)->verificationCloses()) {
                    $record->status = 'closed';
                    $record->closed_at = now();
                }
            } elseif ($transition === 'close') {
                $record->status = 'closed';
                $record->closed_at = now();
            } else {
                $record->status = 'in_progress';
                $record->was_effective = $transition === 'verify' ? false : null;
                $record->effective_at = null;
                QualityControlDeviations::flagRelease($record);
                ControlInventoryLot::flagAgain($record, $operator);
                CalibrationQualityLinks::flagAgain($labId, $recordId, $operator);
                EnvironmentalImpacts::flagAgain($labId, case: $recordId);
                ProficiencyImpacts::flagAgain($labId, case: $recordId);
                $record->resolved_at = null;
                $record->resolution_evidence = null;
                $record->verified_at = null;
                $record->verification_evidence = null;
                $record->closed_at = null;
            }
            $newFiles = $validated['attachment_files'] ?? [];
            $this->files->add($record, $newFiles);
            $record->workflow_revision++;
            $history[] = [
                ...$assessment,
                'attachment_ids' => $newFiles ? $record->media()->where('collection_name', 'attachments')->latest('id')->limit(count($newFiles))->pluck('id')->all() : [],
                'fingerprint' => $fingerprint,
                'request_id' => $validated['request_id'], 'revision' => $record->workflow_revision,
                'action' => $transition, 'from' => $from, 'to' => $record->status,
                'actor_id' => $userId, 'actor_name' => $operator->name, 'at' => now()->toIso8601String(), 'evidence' => $evidence,
                'snapshot' => [
                    'dossier' => $record->only($record->getFillable()),
                    'actions' => $record->actions()->withTrashed()->where('lab_id', $labId)->orderBy('id')->get()->toArray(),
                    'attachment_ids' => $record->media()->where('collection_name', 'attachments')->orderBy('id')->pluck('id')->all(),
                ],
            ];
            $record->workflow_history = $history;
            abort_unless($record->save(), 409, 'Não foi possível guardar a transição.');
            abort_unless($this->access->operator($userId, $labId, $permission)->can('view_occurrences'), 403);
            $this->notifyAfterCommit($record, $validated['request_id']);
            if ($transition === 'reopen' && $record->qualification_supplier_id) {
                app(SupplierAssessmentNotifier::class)->notifyDeviation($record, $operator);
            }

            return $record;
        }, 3);
    }

    private function notifyAfterCommit(VAPNonConformity $record, string $requestId): void
    {
        DB::afterCommit(function () use ($record, $requestId): void {
            try {
                $this->notifier->notifyNonConformityTransition($record, $requestId);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }
}
