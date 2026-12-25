<?php

namespace App\Services;

use App\Models\Complaint;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestMessage;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ComplaintConversation
{
    /** A dossier only has a public side when it came through the exact site, account and laboratory. */
    public function ticket(Complaint $complaint, bool $writing = false): ?CustomerRequest
    {
        if (! $complaint->from_portal || ! $complaint->related_request_id) {
            return null;
        }
        $query = CustomerRequest::query()->where('request_type', 'complaint')->where('lab_id', $complaint->lab_id)
            ->where('customer_id', $complaint->customer_id)->where('warehouse_id', $complaint->warehouse_id)->contactable();
        if ($writing) {
            $query->lockForUpdate();
        }

        return $query->find($complaint->related_request_id);
    }

    /** @return list<array{ticket_id:int,reference:string,title:string,status:string}> */
    public function about(CustomerRequest $ticket): array
    {
        if ($ticket->isComplaint()) {
            return [];
        }

        return $this->aboutRequests(collect([$ticket]))->get($ticket->id, []);
    }

    /**
     * @param  Collection<int,CustomerRequest>  $tickets  Requests from one site and laboratory.
     * @return list<array<string,mixed>>
     */
    public function origins(Collection $tickets): array
    {
        $related = $this->aboutRequests($tickets);

        return $tickets->map(fn (CustomerRequest $item): array => [
            ...$item->only(['id', 'reference', 'title']),
            'submitted_at' => ($item->submitted_at ?? $item->created_at)?->toIso8601String(),
            'active_complaint' => collect($related->get($item->id, []))->firstWhere('status', '!=', 'closed'),
        ])->values()->all();
    }

    /** @param Collection<int,CustomerRequest> $tickets */
    private function aboutRequests(Collection $tickets): Collection
    {
        $ticket = $tickets->first();
        if (! $ticket) {
            return collect();
        }

        return Complaint::query()->whereIntegerInRaw('subject_request_id', $tickets->pluck('id'))->where('from_portal', true)
            ->where('lab_id', $ticket->lab_id)->where('warehouse_id', $ticket->warehouse_id)->where('customer_id', $ticket->customer_id)
            ->whereHas('relatedRequest', fn (Builder $other): Builder => $other->where('request_type', 'complaint')
                ->where('lab_id', $ticket->lab_id)->where('warehouse_id', $ticket->warehouse_id)->where('customer_id', $ticket->customer_id))
            ->latest('id')->get(['id', 'subject_request_id', 'related_request_id', 'reference', 'title', 'status'])->groupBy('subject_request_id')
            ->map(fn (Collection $items): array => $items->map(fn (Complaint $case): array => [
                'ticket_id' => $case->related_request_id, 'reference' => $case->reference(), 'title' => $case->title, 'status' => $case->status,
            ])->all());
    }

    /** @param list<int> $seen */
    public function read(CustomerRequest $ticket, bool $portal, array $seen): void
    {
        if ($seen) {
            $ticket->messages()->unreadFor($portal)->whereKey($seen)->update(['read_at' => now()]);
        }
    }

    public function publish(Complaint $record, User|Warehouse $actor, string $body): int
    {
        $ticket = $this->ticket($record, true);
        if (! $ticket) {
            throw ValidationException::withMessages(['operation' => 'A conta de origem já não está disponível. Confirme a ligação do cliente ao portal.']);
        }
        $message = new CustomerRequestMessage(['body' => $body, 'staff_id' => $actor instanceof User ? $actor->id : null]);
        abort_unless($ticket->messages()->save($message), 409);
        $ticket->status = match ($record->status) {
            'open' => 'pending', 'closed' => 'completed', default => 'in_progress',
        };
        $ticket->answered = $record->status === 'closed';
        $ticket->resolved_at = $record->closed_at;
        $ticket->updated_at = now();
        abort_unless($ticket->save(), 409);

        return $message->id;
    }

    /** @return array<string,mixed> */
    public function progress(Complaint $record, bool $portal, bool $includeFiles = true): array
    {
        $answered = in_array($record->status, ['resolved', 'closed'], true);
        $events = collect($record->events);
        $submission = $events->firstWhere('operation', 'received');
        $approval = $answered ? $events->last(fn (array $event): bool => $event['operation'] === 'approve') : null;
        $origin = $record->subject_request_id ? CustomerRequest::query()->where('lab_id', $record->lab_id)
            ->where('customer_id', $record->customer_id)->where('warehouse_id', $record->warehouse_id)
            ->find($record->subject_request_id, ['id', 'reference']) : null;
        $reference = $submission['origin_reference'] ?? $origin?->reference;

        return [
            'reference' => $record->reference(), 'status' => $record->status,
            'category' => Complaint::CATEGORIES[$submission['submitted_category'] ?? $record->category] ?? null,
            'subject_reference' => $record->subject_reference, 'subject' => $reference ? ['id' => $origin?->id, 'reference' => $reference] : null,
            'expected_outcome' => $record->expected_outcome, 'revision' => $record->conversationRevision(),
            'acknowledged_at' => $record->acknowledged_at?->toIso8601String(),
            'response_due_on' => $record->response_due_on?->toDateString(),
            'awaiting_customer' => $record->awaiting_customer_since !== null,
            'response' => $answered ? $record->response : null,
            'response_files' => $includeFiles && ($approval['share_files'] ?? false) ? $this->files($record, $approval['files'] ?? [], $portal) : [],
            'resolved_at' => $record->resolved_at?->toIso8601String(),
            'feedback' => $record->feedback, 'feedback_at' => $record->feedback_at?->toIso8601String(),
            'follow_up_on' => $answered ? $record->follow_up_on?->toDateString() : null,
            'closed_at' => $record->closed_at?->toIso8601String(),
            'files' => $includeFiles && ($submission['share_files'] ?? false) ? $this->files($record, $submission['files'] ?? [], $portal) : [],
        ];
    }

    /**
     * @param  Collection<int, CustomerRequestMessage>  $messages
     * @return list<array<string,mixed>>
     */
    public function messages(Collection $messages, bool $portal, ?Complaint $record = null, bool $includeFiles = true): array
    {
        $events = collect($record?->events)->where('shared', true)->whereNotNull('message_id')->keyBy('message_id');

        return $messages->map(function (CustomerRequestMessage $message) use ($events, $portal, $record, $includeFiles): array {
            $event = $events->get($message->id);

            return [
                'id' => $message->id, 'body' => $message->body, 'from_lab' => $message->staff_id !== null,
                'created_at' => $message->created_at, 'unread' => ! $message->read_at && ($message->staff_id !== null) === $portal,
                ...($record ? [
                    'kind' => $event['operation'] ?? null, 'files' => $includeFiles && ($event['share_files'] ?? false) ? $this->files($record, $event['files'] ?? [], $portal) : [],
                ] : []),
            ];
        })->values()->all();
    }

    /**
     * @param  list<array<string,mixed>>  $files
     * @return list<array<string,mixed>>
     */
    public function files(Complaint $record, array $files, bool $portal = false): array
    {
        return array_map(fn (array $file): array => [
            ...Arr::only($file, ['name', 'size']),
            'url' => $portal ? route('portal.requests.complaint.file', [$record->related_request_id, $file['id']])
                : route('complaints.file', [$record->id, $file['id']]),
        ], $files);
    }
}
