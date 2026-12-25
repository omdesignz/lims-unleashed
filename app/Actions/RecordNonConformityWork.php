<?php

namespace App\Actions;

use App\Http\Requests\RecordNonConformityWorkRequest;
use App\Models\ControlChartPoint;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use App\Services\ComplaintConnections;
use App\Services\CorrectiveActionPlan;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\ObjectiveConnections;
use App\Services\QualityControlDeviations;
use App\Support\QualityModuleNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordNonConformityWork
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly NonConformityEvidence $evidence,
        private readonly QualityControlDeviations $quality,
        private readonly QualityModuleNotifier $notifier,
    ) {}

    /** @param array<string,mixed> $input */
    public function execute(int $userId, int $labId, int $recordId, string $operation, array $input): VAPNonConformity
    {
        return DB::transaction(function () use ($userId, $labId, $recordId, $operation, $input): VAPNonConformity {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $user = $this->access->operator($userId, $labId, 'view_occurrences');
            $permission = RecordNonConformityWorkRequest::permission($user, $operation);
            abort_unless($user->can($permission), 403);
            $record = VAPNonConformity::query()->where('lab_id', $labId)->lockForUpdate()->findOrFail($recordId);
            $data = Validator::make($input, RecordNonConformityWorkRequest::workRules($operation))->validate();
            $history = $record->workflow_history ?? [];
            $fingerprint = CorrectiveActionPlan::requestFingerprint($data);
            $previous = collect($history)->firstWhere('request_id', $data['request_id']);
            if ($previous) {
                abort_unless($previous['action'] === $operation && $previous['actor_id'] === $userId
                    && ($previous['fingerprint'] ?? null) === $fingerprint, 409);
                $this->notifyAfterCommit($record, $previous);

                return $record;
            }
            if ($record->workflow_revision !== (int) $data['workflow_revision'] || ! in_array($record->status, ['opened', 'in_progress'], true)) {
                throw ValidationException::withMessages(['workflow_revision' => 'O dossier mudou. Reveja o estado actual antes de aplicar o rascunho.']);
            }

            $action = isset($data['action_id']) ? $record->actions()->where('lab_id', $labId)->lockForUpdate()->findOrFail($data['action_id']) : null;
            $before = $action?->getAttributes();
            $event = [];
            if ($operation === 'link') {
                $this->quality->attach($record, $user, $data['source']);
                $event['evidence'] = trim($data['evidence']);
            } elseif ($operation === 'investigate') {
                $fields = ['containment', 'impact_assessment', 'root_cause', 'preventive_actions'];
                $before = $record->only($fields);
                $record->fill(Arr::only($data, $fields));
                $event['evidence'] = "Contenção · {$record->containment}"
                    .(filled($record->impact_assessment) ? "\nImpacto · ".$record->impact_assessment : '')
                    .(filled($record->root_cause) ? "\nCausa raiz · ".$record->root_cause : '')
                    .(filled($record->preventive_actions) ? "\nPrevenção · ".$record->preventive_actions : '');
            } elseif ($operation === 'plan') {
                [$action, $owner] = $this->plan($record, $action, $data);
                $event['assigned_to_id'] = $owner->id;
                $event['evidence'] = $action->corrective_action
                    .(filled($action->correction) ? "\nCorrecção · ".$action->correction : '')
                    ."\n".$owner->name.' · Executar até '.$action->due_at->format('d/m/Y H:i')
                    .' · Verificar até '.$action->verification_due_on->format('d/m/Y')."\nCritério · ".$action->effectiveness_criterion
                    .(filled($data['reason'] ?? null) ? "\nMotivo · ".$data['reason'] : '');
            } elseif ($operation === 'implement') {
                abort_unless($permission === 'edit_occurrences' || (int) $action->assigned_to_id === $userId, 403);
                if ($action->workStage() !== 'planned') {
                    throw ValidationException::withMessages(['action_id' => 'Defina o plano e o critério de eficácia antes de registar a execução.']);
                }
                $action->forceFill([
                    'implementation_evidence' => trim($data['evidence']), 'implemented_at' => now(), 'implemented_by_id' => $userId,
                ]);
                abort_unless($action->save(), 409, 'Não foi possível guardar a execução.');
                $event['evidence'] = $action->implementation_evidence;
                if ($record->control_chart_point_id) {
                    $point = ControlChartPoint::query()->whereHas('chart', fn ($query) => $query->where('lab_id', $labId))->find($record->control_chart_point_id);
                    $event['last_chart_point_id'] = $point?->chart?->points()->max('id');
                }
            } else {
                $event['evidence'] = trim($data['evidence']);
                if (ComplaintConnections::usesAction($labId, $action->id)) {
                    throw ValidationException::withMessages(['action_id' => 'Retire primeiro a ligação à reclamação.']);
                }
                if (ObjectiveConnections::usesAction($labId, $action->id)) {
                    throw ValidationException::withMessages(['action_id' => 'Retire primeiro a ligação ao objectivo da qualidade.']);
                }
                abort_unless($action->delete(), 409, 'Não foi possível retirar a acção.');
            }

            $files = $data['attachment_files'] ?? [];
            $this->evidence->add($record, $files);
            $from = $record->status;
            $record->plan_started_at ??= now();
            $record->status = 'in_progress';
            $record->workflow_revision++;
            $event += [
                'request_id' => $data['request_id'], 'fingerprint' => $fingerprint,
                'revision' => $record->workflow_revision, 'action' => $operation, 'action_id' => $action?->id,
                'from' => $from, 'to' => $record->status, 'actor_id' => $userId, 'actor_name' => $user->name,
                'at' => now()->toIso8601String(), 'before' => $before, 'after' => $action?->getAttributes(),
                'attachment_ids' => $files ? $record->media()->where('collection_name', 'attachments')->latest('id')->limit(count($files))->pluck('id')->all() : [],
            ];
            $record->workflow_history = [...$history, $event];
            abort_unless($record->save(), 409, 'Não foi possível guardar o trabalho.');
            $this->access->operator($userId, $labId, $permission);
            $this->notifyAfterCommit($record, $event);

            return $record;
        }, 3);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array{VAPNonConformityAction,User}
     */
    private function plan(VAPNonConformity $record, ?VAPNonConformityAction $action, array $data): array
    {
        $owner = $this->ownership->eligibleUsers($record->lab_id)->lockForUpdate()->find($data['assigned_to_id']);
        if (! $owner || ! $owner->can('view_occurrences') || ! $owner->canAny(['edit_occurrences', 'resolve_non_conformities'])) {
            throw ValidationException::withMessages(['assigned_to_id' => 'Escolha um membro activo deste laboratório com acesso ao plano de acções.']);
        }
        if (CarbonImmutable::parse($data['due_at'])->toDateString() > $data['verification_due_on']) {
            throw ValidationException::withMessages(['verification_due_on' => 'A verificação não pode vencer antes da execução.']);
        }
        if (! $action && $record->actions()->count() >= 100) {
            throw ValidationException::withMessages(['corrective_action' => 'O plano já contém 100 acções activas.']);
        }
        if (($action?->implemented_at || $action?->checked_at) && blank($data['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Indique por que é necessária uma nova intervenção.']);
        }
        $action ??= new VAPNonConformityAction(['lab_id' => $record->lab_id, 'nc_id' => $record->id]);
        $action->forceFill([
            ...Arr::only($data, ['assigned_to_id', 'correction', 'corrective_action', 'due_at', 'effectiveness_criterion', 'verification_due_on']),
            'implemented_at' => null, 'implemented_by_id' => null, 'implementation_evidence' => null,
            'approved_at' => null, 'was_effective' => null, 'checked_at' => null, 'checked_by_id' => null, 'evidence' => null,
        ]);
        abort_unless($action->save(), 409, 'Não foi possível guardar a acção correctiva.');

        return [$action, $owner];
    }

    /** @param array<string,mixed> $event */
    private function notifyAfterCommit(VAPNonConformity $record, array $event): void
    {
        if (! in_array($event['action'], ['plan', 'implement'], true)) {
            return;
        }
        DB::afterCommit(function () use ($record, $event): void {
            try {
                $this->notifier->notifyActionHandoff($record, $event);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }
}
