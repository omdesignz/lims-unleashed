<?php

namespace App\Actions;

use App\Models\Complaint;
use App\Models\CustomerRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Support\ComplaintNotifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegisterComplaint
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly NonConformityEvidence $evidence,
        private readonly ComplaintNotifier $notifier,
    ) {}

    /** @param array<string,mixed> $data */
    public function manual(User $user, int $lab, array $data): Complaint
    {
        return DB::transaction(function () use ($user, $lab, $data): Complaint {
            $operator = $this->access->operator($user->id, $lab, 'add_occurrences');
            if (isset($data['assigned_to_id'])) {
                $owner = $this->ownership->eligibleUsers($lab)->whereKey($data['assigned_to_id'])->lockForUpdate()->first();
                if (! $owner || ! $owner->can('view_occurrences') || ! $owner->can('edit_occurrences')) {
                    throw ValidationException::withMessages(['assigned_to_id' => 'Escolha um responsável activo com acesso ao tratamento de reclamações.']);
                }
            }

            return $this->create($operator, [...$data, 'lab_id' => $lab, 'received_at' => $data['received_at'] ?? now()]);
        }, 3);
    }

    /** @param array<string,mixed> $data
     * @return array{complaint_submission:string,signature:string}
     */
    public function submission(array $data): array
    {
        $fields = Arr::only($data, ['invitation', 'destination_lab_id', 'title', 'description', 'priority', 'email', 'contact',
            'complaint_category', 'subject_request_id', 'subject_reference', 'expected_outcome']);
        ksort($fields);
        $fields['files'] = array_map(fn (UploadedFile $file): array => [
            $file->getClientOriginalName(), hash_file('sha256', $file->path()),
        ], $data['attachment_files'] ?? []);

        return ['complaint_submission' => $data['complaint_submission'], 'signature' => hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR))];
    }

    /** Look up a retry under the site lock, even when the first submission consumed an invitation.
     *
     * @param  array{complaint_submission:string,signature:string}  $submission
     */
    public function retry(Warehouse $site, array $submission): ?CustomerRequest
    {
        $existing = CustomerRequest::query()->forPortal($site)->contactable()->where('request_type', 'complaint')
            ->where('extra_data->complaint_submission', $submission['complaint_submission'])->lockForUpdate()->first();
        if (! $existing) {
            return null;
        }
        if (($existing->extra_data['signature'] ?? null) !== $submission['signature'] || ! Complaint::query()->forTicket($existing)->exists()) {
            throw ValidationException::withMessages([
                'complaint_submission' => "Este envio já foi registado como {$existing->reference}. Consulte o pedido antes de acrescentar informação.",
            ]);
        }

        return $existing;
    }

    /** Adopt an earlier open portal request without changing its conversation or creating a duplicate. */
    public function existing(User $user, int $lab, int $id): Complaint
    {
        return DB::transaction(function () use ($user, $lab, $id): Complaint {
            $operator = $this->access->operator($user->id, $lab, 'add_occurrences');
            abort_unless($operator->can('view_occurrences') && $operator->can('view_customer_requests'), 403);
            $ticket = CustomerRequest::query()->forLaboratory($lab)->contactable()->where('request_type', 'complaint')
                ->lockForUpdate()->findOrFail($id);
            if ($existing = Complaint::query()->forTicket($ticket)->first()) {
                return $existing;
            }
            abort_unless(in_array($ticket->portal_status, ['pending', 'in_progress'], true), 409);
            $record = $this->portal($ticket->warehouse, $ticket, []);
            $record->record($operator, 'import');

            return $record;
        }, 3);
    }

    /**
     * Called with the site and new service request already locked in the submission transaction.
     *
     * @param  array<string,mixed>  $data
     */
    public function portal(Warehouse $site, CustomerRequest $ticket, array $data): Complaint
    {
        abort_unless($ticket->request_type === 'complaint' && $ticket->warehouse_id === $site->id
            && $ticket->customer_id === $site->customer_id && $site->email_verified_at, 403);
        $origin = null;
        if (isset($data['subject_request_id'])) {
            $origin = CustomerRequest::query()->complaintOrigins($site)->where('lab_id', $ticket->lab_id)
                ->lockForUpdate()->find($data['subject_request_id']);
            if (! $origin) {
                throw ValidationException::withMessages(['subject_request_id' => 'Escolha um pedido deste laboratório e desta conta.']);
            }
        }

        return $this->create($site, [
            ...$ticket->only(['lab_id', 'customer_id', 'warehouse_id', 'title', 'description']),
            ...Arr::only($data, ['subject_reference', 'expected_outcome', 'subject_request_id', 'attachment_files']),
            'category' => $data['complaint_category'] ?? 'other',
            'severity' => $ticket->priority === 'high' ? 'high' : 'medium', 'confidentiality_level' => 'confidential',
            'reported_by_name' => $site->name ?: $site->customer->name, 'reported_by_email' => $ticket->email,
            'received_at' => $ticket->submitted_at ?? $ticket->created_at,
        ], $ticket, $origin);
    }

    /** @param array<string,mixed> $data */
    private function create(User|Warehouse $actor, array $data, ?CustomerRequest $ticket = null, ?CustomerRequest $origin = null): Complaint
    {
        $record = new Complaint([...Arr::except($data, ['attachment_files', 'context_lab_id']), 'status' => 'open']);
        $record->from_portal = $ticket !== null;
        $record->related_request_id = $ticket?->id;
        abort_unless($record->save(), 409);
        $record->reference = 'CMP-'.now()->format('Y').'-'.str_pad((string) $record->id, 6, '0', STR_PAD_LEFT);
        $record->record($actor, 'received', [
            'submitted_category' => $record->category,
            'ticket_reference' => $ticket ? ($ticket->reference ?: 'REQ-'.$ticket->id) : null,
            'origin_reference' => $origin ? ($origin->reference ?: 'REQ-'.$origin->id) : null,
            'review_required' => true,
            'files' => $this->evidence->add($record, $data['attachment_files'] ?? []),
            'shared' => $record->from_portal, 'share_files' => $record->from_portal,
        ]);
        $this->notifier->send($record);

        return $record;
    }
}
