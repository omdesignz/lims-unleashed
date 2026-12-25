<?php

namespace App\Notifications;

use App\Models\InternalAudit;
use App\Models\Rating;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Services\CorrectiveActionPlan;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ProposalNotificationOwnership;
use App\Services\RatingLaboratoryAccess;
use App\Services\SharedDocumentDeliveryAccess;
use App\Support\CompetenceNotifier;
use App\Support\ComplaintNotifier;
use App\Support\DocumentControlNotifier;
use App\Support\ImprovementNotifier;
use App\Support\InventoryBroadcast;
use App\Support\LiveNotificationWindow;
use App\Support\ManagementReviewNotifier;
use App\Support\QualityObjectiveNotifier;
use App\Support\QualityRiskNotifier;
use App\Support\SupplierAssessmentNotifier;
use App\Support\WhiteLabelMessageDefaults;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OperationalNotification extends Notification implements ShouldQueue
{
    use Queueable, QueuesInboxDelivery;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public readonly array $payload)
    {
        $this->afterCommit();
        $this->onQueue('notifications');
    }

    /**
     * @return array<int, string>
     */
    public function deliveryChannels(object $notifiable): array
    {
        $channels = $this->payload['channels'] ?? ['database', 'broadcast'];

        if (str_starts_with((string) ($this->payload['key'] ?? ''), 'lab.')
            || array_key_exists('lab_id', $this->payload['context'] ?? [])) {
            $channels = array_map(fn (string $channel): string => $channel === 'broadcast' ? LaboratoryBroadcastChannel::class : $channel, $channels);
        }

        return $channels;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $context = $this->payload['context'] ?? [];
        if (array_key_exists('lab_id', $context)) {
            $labId = filter_var($context['lab_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! $labId || ! VAPLab::query()->whereKey($labId)->exists()) {
                return false;
            }
            if ($notifiable instanceof User
                && ! app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->whereKey($notifiable->getKey())->exists()) {
                return false;
            }
        }

        $key = (string) ($this->payload['key'] ?? '');
        if (in_array($key, ['documents.shared', 'documents.share_failed', 'documents.share_uncertain'], true)) {
            return $notifiable instanceof User && app(SharedDocumentDeliveryAccess::class)->canReceive($notifiable, $context);
        }
        if (str_starts_with($key, 'commercial.proposal.')) {
            $ownership = app(ProposalNotificationOwnership::class);
            $proposal = $ownership->resolve($context);

            return $proposal && $ownership->canReceive($notifiable, $proposal);
        }
        if ($key === 'quality.rating.reply') {
            if (! $notifiable instanceof Warehouse || empty($labId)) {
                return false;
            }
            $site = Warehouse::query()->whereNotNull('email_verified_at')->whereHas('customer')->find($notifiable->getKey());
            $record = $site ? app(RatingLaboratoryAccess::class)->responses($site)->where('lab_id', $labId)
                ->where('follow_up_status', 'waiting')->find($context['rating_id'] ?? null) : null;

            return $record && isset($context['revision'])
                && (collect($record->follow_up_events)->where('operation', 'reply')->last()['revision'] ?? null) === $context['revision'];
        }
        if ($key === 'quality.rating.follow_up') {
            $record = ! empty($labId) ? Rating::query()->customers($labId)->whereIn('follow_up_status', Rating::PENDING)->find($context['rating_id'] ?? null) : null;
            if (! $record || ! $notifiable instanceof User || ! isset($context['revision'])) {
                return false;
            }
            $current = collect($record->follow_up_events)->last(fn (array $event): bool => $event['operation'] !== 'note');
            if (($current['revision'] ?? 0) !== $context['revision']) {
                return false;
            }

            $members = app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId);
            $member = $members->clone()->find($notifiable->getKey());
            if (! $member?->can('view_ratings') || ($context['revision'] > 0 && ! $member->can('edit_ratings'))) {
                return false;
            }
            if (! $record->owner_id || $record->owner_id === $member->id) {
                return true;
            }
            $owner = $members->find($record->owner_id);

            return ! $owner?->can('view_ratings') || ! $owner->can('edit_ratings');
        }
        if ($key === 'quality.rating.requested') {
            if (! $notifiable instanceof Warehouse) {
                return false;
            }
            try {
                return app(RatingLaboratoryAccess::class)->pendingInvitations((int) $notifiable->getKey())
                    ->where('lab_id', $labId ?? null)->where('invitation', data_get($this->payload, 'context.invitation'))->exists();
            } catch (ModelNotFoundException) {
                return false;
            }
        }
        if ($key === 'quality.rating.received') {
            $labId = filter_var(data_get($this->payload, 'context.lab_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if (! $labId || ! $notifiable instanceof User) {
                return false;
            }

            return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->find($notifiable->getKey())?->can('view_ratings') ?? false;
        }
        if (str_starts_with($key, 'quality.complaint.') && isset($context['complaint_id'])) {
            return app(ComplaintNotifier::class)->current($notifiable, $key, $context);
        }
        if (in_array($key, ['documents.controlled_file.action', 'documents.controlled_file.review_requested'], true) && isset($context['file_id'])) {
            return $notifiable instanceof User && app(DocumentControlNotifier::class)->current($notifiable, $context);
        }
        if ($key === 'quality.competence.assigned') {
            return $notifiable instanceof User && app(CompetenceNotifier::class)->current($notifiable, $context);
        }
        if (in_array($key, ['inventory.order.updated', 'inventory.order.delivered', 'inventory.stock.updated', 'inventory.reagent.consumed', 'inventory.low_stock'], true)) {
            $permission = str_starts_with($key, 'inventory.order.') ? 'view_iorders' : 'view_inventory';

            return $notifiable instanceof User && ! empty($labId)
                && InventoryBroadcast::permitted($labId, $notifiable->getKey(), $permission);
        }
        if ($key === 'inventory.supplier_deviation') {
            return $notifiable instanceof User && app(SupplierAssessmentNotifier::class)->currentDeviation($notifiable, $context);
        }
        if ($key === 'inventory.supplier_assessment' && isset($context['assessment_id'])) {
            return $notifiable instanceof User && app(SupplierAssessmentNotifier::class)->current($notifiable, $context);
        }
        if ($key === 'quality.improvement.assigned') {
            return $notifiable instanceof User && app(ImprovementNotifier::class)->current($notifiable, $context);
        }
        if ($key === 'quality.objective.assigned') {
            return $notifiable instanceof User && app(QualityObjectiveNotifier::class)->current($notifiable, $context);
        }
        if ($key === 'quality.risk.assigned') {
            return $notifiable instanceof User && app(QualityRiskNotifier::class)->current($notifiable, $context);
        }
        if (str_starts_with($key, 'quality.management_review.') && isset($context['review_id'])) {
            return $notifiable instanceof User && app(ManagementReviewNotifier::class)->current($notifiable, $key, $context);
        }
        if (str_starts_with($key, 'quality.audit.')) {
            if (! isset($labId) || ! $notifiable instanceof User) {
                return false;
            }
            $recipient = app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->find($notifiable->getKey());
            $audit = InternalAudit::query()->where('lab_id', $labId)->find($context['audit_id'] ?? null);
            if (! $recipient?->canAny(InternalAudit::READ) || ! $audit || $audit->status === InternalAudit::CANCELLED) {
                return false;
            }
            if ($key === 'quality.audit.scheduled') {
                return in_array($recipient->id, $audit->teamIds(), true) && in_array($audit->status, InternalAudit::OPEN, true)
                    && $audit->planned_from->toDateString() === ($context['starts'] ?? null) && $audit->planned_until->toDateString() === ($context['ends'] ?? null);
            }
            $check = $audit->checks()->where('lab_id', $labId)->find($context['check_id'] ?? null);

            return $check && $check->isFinding() && ($check->follow_up_owner_id ?? $audit->lead_auditor_id) === $recipient->id
                && $check->revision() === ($context['check_revision'] ?? null)
                && (! isset($context['case_revision']) || ($recipient->can('view_occurrences') && $check->nonConformity()->where('lab_id', $labId)->value('workflow_revision') === $context['case_revision']));
        }
        if (str_starts_with($key, 'quality.nonconformity.')) {
            $labId = filter_var(data_get($this->payload, 'context.lab_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            $recipient = $labId && $notifiable instanceof User
                ? app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->find($notifiable->getKey()) : null;

            return $recipient?->can('view_occurrences')
                && (! isset($context['handoff']) || app(CorrectiveActionPlan::class)->canReceiveHandoff($recipient, $context));
        }
        if (! str_starts_with((string) ($this->payload['key'] ?? ''), 'lab.')) {
            return true;
        }

        $ownership = app(LaboratoryWorkflowOwnership::class);
        $entry = $ownership->resolve($this->payload['context'] ?? []);

        return $entry && $ownership->canReceive($notifiable, $entry);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $defaults = WhiteLabelMessageDefaults::current();
        $mail = (new MailMessage)
            ->subject($this->payload['email_subject'] ?? $this->payload['title'])
            ->greeting($defaults->mailGreeting())
            ->line($this->payload['email_message'] ?? $this->payload['message']);

        if (filled($this->payload['action_url'] ?? null)) {
            $mail->action($this->payload['action_label'] ?: 'Abrir plataforma', $this->payload['action_url']);
        }

        return $mail
            ->line($defaults->notificationEmailOutro())
            ->salutation($defaults->salutationWithSignature());
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->databasePayload();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return $this->queueBroadcast($notifiable);
    }

    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($notifiable instanceof User && in_array($channel, ['broadcast', LaboratoryBroadcastChannel::class], true)
            && ! in_array('database', $this->payload['channels'] ?? ['database'], true)) {
            app(LiveNotificationWindow::class)->remember($notifiable, $this);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->databasePayload();
    }

    /**
     * @return array<string, mixed>
     */
    private function databasePayload(): array
    {
        $channels = $this->payload['channels'] ?? ['database', 'broadcast'];

        return collect($this->payload)->only([
            'key', 'category', 'priority', 'title', 'message', 'action_label', 'action_url', 'sender_id', 'sender_name', 'context',
        ])->all() + [
            'realtime' => in_array('broadcast', $channels, true),
            'stored' => in_array('database', $channels, true),
        ];
    }
}
