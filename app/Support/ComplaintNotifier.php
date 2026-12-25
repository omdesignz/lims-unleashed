<?php

namespace App\Support;

use App\Models\Complaint;
use App\Models\CustomerRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LaboratoryWorkflowOwnership;

final class ComplaintNotifier
{
    private const UPDATES = [
        'acknowledge' => 'Recepção confirmada. Investigue a reclamação.',
        'assign' => 'Reveja a atribuição e o prazo da resposta.',
        'propose' => 'A resposta proposta aguarda a sua revisão.',
        'return' => 'A resposta foi devolvida para revisão.',
        'approve' => 'Resposta comunicada. Acompanhe o resultado com o cliente.',
        'comment' => 'O cliente acrescentou informação à reclamação.',
        'accept' => 'O cliente aceitou a resposta. Confirme se pode encerrar.',
        'dispute' => 'O cliente pediu nova análise da reclamação.',
        'reopen' => 'A reclamação foi reaberta para investigação.',
    ];

    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly NotificationTemplateService $templates) {}

    public function send(Complaint $complaint): void
    {
        $event = collect($complaint->events)->last();
        $operation = $event['operation'];
        $base = [
            'lab_id' => $complaint->lab_id, 'complaint_id' => $complaint->id, 'document_number' => $complaint->reference(),
            'revision' => $complaint->workflow_revision, 'operation' => $operation,
        ];
        if (isset($event['message_id']) && ! $event['customer'] && $complaint->warehouse) {
            $this->templates->notify([$complaint->warehouse], 'quality.complaint.portal', [
                ...$base, 'message_id' => $event['message_id'], 'document_url' => route('portal.requests.conversation', $complaint->related_request_id),
            ]);
        }
        if ($operation !== 'received' && ! isset(self::UPDATES[$operation])) {
            return;
        }

        $users = $this->ownership->eligibleUsers($complaint->lab_id)->with(['permissions', 'roles.permissions'])->get()
            ->filter(fn (User $user): bool => $this->recipient($user, $complaint, $operation));
        if ($users->isNotEmpty()) {
            $this->templates->notify($users, $operation === 'received' ? 'quality.complaint.created' : 'quality.complaint.assigned', [
                ...$base, 'document_url' => route('complaints.show', $complaint),
                'severity' => ['critical' => 'crítica', 'high' => 'alta', 'medium' => 'média', 'low' => 'baixa'][$complaint->severity],
                'detail' => self::UPDATES[$operation] ?? null,
            ]);
        }
    }

    private function recipient(User $reader, Complaint $complaint, string $operation): bool
    {
        if (! $reader->can('view_occurrences')) {
            return false;
        }
        if ($operation === 'propose') {
            return $reader->id === $complaint->reviewer_id && $reader->can('edit_occurrences');
        }

        return $reader->id === $complaint->assigned_to_id
            || ($operation === 'received' && $reader->hasRole('admin'))
            || (! $complaint->assigned_to_id && $reader->can('edit_occurrences'));
    }

    /** @param array<string,mixed> $context */
    public function current(object $recipient, string $key, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $complaint = Complaint::query()->where('lab_id', $lab)->find($context['complaint_id']);
        if (! $complaint || ! isset($context['operation'], $context['revision'])) {
            return false;
        }
        if ($key === 'quality.complaint.portal') {
            if (! $recipient instanceof Warehouse || $recipient->id !== $complaint->warehouse_id || ! $complaint->from_portal) {
                return false;
            }
            $ticket = CustomerRequest::query()->contactable()->where('lab_id', $lab)->where('customer_id', $complaint->customer_id)
                ->where('warehouse_id', $recipient->id)->where('request_type', 'complaint')->find($complaint->related_request_id);

            return $ticket && $ticket->messages()->unreadFor(true)->whereKey($context['message_id'] ?? 0)->exists();
        }
        $user = $recipient instanceof User ? $this->ownership->eligibleUsers($lab)->find($recipient->id) : null;

        return $user && $complaint->status !== 'closed' && $this->recipient($user, $complaint, $context['operation'])
            && ! collect($complaint->events)->where('revision', '>', $context['revision'])
                ->whereIn('operation', [...array_keys(self::UPDATES), 'close'])->count();
    }
}
