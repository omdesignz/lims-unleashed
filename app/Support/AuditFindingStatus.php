<?php

namespace App\Support;

use App\Models\AuditCheck;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;

/** The report and the follow-up have separate lifetimes. An NC decision belongs to one case revision only. */
final class AuditFindingStatus
{
    public const STAGES = [
        'link' => 'Dossier por abrir',
        'confirm' => 'Confirmar ligação',
        'linked' => 'Dossier associado',
        'investigate' => 'Em investigação',
        'implement' => 'Acções em curso',
        'resolve' => 'Registar resolução',
        'rework' => 'Acção sem eficácia',
        'verify' => 'Verificar eficácia',
        'close' => 'Encerrar não conformidade',
        'review' => 'Rever evidência',
        'plan' => 'Por atribuir',
        'monitor' => 'Em acompanhamento',
        'done' => 'Seguimento concluído',
    ];

    public static function ready(AuditCheck $check, ?VAPNonConformity $case): bool
    {
        if (! $check->isFinding()) {
            return false;
        }
        if (! $check->non_conformity_id) {
            return $check->verdict !== 'nonconform' && ! $case;
        }

        return $case && $case->id === $check->non_conformity_id && self::caseComplete($case);
    }

    public static function caseComplete(VAPNonConformity $case): bool
    {
        if ($case->status !== 'closed'
            || ! $case->verified_at || $case->was_effective === false) {
            return false;
        }
        if (! $case->tracksActions()) {
            return ! $case->actions->containsStrict('was_effective', false);
        }

        return $case->was_effective && $case->actions->isNotEmpty()
            && $case->actions->every(fn (VAPNonConformityAction $action): bool => $action->was_effective && $action->checked_at);
    }

    public static function completed(AuditCheck $check, ?VAPNonConformity $case): bool
    {
        return $check->followed_up_at !== null && self::ready($check, $case)
            && $check->reviewed_revision === $case?->workflow_revision;
    }

    /** @return array{next_due:?string,next_label:?string,next_owner:?string,next_action_id:?int,late:bool} */
    private static function deadline(AuditCheck $check, ?VAPNonConformity $case, bool $done): array
    {
        $deadlines = collect();
        if (! $done && $check->follow_up_due_on) {
            $deadlines->push([$check->follow_up_due_on->copy()->endOfDay(), 'Revisão da auditoria', $check->followUpOwner?->name, null]);
        }
        if (! $done && $case && $case->status !== 'closed' && $check->non_conformity_id) {
            if ($case->due_date && in_array($case->status, ['opened', 'in_progress'], true)) {
                $deadlines->push([$case->due_date, 'Resolução do dossier', $case->assigned_to, null]);
            }
            foreach ($case->actions as $action) {
                if ($action->was_effective === true || $case->verified_at) {
                    continue;
                }
                if ($action->implemented_at) {
                    if ($action->verification_due_on) {
                        $deadlines->push([$action->verification_due_on->copy()->endOfDay(), 'Verificação de eficácia', $action->assignedTo?->name, $action->id]);
                    }
                } elseif ($action->due_at) {
                    $deadlines->push([$action->due_at, 'Execução da acção', $action->assignedTo?->name, $action->id]);
                }
            }
        }
        [$date, $label, $owner, $actionId] = $deadlines->sortBy(fn (array $due): int => $due[0]->getTimestamp())->first() ?? [null, null, null, null];

        return [
            'next_due' => $date?->toDateString(), 'next_label' => $label, 'next_owner' => $owner,
            'next_action_id' => $actionId, 'late' => $date?->isPast() ?? false,
        ];
    }

    /** @return array<string, mixed> */
    public static function describe(AuditCheck $check, ?VAPNonConformity $case, User $reader, bool $detail = false): array
    {
        $done = self::completed($check, $case);
        $ready = self::ready($check, $case);
        $visible = $reader->can('view_occurrences');
        $case = $visible ? $case : null;
        $actions = $case?->actions ?? collect();
        $failed = $actions->whereStrict('was_effective', false)->count();
        $stage = match (true) {
            $done => 'done',
            ! $visible && $check->non_conformity_id => 'linked',
            $case && ! $check->non_conformity_id => 'confirm',
            ! $case && ($check->verdict === 'nonconform' || $check->non_conformity_id) => 'link',
            ! $case => $check->follow_up_owner_id ? 'monitor' : 'plan',
            $ready => 'review',
            $failed > 0 => 'rework',
            $case->status === 'resolved' && $case->verified_at !== null => 'close',
            in_array($case->status, ['resolved', 'closed'], true) => 'verify',
            $actions->isNotEmpty() && $actions->every(fn (VAPNonConformityAction $action): bool => (bool) $action->implemented_at) => 'resolve',
            $actions->isNotEmpty() => 'implement',
            default => 'investigate',
        };
        $activeCase = $case && $check->non_conformity_id && $case->status !== 'closed';

        return [
            'stage' => $stage, 'label' => self::STAGES[$stage], 'done' => $done, 'ready' => $ready && (! $check->non_conformity_id || $visible),
            'review_outdated' => ! $done && $check->followed_up_at !== null,
            'owner_id' => $check->follow_up_owner_id, 'owner' => $check->followUpOwner?->name,
            'due_on' => $check->follow_up_due_on?->toDateString(),
            ...self::deadline($check, $case, $done),
            'mine' => ! $done && ($check->follow_up_owner_id === $reader->id || ($activeCase && ($case->assigned_to_id === $reader->id
                || $actions->contains(fn (VAPNonConformityAction $action): bool => $action->assigned_to_id === $reader->id && $action->was_effective !== true)))),
            'linked' => (bool) $check->non_conformity_id,
            'case_closed' => $case?->status === 'closed',
            ...($detail ? [
                'plan' => $check->follow_up_plan, 'completed_at' => $done ? $check->followed_up_at->toIso8601String() : null,
                'completed_by' => $done ? (collect($check->follow_up_history)->last()['by'] ?? null) : null,
                'history' => collect($check->follow_up_history)->reverse()->map(fn (array $event): array => [
                    ...($visible ? $event : array_diff_key($event, ['case' => true])), 'files' => $check->fileLinks($event['files'] ?? []),
                ])->values()->all(),
            ] : []),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function card(AuditCheck $check, ?VAPNonConformity $case, User $reader, bool $detail = false): ?array
    {
        if (! $case || ! $reader->can('view_occurrences')) {
            return null;
        }

        return [
            ...$case->only(['id', 'nc_number', 'title', 'status', 'severity', 'workflow_revision']),
            'is_verified' => $case->verified_at !== null, 'archived' => $case->trashed(), 'suggested' => ! $check->non_conformity_id,
            'owner' => $case->assigned_to, 'due_on' => $case->due_date?->toDateString(),
            'total' => $case->actions->count(), 'effective' => $case->actions->whereStrict('was_effective', true)->count(),
            'failed' => $case->actions->whereStrict('was_effective', false)->count(),
            ...($detail ? [
                'verified_at' => $case->verified_at?->toIso8601String(), 'closed_at' => $case->closed_at?->toIso8601String(),
                'verification_evidence' => $case->verification_evidence,
                'actions' => $case->actions->map(fn (VAPNonConformityAction $action): array => [
                    ...$action->only(['id', 'corrective_action', 'effectiveness_criterion', 'implementation_evidence', 'evidence']),
                    'stage' => $action->workStage(), 'owner' => $action->assignedTo?->name, 'due_on' => $action->due_at?->toDateString(),
                    'verification_due_on' => $action->verification_due_on?->toDateString(), 'checked_by' => $action->checkedBy?->name,
                    'checked_at' => $action->checked_at?->toIso8601String(),
                ])->values()->all(),
            ] : []),
        ];
    }
}
