<?php

namespace App\Actions;

use App\Models\Complaint;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\PortalServiceInvitation;
use App\Models\Rating;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Services\AnalysisCatalogue;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\PortalServiceDestinations;
use App\Services\RatingLaboratoryAccess;
use App\Support\NotificationTemplateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubmitPortalServiceRequest
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly AnalysisCatalogue $catalogue,
        private readonly NotificationTemplateService $notifications,
        private readonly PortalServiceDestinations $destinations,
        private readonly RegisterComplaint $complaints,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(int $warehouseId, array $data): CustomerRequest
    {
        $submission = $data['request_type'] === 'complaint' && isset($data['complaint_submission'])
            ? $this->complaints->submission($data) : null;

        return DB::transaction(function () use ($warehouseId, $data, $submission): CustomerRequest {
            $recipient = Warehouse::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($warehouseId);
            abort_unless(Customer::query()->lockForUpdate()->find($recipient->customer_id), 403);
            if ($submission && ($existing = $this->complaints->retry($recipient, $submission))) {
                return $existing;
            }
            $invitation = null;
            if (filled($data['invitation'] ?? null)) {
                $invitation = PortalServiceInvitation::query()->availableTo($recipient)
                    ->where('token', $data['invitation'])->lockForUpdate()->first();
                if (! $invitation || ! VAPLab::query()->lockForUpdate()->find($invitation->lab_id)) {
                    throw ValidationException::withMessages(['invitation' => 'Seleccione um convite válido emitido pelo laboratório para esta conta.']);
                }
                $laboratoryId = $invitation->lab_id;
            } else {
                $laboratoryId = $this->destinations->resolve($recipient, (int) ($data['destination_lab_id'] ?? 0))->id;
            }
            if ($data['request_type'] === 'analysis_request') {
                $data['details'] = $this->catalogue->submission($data['details']);
            }

            $record = $this->ticket($recipient, $laboratoryId, $data, $submission);
            if ($invitation) {
                abort_unless($invitation->update(['customer_request_id' => $record->id, 'consumed_at' => now()]), 409);
            }
            if ($record->request_type === 'complaint') {
                $this->complaints->portal($recipient, $record, $data);

                return $record;
            }
            DB::afterCommit(function () use ($record, $recipient): void {
                $recipients = $this->ownership->eligibleUsers((int) $record->lab_id)->get()
                    ->filter(fn ($user): bool => $user->can('view_customer_requests'));
                $this->notifications->notify($recipients, 'commercial.portal_request.created', [
                    'lab_id' => $record->lab_id, 'customer_name' => $recipient->name,
                    'document_number' => $record->reference, 'request_type' => $record->request_type,
                    'document_url' => route('customerrequests.index'),
                ]);
            });

            return $record;
        }, 3);
    }

    /** The locked survey is the authority for the destination, including for a first-time customer.
     *
     * @param  array<string,mixed>  $data
     */
    public function complaintForRating(Warehouse $site, Rating $rating, array $data): Complaint
    {
        abort_unless(DB::transactionLevel() && ! $rating->complaint_id &&
            app(RatingLaboratoryAccess::class)->responses($site)->whereKey($rating->id)->where('lab_id', $rating->lab_id)->whereNull('complaint_id')->exists(), 403);
        $ticket = $this->ticket($site, $rating->lab_id, [
            'title' => $data['title'], 'request_type' => 'complaint', 'description' => $data['body'],
            'contact' => $data['contact'], 'email' => $site->email,
        ]);

        return $this->complaints->portal($site, $ticket, [
            'subject_request_id' => $rating->rateable_type === 'customer_request' ? $rating->rateable_id : null,
            'subject_reference' => $rating->reference(), 'complaint_category' => $data['complaint_category'],
            'expected_outcome' => $data['expected_outcome'] ?? null, 'attachment_files' => $data['attachment_files'] ?? [],
        ]);
    }

    /** @param array<string,mixed> $data
     * @param  array<string,mixed>|null  $submission
     */
    private function ticket(Warehouse $recipient, int $laboratoryId, array $data, ?array $submission = null): CustomerRequest
    {
        $record = new CustomerRequest([
            'lab_id' => $laboratoryId, 'warehouse_id' => $recipient->id, 'customer_id' => $recipient->customer_id,
            'category_id' => $data['category_id'] ?? null, 'title' => $data['title'], 'request_type' => $data['request_type'],
            'status' => 'pending', 'priority' => $data['priority'] ?? 'normal', 'preferred_date' => $data['preferred_date'] ?? null,
            'submitted_at' => now(), 'description' => $data['description'], 'contact' => $data['contact'], 'email' => $data['email'],
            'answered' => false, 'extra_data' => $data['request_type'] === 'complaint' ? $submission ?? [] : $data['details'] ?? [],
        ]);
        abort_unless($record->save(), 409);
        abort_unless($record->update(['reference' => 'REQ-'.now()->format('Y').'-'.str_pad((string) $record->id, 6, '0', STR_PAD_LEFT)]), 409);

        return $record;
    }
}
