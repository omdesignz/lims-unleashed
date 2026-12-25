<?php

namespace App\Support;

use App\Models\CompetencePlan;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;

final class CompetenceNotifier
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly NotificationTemplateService $templates) {}

    public function send(CompetencePlan $plan, User $actor): void
    {
        $event = collect($plan->events)->last()['operation'] ?? null;
        $ids = match ($event) {
            'plan' => [$plan->trainer_id, $plan->user_id],
            'complete', 'reschedule' => [$plan->assessor_id],
            'assess' => [$plan->created_by_id, $plan->user_id],
            'return', 'authorize', 'cancel', 'suspend', 'resume', 'withdraw', 'documents', 'review' => [$plan->user_id],
            default => [],
        };
        if (! $ids) {
            return;
        }
        $targets = $this->ownership->eligibleUsers($plan->lab_id)->whereKey(array_unique($ids))->whereKeyNot($actor->id)->get();
        if ($targets->isEmpty()) {
            return;
        }

        $this->templates->notify($targets, 'quality.competence.assigned', [
            'lab_id' => $plan->lab_id, 'plan_id' => $plan->id, 'status' => $plan->status, 'cycle' => $plan->cycle,
            'assignment' => count($plan->events),
            'document_number' => $plan->reference(), 'document_url' => $plan->url(),
            'detail' => match ($plan->status) {
                'planned' => 'Formação marcada para '.$plan->scheduled_on->format('d/m/Y').'.',
                'trained' => 'Avalie a competência até '.$plan->due_on->format('d/m/Y').'.',
                'passed' => 'Avaliação favorável. Falta a decisão de autorização.',
                'identified' => 'Reveja o plano de formação e os passos seguintes.',
                default => CompetencePlan::STAGES[$plan->status].'. Consulte a decisão.',
            },
        ]);
    }

    /** @param array<string,mixed> $context */
    public function current(User $recipient, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $actor = $this->ownership->eligibleUsers($lab)->find($recipient->id);
        $plan = $actor ? CompetencePlan::query()->visibleTo($actor, $lab)->find($context['plan_id'] ?? null) : null;

        return $plan && $plan->cycle === ($context['cycle'] ?? null) && $plan->status === ($context['status'] ?? null)
            && $this->stillAssigned($plan, $context['assignment'] ?? 0)
            && in_array($actor->id, [$plan->user_id, $plan->created_by_id, $plan->trainer_id, $plan->assessor_id], true);
    }

    private function stillAssigned(CompetencePlan $plan, int $sequence): bool
    {
        if ($sequence < 1 || $sequence > count($plan->events)) {
            return false;
        }

        return ! collect($plan->events)->slice($sequence)->contains(
            fn (array $event): bool => ! in_array($event['operation'], ['link', 'unlink', 'distribute'], true)
        );
    }
}
