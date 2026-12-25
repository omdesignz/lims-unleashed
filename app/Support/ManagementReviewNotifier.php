<?php

namespace App\Support;

use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;

final class ManagementReviewNotifier
{
    public function __construct(
        private readonly NotificationTemplateService $templates,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    public function meeting(ManagementReview $review, string $event): void
    {
        $ids = match ($event) {
            'approval' => [$review->approved_by_id],
            'returned' => [$review->conducted_by_id, $review->submitted_by_id],
            'completed' => [...($review->participant_ids ?? []), $review->conducted_by_id, $review->submitted_by_id],
            default => [...($review->participant_ids ?? []), $review->conducted_by_id],
        };
        $team = $this->ownership->eligibleUsers($review->lab_id);
        if (in_array($event, ['scheduled', 'completed'], true)) {
            $ids = [...$ids, ...(clone $team)->role('admin')->pluck('id')->all()];
        }
        $recipients = $team->whereKey(array_values(array_unique(array_filter($ids))))->with(['roles.permissions', 'permissions'])->get()
            ->filter(fn (User $member): bool => $member->can('view_occurrences'));

        $this->templates->notify($recipients, 'quality.management_review.'.$event, [
            'lab_id' => $review->lab_id, 'review_id' => $review->id, 'document_number' => $review->reference,
            'review_date' => $review->review_date->format('d/m/Y'), 'document_url' => route('management-reviews.show', $review),
            'issue' => $review->issue, 'revision' => $review->workflow_revision,
        ]);
    }

    public function decision(ManagementReviewDecision $decision, string $operation): void
    {
        if ($operation === 'reassign' && $decision->status === 'implemented') {
            $operation = 'implement';
        }
        $detail = match ($operation) {
            'activate', 'reopen', 'reassign' => 'Acompanhe a execução até '.$decision->due_on->format('d/m/Y').'.',
            'implement' => 'Execução registada. Verifique a eficácia até '.$decision->verify_on->format('d/m/Y').'.',
            'rework' => 'A verificação identificou a necessidade de nova execução.',
            'verify' => 'Eficácia confirmada.',
            'withdraw' => 'A decisão foi revogada.',
            default => null,
        };
        if (! $detail) {
            return;
        }

        $review = $decision->review;
        $ids = $operation === 'implement'
            ? [$review->approved_by_id, $review->conducted_by_id]
            : [$decision->owner_id];
        $recipients = $this->ownership->eligibleUsers($decision->lab_id)
            ->whereKey(array_values(array_unique(array_filter($ids))))->with(['roles.permissions', 'permissions'])->get()
            ->filter(fn (User $member): bool => $member->can('view_occurrences') && ($operation !== 'implement' || $member->can('edit_occurrences')));
        $this->templates->notify($recipients, 'quality.management_review.decision', [
            'lab_id' => $decision->lab_id, 'review_id' => $review->id, 'decision_id' => $decision->id,
            'document_number' => $review->reference.' · '.$decision->reference(), 'document_url' => $decision->url(),
            'detail' => $detail, 'operation' => $operation, 'event_count' => count($decision->events),
        ]);
    }

    /** @param array<string,mixed> $context */
    public function current(User $notifiable, string $key, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $reader = $this->ownership->eligibleUsers($lab)->find($notifiable->id);
        $review = ManagementReview::query()->where('lab_id', $lab)->find($context['review_id'] ?? null);
        if (! $review || ! $reader?->can('view_occurrences')) {
            return false;
        }
        if ($key === 'quality.management_review.decision') {
            $decision = $review->commitments()->where('lab_id', $lab)->find($context['decision_id'] ?? null);
            if (! $decision || ! isset($context['event_count']) || count($decision->events) < $context['event_count']
                || collect($decision->events)->slice($context['event_count'])->contains(fn (array $event): bool => $event['operation'] !== 'note')) {
                return false;
            }

            return $context['operation'] === 'implement'
                ? $reader->can('edit_occurrences') && in_array($reader->id, [$review->approved_by_id, $review->conducted_by_id], true)
                : $decision->owner_id === $reader->id;
        }

        $team = $reader->hasRole('admin') || $review->conducted_by_id === $reader->id || in_array($reader->id, $review->participant_ids ?? [], true);

        return $review->issue === ($context['issue'] ?? null) && match ($key) {
            'quality.management_review.scheduled' => $team && $review->editable() && $review->review_date->format('d/m/Y') === ($context['review_date'] ?? null),
            'quality.management_review.completed' => ($team || $reader->id === $review->submitted_by_id) && $review->status === 'completed',
            'quality.management_review.approval' => $review->pendingApproval() && $review->approved_by_id === $reader->id
                && $reader->can('edit_occurrences') && $review->workflow_revision === ($context['revision'] ?? null),
            'quality.management_review.returned' => $review->editable() && $review->workflow_revision === ($context['revision'] ?? null) && in_array($reader->id, [$review->conducted_by_id, $review->submitted_by_id], true),
            default => false,
        };
    }
}
