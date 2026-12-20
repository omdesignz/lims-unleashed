<?php

namespace App\Actions;

use App\Models\VAPProposal;
use App\Services\ProposalNotificationOwnership;
use App\Services\ProposalStaffAccess;
use App\Support\ProposalPipeline;
use App\Support\ProposalWorkflowNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class RemindProposalCustomer
{
    public function __construct(
        private readonly ProposalStaffAccess $access,
        private readonly ProposalNotificationOwnership $ownership,
        private readonly ProposalWorkflowNotifier $notifier
    ) {}

    /** Asks the customer again for a decision on a proposal already sent, at most once a day. */
    public function execute(int $labId, int $userId, VAPProposal $snapshot): VAPProposal
    {
        return DB::transaction(function () use ($labId, $userId, $snapshot): VAPProposal {
            ['proposal' => $proposal, 'operator' => $operator] = $this->access->lock($labId, $userId, $snapshot, 'edit_proposals');
            abort_unless(in_array($proposal->status, ProposalPipeline::WAITING, true) && ! $proposal->isExpired(), 409,
                'Só é possível lembrar o cliente de uma proposta enviada, ainda válida e sem decisão.');
            abort_unless(filled($proposal->unique_hash) && $proposal->warehouse_id, 409, 'A proposta não tem um destinatário válido.');
            if ($proposal->activitiesAsSubject()->whereIn('description', ['sent', 'reminded'])->where('created_at', '>=', today())->exists()) {
                throw ValidationException::withMessages(['reminder' => 'O cliente já foi contactado hoje sobre esta proposta.']);
            }
            $audit = activity()->performedOn($proposal)->causedBy($operator)->log('reminded');
            abort_unless($audit?->exists, 409, 'Não foi possível registar o histórico do lembrete.');
            $context = $this->ownership->context($proposal);
            DB::afterCommit(function () use ($context): void {
                try {
                    $current = $this->ownership->resolve($context);
                    if ($current && in_array($current->status, ProposalPipeline::WAITING, true)) {
                        $this->notifier->notifyReminder($current);
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

            return $proposal;
        }, 3);
    }
}
