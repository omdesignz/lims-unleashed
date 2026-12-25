<?php

namespace App\Actions;

use App\Models\Complaint;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Services\ComplaintConnections;
use App\Services\ComplaintConversation;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Support\ComplaintNotifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordComplaintWork
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly NonConformityEvidence $evidence,
        private readonly ComplaintConversation $conversation,
        private readonly ComplaintConnections $connections,
        private readonly ComplaintNotifier $notifier,
    ) {}

    /** @param array<string,mixed> $data */
    public function staff(User $user, Complaint $complaint, array $data): void
    {
        DB::transaction(function () use ($user, $complaint, $data): void {
            $lab = $complaint->lab_id;
            $actor = $this->access->operator($user->id, $lab, 'edit_occurrences');
            abort_unless($actor->can('view_occurrences'), 403);
            $record = Complaint::query()->where('lab_id', $lab)->lockForUpdate()->findOrFail($complaint->id);
            $operation = $data['operation'];
            if (! hash_equals($record->revision(), $data['revision'])) {
                throw ValidationException::withMessages(['revision' => 'A reclamação mudou. Consulte a versão actual antes de continuar.']);
            }
            if ($ticket = $this->conversation->ticket($record, true)) {
                $this->conversation->read($ticket, false, $data['seen'] ?? []);
            }
            if ($operation === 'read') {
                return;
            }
            $allowed = match (true) {
                $record->status === 'closed' => ['reopen'],
                $record->inApproval() => ['approve', 'return'],
                $record->status === 'resolved' => ['follow_up', 'close', 'reopen', 'note', 'link', 'unlink'],
                $record->status === 'open' => ['acknowledge', 'note', 'link', 'unlink'],
                default => ['assign', 'note', 'message', 'ask', 'resume', 'draft', 'propose', 'link', 'unlink'],
            };
            if (! in_array($operation, $allowed, true)) {
                throw ValidationException::withMessages(['operation' => 'Esta acção não está disponível na fase actual.']);
            }

            $context = Arr::only($data, ['reason', 'channel', 'independent']);
            $body = match ($operation) {
                'acknowledge', 'assign' => $this->assign($record, $data),
                'draft', 'propose' => $this->investigate($record, $actor, $data),
                'approve' => $this->approve($record, $actor, $data),
                'message', 'ask', 'follow_up' => $this->contact($record, $data),
                'close' => $this->close($record, $actor, $data),
                'reopen' => $this->reopen($record, $data['response_due_on']),
                default => null,
            };
            if ($operation === 'resume') {
                if (! $record->awaiting_customer_since) {
                    throw ValidationException::withMessages(['operation' => 'Não há pedidos de informação pendentes.']);
                }
                $record->awaiting_customer_since = null;
                $body = 'A análise prossegue com a informação disponível. Pode continuar a acrescentar detalhes nesta conversa.';
            }
            if ($operation === 'return') {
                $this->withdraw($record);
            }
            if (in_array($operation, ['link', 'unlink'], true)) {
                $context += $this->connections->change($actor, $record, $data);
            }
            $this->save($record, $actor, $data, $context, $body);
            abort_unless($this->access->operator($user->id, $lab, 'edit_occurrences')->can('view_occurrences'), 403);
        }, 3);
    }

    /** @param array<string,mixed> $data */
    public function customer(Warehouse $site, int $id, array $data): void
    {
        DB::transaction(function () use ($site, $id, $data): void {
            $actor = Warehouse::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($site->id);
            Customer::query()->lockForUpdate()->findOrFail($actor->customer_id);
            $tickets = CustomerRequest::query()->forPortal($actor)->where('request_type', 'complaint');
            $lab = VAPLab::query()->lockForUpdate()->findOrFail((clone $tickets)->whereKey($id)->value('lab_id'));
            $ticket = $tickets->where('lab_id', $lab->id)->lockForUpdate()->findOrFail($id);
            $record = Complaint::query()->forTicket($ticket)->lockForUpdate()->firstOrFail();
            if (! hash_equals($record->conversationRevision(), $data['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Há novidades na conversa. Leia a versão actual antes de responder.']);
            }
            $operation = $data['operation'];
            $allowed = match ($record->status) {
                'closed' => ['dispute'],
                'resolved' => $record->feedback === 'accepted' ? ['dispute'] : ['accept', 'dispute'],
                default => ['comment'],
            };
            if (! in_array($operation, $allowed, true)) {
                throw ValidationException::withMessages(['operation' => 'Consulte a resposta actual antes de continuar.']);
            }
            $this->conversation->read($ticket, true, $data['seen'] ?? []);
            $body = $data['body'] ?? '';
            $record->awaiting_customer_since = null;
            if ($operation === 'comment') {
                if ($record->inApproval()) {
                    $this->withdraw($record);
                }
            } else {
                if ($operation === 'dispute') {
                    $this->reopen($record);
                    $body = "Peço nova análise da reclamação.\n".$body;
                } else {
                    $body = trim("Aceito a resposta do laboratório.\n".$body);
                }
                $record->feedback = $operation === 'accept' ? 'accepted' : 'disputed';
                $record->feedback_at = now();
            }
            $this->save($record, $actor, $data, [], $body);
        }, 3);
    }

    /** @param array<string,mixed> $data */
    private function assign(Complaint $record, array $data): ?string
    {
        $owner = $this->member($record->lab_id, (int) $data['assigned_to_id'], 'assigned_to_id');
        $deadline = $record->response_due_on?->toDateString();
        $new = $data['response_due_on'];
        if ($deadline !== $new && $new < today()->toDateString()) {
            throw ValidationException::withMessages(['response_due_on' => 'Escolha uma data de resposta a partir de hoje.']);
        }
        if ($deadline && $new > $deadline && blank($data['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Justifique o adiamento da resposta.']);
        }
        $record->assigned_to_id = $owner->id;
        $record->severity = $data['severity'];
        $record->category = $data['category'];
        $record->response_due_on = $new;
        $record->status = 'in_review';
        $record->acknowledged_at ??= now();
        $date = $record->response_due_on->format('d/m/Y');

        return match (true) {
            $data['operation'] === 'acknowledge' => "Confirmamos a recepção da reclamação {$record->reference}. Prevemos responder até {$date}.",
            $deadline !== $new => "Prevemos responder à reclamação até {$date}.",
            default => null,
        };
    }

    private function member(int $lab, int $id, string $field): User
    {
        $user = $this->ownership->eligibleUsers($lab)->lockForUpdate()->find($id);
        if (! $user || ! $user->can('view_occurrences') || ! $user->can('edit_occurrences')) {
            throw ValidationException::withMessages([$field => 'Escolha um membro activo deste laboratório com acesso ao tratamento de reclamações.']);
        }

        return $user;
    }

    /** @param array<string,mixed> $data */
    private function investigate(Complaint $record, User $actor, array $data): ?string
    {
        if ($actor->id !== $record->assigned_to_id || ! $record->response_due_on) {
            throw ValidationException::withMessages(['operation' => 'Atribua a investigação e um prazo. Apenas o responsável pode propor a resposta.']);
        }
        $record->forceFill(Arr::only($data, ['investigation', 'root_cause', 'corrective_action', 'outcome', 'response']));
        if ($data['operation'] === 'propose') {
            if ($record->awaiting_customer_since) {
                throw ValidationException::withMessages(['operation' => 'Aguarde a informação pedida ou registe porque pode prosseguir sem ela.']);
            }
            $reviewer = $this->member($record->lab_id, (int) $data['reviewer_id'], 'reviewer_id');
            if ($reviewer->id === $actor->id || in_array($reviewer->id, $record->authors(), true)) {
                throw ValidationException::withMessages(['reviewer_id' => 'Escolha alguém que não tenha preparado a investigação ou a resposta.']);
            }
            $record->reviewer_id = $reviewer->id;
            $record->proposed_by_id = $actor->id;
            $record->proposed_at = now();
        }

        return null;
    }

    private function withdraw(Complaint $record): void
    {
        $record->proposed_at = null;
        $record->proposed_by_id = null;
        $record->reviewer_id = null;
    }

    /** @param array<string,mixed> $data */
    private function approve(Complaint $record, User $actor, array $data): string
    {
        abort_unless($actor->id === $record->reviewer_id && $actor->id !== $record->proposed_by_id && ! in_array($actor->id, $record->authors(), true), 403);
        $record->status = 'resolved';
        $record->resolved_at = now();
        $record->follow_up_on = $data['follow_up_on'];
        $record->feedback = null;
        $record->feedback_at = null;

        return $record->response;
    }

    /** @param array<string,mixed> $data */
    private function contact(Complaint $record, array $data): string
    {
        if ($data['operation'] === 'follow_up') {
            if ($record->feedback === 'accepted') {
                throw ValidationException::withMessages(['operation' => 'O cliente já aceitou a resposta.']);
            }
            $record->last_follow_up_at = now();
            $record->follow_up_on = $data['follow_up_on'];
        }
        if ($data['operation'] === 'ask') {
            $record->awaiting_customer_since = now();
        }

        return $data['body'];
    }

    /** @param array<string,mixed> $data */
    private function close(Complaint $record, User $actor, array $data): string
    {
        $basis = $data['closure_basis'];
        if (($basis === 'accepted') !== ($record->feedback === 'accepted')) {
            throw ValidationException::withMessages(['closure_basis' => 'Confirme a aceitação registada pelo cliente ou documente o contacto de seguimento.']);
        }
        if ($basis === 'confirmed_offline' && $record->from_portal && ! $record->last_follow_up_at) {
            throw ValidationException::withMessages(['closure_basis' => 'Registe o contacto de seguimento antes de documentar uma confirmação fora do portal.']);
        }
        if ($basis === 'no_reply' && (! $record->last_follow_up_at || ! $record->follow_up_on
            || $record->last_follow_up_at->isToday() || $record->follow_up_on->isAfter(today()))) {
            throw ValidationException::withMessages(['closure_basis' => 'Registe uma tentativa de contacto e aguarde até à data de seguimento, pelo menos até amanhã.']);
        }
        $links = $this->connections->load($actor, $record->lab_id, [$record->id])[$record->id] ?? [];
        $check = ComplaintConnections::check($record, $links);
        if (! $check['ready']) {
            throw ValidationException::withMessages(['sources_revision' => 'Conclua os dossiers ligados e verifique a eficácia das acções antes de encerrar.']);
        }
        if (($links || isset($data['sources_revision'])) && ($data['sources_revision'] ?? null) !== $check['revision']) {
            throw ValidationException::withMessages(['sources_revision' => 'O trabalho associado mudou. Consulte a situação actual antes de encerrar.']);
        }
        $record->checked_sources = $check['revision'];
        $record->status = 'closed';
        $record->closure_basis = $basis;
        $record->closed_at = now();
        $record->follow_up_notes = $data['reason'];

        return "O laboratório encerrou a reclamação {$record->reference}. Se o problema persistir, pode pedir nova análise nesta conversa.";
    }

    private function reopen(Complaint $record, ?string $due = null): string
    {
        $this->withdraw($record);
        $record->status = 'in_review';
        $record->reopen_count++;
        $record->forceFill(array_fill_keys(['response', 'outcome', 'resolved_at', 'feedback', 'feedback_at', 'closed_at',
            'closure_basis', 'checked_sources', 'last_follow_up_at', 'follow_up_on', 'follow_up_notes'], null));
        $record->response_due_on = $due;

        return 'A reclamação foi reaberta para nova análise.'.($due ? ' Prevemos responder até '.$record->response_due_on->format('d/m/Y').'.' : '');
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $context
     */
    private function save(Complaint $record, User|Warehouse $actor, array $data, array $context, ?string $body): void
    {
        $context['files'] = $this->evidence->add($record, $data['attachment_files'] ?? []);
        $context['shared'] = $body !== null && $record->from_portal;
        $context['share_files'] = $context['shared'] && ($actor instanceof Warehouse
            || (in_array($data['operation'], ['message', 'ask', 'approve', 'follow_up'], true) && ! empty($data['share_files'])));
        if ($context['shared']) {
            $context['message_id'] = $this->conversation->publish($record, $actor, $body);
        }
        if ($body !== null) {
            $context['body'] = $body;
        }
        $record->record($actor, $data['operation'], $context);
        $this->notifier->send($record);
    }
}
