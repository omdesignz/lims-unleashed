<?php

namespace App\Actions;

use App\Models\Customer;
use App\Models\Rating;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\RatingLaboratoryAccess;
use App\Services\SatisfactionRegister;
use App\Support\QualityModuleNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordRatingFollowUp
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly RatingLaboratoryAccess $ratings,
        private readonly SatisfactionRegister $register,
        private readonly SubmitPortalServiceRequest $requests,
        private readonly QualityModuleNotifier $notifier,
    ) {}

    /** @param array<string,mixed> $data */
    public function staff(User $user, int $lab, int $id, array $data): void
    {
        DB::transaction(function () use ($user, $lab, $id, $data): void {
            $actor = $this->access->operator($user->id, $lab, 'edit_ratings');
            abort_unless($actor->can('view_ratings'), 403);
            $record = Rating::query()->customers($lab)->lockForUpdate()->findOrFail($id);
            $operation = $data['operation'];
            $this->checkRevision($record, $data['revision']);
            $allowed = match ($record->follow_up_status) {
                'closed' => ['reopen'],
                'logged', 'open' => ['assign', 'link'],
                'active' => ['assign', 'note', 'reply', 'link'],
                'escalated' => ['assign', 'note', 'close'],
                default => ['assign', 'note', 'reply', 'link', 'close'],
            };
            if (! in_array($operation, $allowed, true)) {
                throw ValidationException::withMessages(['operation' => 'Escolha uma acção disponível nesta fase.']);
            }
            $context = ['note' => $data['note'] ?? null];
            if ($operation === 'assign') {
                $owner = $this->ownership->eligibleUsers($lab)->lockForUpdate()->find($data['owner_id']);
                if (! $owner || ! $owner->can('view_ratings') || ! $owner->can('edit_ratings')) {
                    throw ValidationException::withMessages(['owner_id' => 'Escolha um responsável activo com acesso ao seguimento neste laboratório.']);
                }
                $original = $record->due_on?->toDateString();
                if ($record->follow_up_status === 'waiting' && $data['due_on'] < $original) {
                    throw ValidationException::withMessages(['due_on' => 'Respeite a data acordada para o cliente confirmar a resposta.']);
                }
                if ($original && $data['due_on'] > $original && blank($context['note'])) {
                    throw ValidationException::withMessages(['note' => 'Justifique o adiamento do prazo anterior.']);
                }
                $record->owner_id = $owner->id;
                $record->due_on = $data['due_on'];
                $context['owner'] = $owner->name;
                if (in_array($record->follow_up_status, ['logged', 'open'], true)) {
                    $record->follow_up_status = 'active';
                }
            }
            if ($operation === 'reply') {
                $this->requireOwner($actor, $record);
                if ($data['due_on'] <= today()->toDateString()) {
                    throw ValidationException::withMessages(['due_on' => 'Dê ao cliente pelo menos até amanhã para responder.']);
                }
                $recipient = $this->ratings->contact($record, true);
                if (! $recipient) {
                    throw ValidationException::withMessages(['message' => 'A conta de origem já não pode receber esta resposta.']);
                }
                $record->follow_up_status = 'waiting';
                $record->due_on = $data['due_on'];
                $context['message'] = $data['message'];
            }
            if ($operation === 'link') {
                abort_unless($actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);
                if (! $this->ratings->contact($record, true)) {
                    throw ValidationException::withMessages(['complaint_id' => 'A conta de origem já não está disponível.']);
                }
                $case = $this->register->candidates($record)->lockForUpdate()->find($data['complaint_id']);
                if (! $case || ! hash_equals($case->revision(), $data['complaint_revision'] ?? '')) {
                    throw ValidationException::withMessages(['complaint_id' => 'Escolha uma reclamação actual desta conta e deste laboratório que ainda não tenha uma avaliação associada.']);
                }
                $record->complaint_id = $case->id;
                $record->owner_id ??= $actor->id;
                $record->due_on ??= today()->addDays(7);
                $record->follow_up_status = 'escalated';
            }
            if ($operation === 'close') {
                $this->requireOwner($actor, $record);
                if ($record->follow_up_status === 'waiting') {
                    if ($record->due_on->isAfter(today()) || blank($data['contact_attempt'] ?? null)) {
                        throw ValidationException::withMessages(['contact_attempt' => 'Aguarde a data de seguimento e documente a tentativa de contacto sem resposta.']);
                    }
                    $context['contact_attempt'] = $data['contact_attempt'];
                }
                if ($record->complaint_id) {
                    $check = $this->register->dependency($record);
                    if (! $check['ready'] || $check['revision'] !== ($data['complaint_revision'] ?? null)) {
                        throw ValidationException::withMessages(['complaint_revision' => 'Consulte a reclamação actual e confirme o encerramento e a eficácia das acções associadas.']);
                    }
                    $record->checked_complaint = $check['revision'];
                }
                $context['outcome'] = $record->follow_up_status;
                $record->closed_at = now();
                $record->due_on = null;
                $record->follow_up_status = 'closed';
            }
            if ($operation === 'reopen') {
                $record->follow_up_status = $record->complaint_id ? 'escalated' : 'active';
                $record->closed_at = null;
                $record->checked_complaint = null;
                $record->due_on = $data['due_on'];
            }
            $record->record($actor, $operation, $context);
            if ($operation === 'reply') {
                $this->notifier->notifyRatingReply($record, $recipient);
            } elseif (in_array($operation, ['assign', 'link', 'reopen'], true)) {
                $this->notifier->notifyRatingWork($record);
            }
        }, 3);
    }

    /** @param array<string,mixed> $data */
    public function customer(Warehouse $site, int $id, array $data): Rating
    {
        return DB::transaction(function () use ($site, $id, $data): Rating {
            $actor = $this->ratings->recipient($site->id, true);
            Customer::query()->lockForUpdate()->findOrFail($actor->customer_id);
            $query = $this->ratings->responses($actor)->whereKey($id);
            $lab = VAPLab::query()->lockForUpdate()->findOrFail($query->clone()->value('lab_id'));
            $record = $query->where('lab_id', $lab->id)->lockForUpdate()->firstOrFail();
            $this->checkRevision($record, $data['revision'], true);
            $operation = $data['operation'];
            if ($record->complaint_id || ($operation === 'accept' && $record->follow_up_status !== 'waiting')) {
                throw ValidationException::withMessages(['operation' => 'Consulte a resposta mais recente ou continue na reclamação associada.']);
            }
            $context = ['message' => $data['body'] ?? null];
            if ($operation === 'complaint') {
                $case = $this->requests->complaintForRating($actor, $record, $data);
                $record->complaint_id = $case->id;
                $record->follow_up_status = 'escalated';
                $context['message'] = $case->reference();
            } elseif ($operation === 'accept') {
                $record->follow_up_status = 'accepted';
            } elseif ($operation === 'request') {
                $record->follow_up_status = $record->owner_id ? 'active' : 'open';
            } else {
                abort(422);
            }
            if (! $record->due_on || $record->due_on->gt(today()->addDays(7))) {
                $record->due_on = today()->addDays(7);
            }
            $record->closed_at = null;
            $record->record($actor, $operation, $context);
            $this->notifier->notifyRatingWork($record);

            return $record;
        }, 3);
    }

    private function requireOwner(User $actor, Rating $record): void
    {
        if ($record->owner_id !== $actor->id) {
            throw ValidationException::withMessages(['owner_id' => 'Só o responsável actual pode responder e verificar a eficácia.']);
        }
    }

    private function checkRevision(Rating $record, string $revision, bool $public = false): void
    {
        if (! hash_equals($record->revision($public), $revision)) {
            throw ValidationException::withMessages(['revision' => 'A avaliação mudou. Consulte a versão mais recente antes de continuar.']);
        }
    }
}
