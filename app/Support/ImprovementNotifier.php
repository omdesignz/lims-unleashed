<?php

namespace App\Support;

use App\Models\QualityImprovement;
use App\Models\User;
use App\Services\ImprovementSources;
use App\Services\LaboratoryWorkflowOwnership;

final class ImprovementNotifier
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly NotificationTemplateService $templates) {}

    public function send(QualityImprovement $item): void
    {
        $event = collect($item->events)->last();
        $roles = match ($event['operation']) {
            'propose', 'edit', 'reopen', 'revise' => ['decide'],
            'plan', 'reassign' => ['execute'],
            'complete' => $event['last'] ? ['review'] : [],
            'reschedule' => $item->implemented_at ? ['review'] : [],
            'verify' => $item->status === 'rework' ? ['decide', 'owner'] : ['owner'],
            'dismiss' => ['owner'],
            default => [],
        };
        if (! $roles) {
            return;
        }
        $actions = $item->actions()->where('lab_id', $item->lab_id)->where('cycle', $item->cycle)
            ->when($event['operation'] === 'reassign', fn ($query) => $query->whereKey($event['action_id']))
            ->whereNull('completed_at')->get();
        $types = $item->accessTypes([]);
        $sent = [];
        foreach ($roles as $role) {
            $ids = match ($role) {
                'owner' => [$item->owner_id, $item->created_by_id],
                'execute' => $actions->pluck('owner_id')->all(),
                'review' => [$item->reviewer_id],
                default => null,
            };
            $recipients = $this->ownership->eligibleUsers($item->lab_id)->when($ids !== null, fn ($query) => $query->whereKey(array_filter($ids)))
                ->with(['permissions', 'roles.permissions'])->get()
                ->filter(fn (User $candidate): bool => ! in_array($candidate->id, $sent, true)
                    && ($role === 'decide' ? $candidate->can(QualityImprovement::MANAGE) : $candidate->canAny(QualityImprovement::READ))
                    && ! array_diff($types, array_keys(ImprovementSources::available($candidate))));
            if ($recipients->isEmpty()) {
                continue;
            }
            $sent = [...$sent, ...$recipients->modelKeys()];
            $this->templates->notify($recipients->values(), 'quality.improvement.assigned', [
                'lab_id' => $item->lab_id, 'improvement_id' => $item->id, 'cycle' => $item->cycle,
                'revision' => $item->workflow_revision, 'role' => $role, 'status' => $item->status,
                'document_number' => $item->reference(), 'document_url' => $item->url(),
                'detail' => match ($role) {
                    'decide' => ($item->status === 'rework' ? 'Reveja o plano' : 'Avalie a proposta').' até '.$item->decide_by->format('d/m/Y').'.',
                    'execute' => 'Consulte as acções a seu cargo e registe a execução.',
                    'review' => 'Todas as acções foram executadas. Verifique a eficácia em '.$item->verify_on->format('d/m/Y').'.',
                    default => QualityImprovement::STAGES[$item->status].'. Consulte a decisão.',
                },
            ]);
        }
    }

    /** @param array<string,mixed> $context */
    public function current(User $notifiable, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $actor = $this->ownership->eligibleUsers($lab)->find($notifiable->id);
        $item = $actor ? ImprovementSources::visible($actor, $lab)->find($context['improvement_id'] ?? null) : null;
        if (! $item || $item->cycle !== ($context['cycle'] ?? null) || $item->status !== ($context['status'] ?? null)) {
            return false;
        }
        $later = collect($item->events)->where('revision', '>', $context['revision'] ?? 0);

        return match ($context['role'] ?? '') {
            'decide' => $actor->can(QualityImprovement::MANAGE) && $later->whereIn('operation', ['edit', 'reopen', 'revise'])->isEmpty(),
            'execute' => $item->actions()->where('lab_id', $lab)->where('owner_id', $actor->id)->where('cycle', $item->cycle)
                ->whereNull('completed_at')->whereNotIn('id', $later->where('operation', 'reassign')->pluck('action_id'))->exists(),
            'review' => $item->reviewer_id === $actor->id && ! $later->contains('operation', 'reschedule'),
            'owner' => in_array($actor->id, [$item->owner_id, $item->created_by_id], true) && ! $later->contains('operation', 'reopen'),
            default => false,
        };
    }
}
