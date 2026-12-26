<?php

namespace App\Support;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\Rating;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\Warehouse;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class QualityModuleNotifier
{
    private const STATES = ['opened' => 'aberta', 'in_progress' => 'em tratamento', 'resolved' => 'resolvida', 'closed' => 'encerrada'];

    private const SEVERITIES = ['critical' => 'crítica', 'high' => 'alta', 'medium' => 'média', 'low' => 'baixa'];

    public function __construct(private readonly NotificationTemplateService $templates) {}

    public function notifyRatingSubmitted(Rating $rating): void
    {
        $this->send(
            $this->ratingStakeholders((int) $rating->lab_id),
            $rating->follow_up_status === 'open' ? 'quality.rating.follow_up' : 'quality.rating.received',
            [
                'lab_id' => $rating->lab_id,
                'lab_name' => $rating->lab?->name,
                'channel' => $rating->channel === 'portal' ? 'do portal' : 'interna',
                'rateable_type' => $rating->rateable_type,
                'rateable_id' => $rating->rateable_id,
                'document_number' => $rating->reference(), 'rating_id' => $rating->id, 'revision' => 0,
                'detail' => match (true) {
                    $rating->channel === 'portal' && $rating->isLow() => 'Há pelo menos uma pontuação de 1 ou 2. Atribua o seguimento.',
                    $rating->reply_requested => 'O cliente pediu uma resposta.',
                    default => 'Avaliação registada.',
                },
                'document_url' => route('ratings.show', $rating),
            ],
            'rating-submitted:'.$rating->id
        );
    }

    public function notifyRatingReply(Rating $record, Warehouse $recipient): void
    {
        $this->templates->notify([$recipient], 'quality.rating.reply', [
            'lab_id' => $record->lab_id, 'rating_id' => $record->id, 'revision' => $record->workflow_revision,
            'document_number' => $record->reference(), 'document_url' => route('portal.ratings.show', $record),
        ]);
    }

    public function notifyRatingWork(Rating $record): void
    {
        $users = $this->ratingStakeholders($record->lab_id)->filter(fn (User $reader): bool => $reader->can('edit_ratings'));
        $owner = $users->where('id', $record->owner_id);
        $this->templates->notify(($owner->isEmpty() ? $users : $owner)->values(), 'quality.rating.follow_up', [
            'lab_id' => $record->lab_id, 'rating_id' => $record->id, 'revision' => $record->workflow_revision,
            'document_number' => $record->reference(), 'document_url' => route('ratings.show', $record),
            'detail' => Rating::STAGES[$record->follow_up_status].' · Seguimento até '.$record->due_on->format('d/m/Y'),
        ]);
    }

    public function notifyAuditTeam(InternalAudit $audit): void
    {
        $team = app(LaboratoryWorkflowOwnership::class)->eligibleUsers($audit->lab_id)
            ->whereKey($audit->teamIds())->whereKeyNot(auth()->id())->with(['roles.permissions', 'permissions'])->get()
            ->filter(fn (User $member): bool => $member->canAny(InternalAudit::READ));
        $this->send($team, 'quality.audit.scheduled', [
            'lab_id' => $audit->lab_id, 'audit_id' => $audit->id, 'document_number' => $audit->reference(),
            'document_url' => route('internal-audits.show', $audit),
            'starts' => $audit->planned_from->toDateString(), 'ends' => $audit->planned_until->toDateString(),
            'detail' => $audit->planned_from->format('d/m/Y').' a '.$audit->planned_until->format('d/m/Y'),
        ], 'audit-team:'.$audit->id.':'.$audit->revision());
    }

    public function notifyAuditFollowUp(AuditCheck $check, ?VAPNonConformity $case = null, ?string $status = null): void
    {
        $recipient = $check->follow_up_owner_id ?? $check->audit?->lead_auditor_id;
        if (! $recipient || $check->audit?->status === InternalAudit::CANCELLED) {
            return;
        }
        $member = app(LaboratoryWorkflowOwnership::class)->eligibleUsers($check->lab_id)->find($recipient);
        if (! $member?->canAny(InternalAudit::READ) || ($case && ! $member->can('view_occurrences'))) {
            return;
        }
        $this->send(collect([$member]), 'quality.audit.follow_up', [
            'lab_id' => $check->lab_id, 'audit_id' => $check->audit_id, 'check_id' => $check->id,
            'check_revision' => $check->revision(), 'case_revision' => $case?->workflow_revision,
            'document_number' => $check->reference(), 'document_url' => $check->findingUrl(),
            'detail' => $status ?? 'Revisão a seu cargo até '.$check->follow_up_due_on?->format('d/m/Y'),
        ], 'audit-follow-up:'.$check->id.':'.$check->revision().':'.($case?->workflow_revision ?? 'plan'));
    }

    public function notifyNonConformityCreated(VAPNonConformity $nonConformity): void
    {
        $this->send(
            $this->nonConformityStakeholders($nonConformity),
            'quality.nonconformity.created',
            $this->nonConformityContext($nonConformity),
            'nc-created:'.$nonConformity->id
        );
    }

    public function notifyNonConformityUpdated(VAPNonConformity $nonConformity, array $before): void
    {
        $statusChanged = ($before['status'] ?? null) !== $nonConformity->status;
        $becameCritical = ($before['severity'] ?? null) !== 'critical' && $nonConformity->severity === 'critical';

        $reassigned = $nonConformity->assigned_to_id && in_array($nonConformity->status, ['opened', 'in_progress'], true)
            && ((int) ($before['assigned_to_id'] ?? 0) !== (int) $nonConformity->assigned_to_id
                || ($before['due_date'] ?? null) != $nonConformity->due_date);
        if (! $statusChanged && ! $becameCritical) {
            if ($reassigned) {
                $this->send($this->nonConformityStakeholders($nonConformity, $nonConformity->assigned_to_id),
                    'quality.nonconformity.updated', [
                        ...$this->nonConformityContext($nonConformity),
                        'handoff' => 'triage', 'non_conformity_id' => $nonConformity->id, 'revision' => $nonConformity->workflow_revision,
                        'status' => 'a seu cargo'.($nonConformity->due_date ? ' · prazo '.$nonConformity->due_date->format('d/m/Y H:i') : ' · sem prazo'),
                    ], 'nc-owner:'.$nonConformity->id.':'.$nonConformity->workflow_revision);
            }

            return;
        }

        $this->send(
            $this->nonConformityStakeholders($nonConformity),
            'quality.nonconformity.updated',
            [
                ...$this->nonConformityContext($nonConformity),
                'status' => $becameCritical ? 'crítica' : (self::STATES[$nonConformity->status] ?? $nonConformity->status),
            ],
            'nc-updated:'.$nonConformity->id.':'.$nonConformity->workflow_revision
        );
    }

    private function nonConformityStakeholders(VAPNonConformity $nonConformity, ?int $userId = null): Collection
    {
        return User::query()->where('is_active', true)->whereNotNull('email_verified_at')
            ->when($userId, fn ($query) => $query->whereKey($userId))
            ->whereIn('id', DB::table('lab_user')->where('lab_id', $nonConformity->lab_id)->select('user_id'))
            ->with(['roles.permissions', 'permissions'])->get()
            ->filter(fn (User $recipient): bool => $recipient->can('view_occurrences'))->values();
    }

    /** @param array<string,mixed> $event */
    public function notifyActionHandoff(VAPNonConformity $record, array $event): void
    {
        $current = VAPNonConformity::query()->where('lab_id', $record->lab_id)->open()->find($record->id);
        $action = $current?->actions()->where('lab_id', $record->lab_id)->find($event['action_id']);
        if (! $action) {
            return;
        }
        $latest = collect($current->workflow_history)->last(fn (array $item): bool => ($item['action_id'] ?? null) === $action->id);
        if (($latest['request_id'] ?? null) !== $event['request_id']) {
            return;
        }
        if ($event['action'] === 'plan' && $action->workStage() === 'planned') {
            $recipient = $action->assigned_to_id;
            $status = 'acção #'.$action->id.' atribuída até '.$action->due_at->format('d/m/Y H:i');
        } elseif ($event['action'] === 'implement' && $action->workStage() === 'implemented'
            && $current->assigned_to_id && (int) $current->assigned_to_id !== (int) $event['actor_id']) {
            $recipient = $current->assigned_to_id;
            $status = 'acção #'.$action->id.' executada · consulte a evidência';
        } else {
            return;
        }

        $this->send($this->nonConformityStakeholders($current, $recipient), 'quality.nonconformity.updated', [
            ...$this->nonConformityContext($current),
            'status' => $status, 'handoff' => $event['action'], 'revision' => $event['revision'],
            'non_conformity_id' => $current->id, 'action_id' => $action->id,
            'document_url' => route('vap_non_conformities.show', [$current, 'action' => $action->id]),
        ], 'nc-work:'.$current->id.':'.$event['request_id']);
    }

    public function notifyNonConformityTransition(VAPNonConformity $record, string $requestId): void
    {
        $transition = collect($record->workflow_history ?? [])->firstWhere('request_id', $requestId);
        $status = match ($transition['action'] ?? '') {
            'resolve' => 'resolvida', 'verify' => ($transition['outcome'] ?? null) === 'ineffective' ? 'acção ineficaz, em nova investigação' : 'verificada', 'close' => 'encerrada', 'reopen' => 'reaberta', default => $record->status,
        };
        $this->send($this->nonConformityStakeholders($record), 'quality.nonconformity.updated',
            [...$this->nonConformityContext($record), 'status' => $status], 'nc-transition:'.$record->id.':'.$requestId);
        if (($transition['revision'] ?? null) === $record->workflow_revision
            && ($record->status === 'closed' || ($transition['action'] ?? '') === 'reopen' || ($transition['outcome'] ?? '') === 'ineffective')) {
            AuditCheck::query()->where('lab_id', $record->lab_id)->where('non_conformity_id', $record->id)->with('audit')
                ->get()->each(fn (AuditCheck $check) => $this->notifyAuditFollowUp($check, $record,
                    $record->status === 'closed' ? 'Dossier encerrado. Reveja a eficácia das acções.' : 'Seguimento pendente. Não conformidade '.$status.'.'));
        }
    }

    private function ratingStakeholders(int $labId): Collection
    {
        return User::query()->where('is_active', true)->whereNotNull('email_verified_at')
            ->whereIn('id', DB::table('lab_user')->where('lab_id', $labId)->select('user_id'))
            ->with(['roles.permissions', 'permissions'])->get()
            ->filter(fn (User $recipient): bool => $recipient->can('view_ratings'))->values();
    }

    /** @param array<string, scalar|null> $context */
    private function send(Collection $recipients, string $key, array $context, string $cacheKey): void
    {
        if (! Cache::add('quality-module-notification:'.$cacheKey, true, now()->addHours(6))) {
            return;
        }

        $targets = $recipients->filter()->values();

        if ($targets->isEmpty()) {
            return;
        }

        try {
            $this->templates->notify($targets, $key, $context);
        } catch (\Throwable $exception) {
            Cache::forget('quality-module-notification:'.$cacheKey);
            throw $exception;
        }
    }

    /** @return array<string, scalar|null> */
    private function nonConformityContext(VAPNonConformity $nonConformity): array
    {
        return [
            'lab_id' => $nonConformity->lab_id,
            'document_number' => $nonConformity->nc_number,
            'severity' => self::SEVERITIES[$nonConformity->severity] ?? $nonConformity->severity,
            'status' => self::STATES[$nonConformity->status] ?? $nonConformity->status,
            'document_url' => route('vap_non_conformities.show', $nonConformity),
        ];
    }
}
