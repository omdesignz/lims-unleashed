<?php

namespace App\Actions;

use App\Http\Requests\ControlDocumentRevisionRequest;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use App\Models\WorkflowTask;
use App\Services\DocumentDistribution;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\DocumentControlNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ControlDocumentRevision
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly DocumentDistribution $distribution,
        private readonly DocumentControlNotifier $notifier,
    ) {}

    /** @return array{VAPFile,string} */
    public function execute(ControlDocumentRevisionRequest $request, VAPFile $document): array
    {
        $op = $request->route()->getName();
        $values = $request->validated();
        [$file, $version, $actor, $result] = DB::transaction(function () use ($request, $document, $op, $values): array {
            $file = VAPFile::query()->where('lab_id', $document->lab_id)->lockForUpdate()->findOrFail($document->id);
            $actor = $this->ownership->eligibleUsers($file->lab_id)->lockForUpdate()->find($request->user()->id);
            abort_unless($actor, 403);
            abort_unless($file->type === 'file' && ! $file->archived && ! $file->obsolete_at, 422);
            $working = in_array($op, ['files.submit-review', 'files.opinion', 'files.send-back', 'files.approve'], true);
            $version = $working ? $file->workingVersion() : $file->versionInForce();
            if ($op === 'files.acknowledge') {
                abort_unless($file->canBeConsultedBy($actor), 403);
            } elseif (! in_array($op, ['files.submit-review', 'files.send-back', 'files.opinion'], true)) {
                abort_unless($file->canBeApprovedBy($actor), 403);
            }

            if (isset($values['version_id']) && $version?->id !== $values['version_id']) {
                throw ValidationException::withMessages(['version_id' => 'A revisão mudou. Abra a versão actual antes de continuar.']);
            }
            abort_unless($version, 422);
            if (isset($values['control_revision']) && (int) $values['control_revision'] !== $file->control_revision) {
                throw ValidationException::withMessages(['control_revision' => 'A ficha mudou. Actualize a página e confira a revisão.']);
            }
            $result = match ($op) {
                'files.submit-review' => $this->submit($file, $version, $actor, $values),
                'files.opinion' => $this->opinion($file, $version, $actor, $values),
                'files.send-back' => $this->sendBack($file, $version, $actor, $values),
                'files.approve' => $this->approve($file, $version, $actor, $values),
                'files.reviewed' => $this->periodic($file, $version, $actor, $values),
                'files.acknowledge' => $this->acknowledge($file, $version, $actor),
                default => $this->deliver($op, $file, $version, $actor, $values),
            };

            return [$file, $version, $actor, $result];
        }, 3);
        if (isset($result['notify'])) {
            rescue(fn () => $this->notifier->send($file, $version, $actor, $result['notify'], $result['ids'], $result['due'] ?? null));
        }

        return [$file->refresh(), $result['message']];
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function submit(VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        abort_unless($file->canBeWrittenBy($actor), 403);
        if (! in_array($file->status, ['draft', 'in_review'], true) || $version->approved_at) {
            throw ValidationException::withMessages(['change_reason' => 'Crie um rascunho antes de o enviar para revisão.']);
        }
        if ($file->status === 'in_review') {
            abort_unless($file->canBeApprovedBy($actor), 403);
            if (! isset($values['reviewer_ids'])) {
                throw ValidationException::withMessages(['reviewer_ids' => 'Para reiniciar a revisão, indique a nova equipa.']);
            }
        }
        $ids = array_map('intval', $values['reviewer_ids'] ?? array_filter([$values['assigned_to'] ?? null]));
        $approverId = (int) ($values['approver_id'] ?? $file->created_by);
        $people = $this->ownership->eligibleUsers($file->lab_id)->whereKey([...$ids, $approverId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if (array_diff($ids, $people->modelKeys())) {
            throw ValidationException::withMessages(['reviewer_ids' => 'As pessoas indicadas devem estar activas neste laboratório.']);
        }
        $formal = $file->requires_review || isset($values['reviewer_ids']);
        if ($formal && (! $ids || array_intersect([$version->created_by, $approverId], $ids))) {
            throw ValidationException::withMessages(['reviewer_ids' => 'Escolha revisores diferentes do autor desta revisão e de quem a aprova.']);
        }
        if ($formal && ! $file->canBeApprovedBy($people->get($approverId))) {
            throw ValidationException::withMessages(['approver_id' => 'Indique uma pessoa com acesso de gestão a este documento.']);
        }

        $this->assertIntact($version);
        self::cancelTasks($file, 'Nova ronda de revisão.');
        $version->update(['review_round' => $version->review_round + 1, 'designated_approver_id' => $formal ? $approverId : null]);
        $file->control_revision++;
        $file->update(['status' => 'in_review', 'requires_review' => $formal, 'change_reason' => $values['change_reason'], 'modified_at' => now()]);
        foreach ($ids as $id) {
            $file->tasks()->create([
                'type' => 'review', 'assigned_to' => $id, 'version_id' => $version->id, 'review_round' => $version->review_round,
                'status' => 'pending', 'due_date' => $values['due_date'] ?? null,
            ]);
        }
        $file->recordControl('submitted_for_review', 'Documento submetido para revisão.', [
            'assigned_to' => $ids, 'due_date' => $values['due_date'] ?? null, 'approver_id' => $version->designated_approver_id,
            'review_round' => $version->review_round, 'change_reason' => $values['change_reason'],
        ]);

        return ['message' => 'Documento enviado para revisão.', 'notify' => 'review', 'ids' => $ids,
            'due' => isset($values['due_date']) ? Carbon::parse($values['due_date'])->format('d/m/Y') : null];
    }

    /** @return Collection<int,WorkflowTask> */
    private function tasks(VAPFile $file, VAPFileVersion $version): Collection
    {
        return $file->tasks()->where('version_id', $version->id)->where('review_round', $version->review_round)
            ->where('type', 'review')->whereNull('cancelled_at')->lockForUpdate()->get();
    }

    public static function cancelTasks(VAPFile $file, string $reason): void
    {
        $file->tasks()->whereNull('cancelled_at')->whereIn('status', ['pending', 'in_progress'])
            ->update(['cancelled_at' => now(), 'cancellation_reason' => $reason]);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function opinion(VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        $tasks = $this->tasks($file, $version);
        $task = $tasks->firstWhere('id', $values['task_id']);
        abort_unless($task && $task->assigned_to === $actor->id, 403);
        if ($file->status !== 'in_review' || ! $task->isOpen()) {
            throw ValidationException::withMessages(['task_id' => 'Este parecer já não está pendente.']);
        }
        $this->assertIntact($version);
        $task->update(['status' => 'completed', 'completed_at' => now()]);
        $task->comments()->create(['comment' => $values['comment'], 'created_by' => $actor->id]);
        $file->recordControl('review_accepted', 'Parecer favorável registado.', ['task_id' => $task->id, 'review_round' => $version->review_round]);
        $result = ['message' => 'Parecer registado.'];
        if ($tasks->every(fn (WorkflowTask $review): bool => $review->status === 'completed')) {
            $result += ['notify' => 'approval', 'ids' => [$version->designated_approver_id ?? $file->created_by]];
        }

        return $result;
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function sendBack(VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        $own = $this->tasks($file, $version)->first(fn (WorkflowTask $task): bool => $task->assigned_to === $actor->id && $task->isOpen());
        abort_unless($file->canBeApprovedBy($actor) || $own, 403);
        if (isset($values['task_id']) && $own?->id !== $values['task_id']) {
            throw ValidationException::withMessages(['task_id' => 'O pedido de parecer mudou. Volte a abrir o documento.']);
        }
        if (! in_array($file->state(), ['in_review', 'approved'], true)) {
            throw ValidationException::withMessages(['comment' => 'Só pode devolver uma revisão em análise ou que ainda não entrou em vigor.']);
        }
        $task = $own ?? $file->tasks()->make([
            'type' => 'approve', 'assigned_to' => $actor->id, 'version_id' => $version->id, 'review_round' => $version->review_round,
        ]);
        $task->fill(['status' => 'rejected', 'completed_at' => now()])->save();
        $task->comments()->create(['comment' => $values['comment'], 'created_by' => $actor->id]);
        self::cancelTasks($file, 'Devolvida para correcção.');
        $file->recordControl('sent_back', 'Documento devolvido para correcção.', [
            'change_reason' => $values['comment'], 'review_round' => $version->review_round,
            'previous_approval' => $version->only(['approved_at', 'approved_by', 'effective_at', 'approval_reason']),
        ]);
        $version->update(['approved_at' => null, 'approved_by' => null, 'effective_at' => null, 'approval_reason' => null, 'review_due_at' => null, 'issue' => null]);
        $file->update(['status' => 'draft', 'effective_at' => null, 'approved_at' => null, 'approved_by' => null,
            'review_due_at' => $file->versionInForce()?->review_due_at, 'modified_at' => now()]);

        return ['message' => 'Devolvido para correcção.', 'notify' => 'return', 'ids' => [$version->created_by, $file->created_by]];
    }

    /** @param array<string,mixed> $values
     * @return array{message:string}
     */
    private function approve(VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        if (! in_array($file->status, ['draft', 'in_review'], true) || $version->approved_at) {
            throw ValidationException::withMessages(['change_reason' => 'Esta revisão já foi aprovada.']);
        }
        $tasks = $this->tasks($file, $version);
        if ($version->review_round > 0 && $file->status === 'draft') {
            throw ValidationException::withMessages(['change_reason' => 'Solicite novos pareceres depois da devolução.']);
        }
        if ($file->requires_review && ($file->status !== 'in_review' || ! $version->designated_approver_id || $tasks->isEmpty())) {
            throw ValidationException::withMessages(['change_reason' => 'Envie a revisão para parecer independente antes da aprovação.']);
        }
        if ($version->designated_approver_id) {
            abort_unless($version->designated_approver_id === $actor->id, 403);
        }
        foreach ($tasks as $task) {
            if ($file->requires_review && in_array($task->assigned_to, [$version->created_by, $actor->id], true)) {
                throw ValidationException::withMessages(['change_reason' => 'Reinicie a revisão com uma equipa independente.']);
            }
            if (! $file->requires_review && $task->assigned_to === $actor->id && $task->isOpen()) {
                $task->update(['status' => 'completed', 'completed_at' => now()]);
                $task->comments()->create(['comment' => $values['change_reason'], 'created_by' => $actor->id]);
            }
            if ($task->status !== 'completed' || ! $task->completed_at) {
                throw ValidationException::withMessages(['change_reason' => 'Faltam pareceres favoráveis para esta revisão.']);
            }
        }
        $this->assertIntact($version);
        $effectiveAt = isset($values['effective_at']) ? Carbon::parse($values['effective_at'])->max(now()) : now();
        $reviewDue = $file->requires_periodic_review ? ($values['review_due_at'] ?? null) : null;
        if ($file->requires_periodic_review && ! $reviewDue) {
            $reviewDue = $effectiveAt->copy()->addMonthsNoOverflow($file->review_interval_months ?: 12)->toDateString();
        }
        if ($reviewDue && $reviewDue <= $effectiveAt->toDateString()) {
            throw ValidationException::withMessages(['review_due_at' => 'A revisão periódica deve ser posterior à entrada em vigor.']);
        }
        $release = ['approved_at' => now(), 'approved_by' => $actor->id, 'effective_at' => $effectiveAt, 'review_due_at' => $reviewDue];
        $version->update([...$release, 'approval_reason' => $values['change_reason'],
            'issue' => $file->issueMetadata()]);
        $file->update([...$release, 'status' => $effectiveAt->isFuture() ? 'approved' : 'effective',
            'change_reason' => $values['change_reason'], 'modified_at' => now(), 'last_reviewed_at' => null, 'last_reviewed_by' => null]);
        $file->recordControl('approved', 'Documento aprovado para uso controlado.', [
            ...$release, 'change_reason' => $values['change_reason'], 'review_round' => $version->review_round,
            'reviewers' => $tasks->pluck('assigned_to')->all(), 'checksum' => $version->checksum,
        ]);

        return ['message' => $effectiveAt->isFuture() ? 'Aprovado. Entra em vigor a '.$effectiveAt->format('d/m/Y').'.' : "Revisão {$file->revision_code} em vigor."];
    }

    /** @param array<string,mixed> $values
     * @return array{message:string}
     */
    private function periodic(VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        $this->assertIntact($version);
        $review = ['review_due_at' => $values['review_due_at'], 'last_reviewed_at' => now(), 'last_reviewed_by' => $actor->id];
        $version->update([...$review, 'periodic_reviews' => $version->periodic_reviews + 1]);
        if ($file->revision_code === $version->revision_code || $file->state() !== 'approved') {
            $file->update($review);
        } else {
            $file->increment('control_revision');
        }
        $file->recordControl('reviewed', 'Documento revisto sem alterações.', [
            'revision_code' => $version->revision_code, 'review_due_at' => $values['review_due_at'], 'change_reason' => $values['change_reason'] ?? null,
        ]);

        return ['message' => 'Revisão periódica registada sem alteração do conteúdo.'];
    }

    /** @return array{message:string} */
    private function acknowledge(VAPFile $file, VAPFileVersion $version, User $actor): array
    {
        if (! in_array($actor->id, $file->readers($version), true)) {
            throw ValidationException::withMessages(['version_id' => 'Não lhe foi pedida a leitura desta revisão.']);
        }
        $this->assertIntact($version);
        $read = $file->acknowledgements()->firstOrCreate(['version_id' => $version->id, 'user_id' => $actor->id]);
        if ($read->wasRecentlyCreated) {
            $file->recordControl('acknowledged', 'Leitura confirmada.', ['revision_code' => $version->revision_code]);
        }

        return ['message' => "Leitura da revisão {$version->revision_code} registada."];
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function deliver(string $op, VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        if ($op === 'files.withdraw') {
            $recipient = $this->distribution->withdraw($file, $version, $values['distribution_id'], $actor, $values['change_reason']);
            $file->recordControl('withdrawn', 'Cópia retirada da distribuição.', ['revision_code' => $version->revision_code,
                'user_id' => $recipient, 'change_reason' => $values['change_reason']]);

            return ['message' => 'Cópia retirada da distribuição.'];
        }
        $this->assertIntact($version);
        $issue = $op === 'files.distribute';
        $ids = $issue ? $this->distribution->issue($file, $version, $actor, $values)
            : $this->distribution->remind($file, $version, $values['distribution_id'] ?? null);
        $description = $issue ? 'Revisão distribuída para leitura.' : 'Lembrete de leitura enviado.';
        $file->recordControl($issue ? 'distributed' : 'reminded', $description, [
            'revision_code' => $version->revision_code, 'recipients' => $ids, 'due_on' => $values['due_on'] ?? null,
        ]);

        return ['message' => $description, 'ids' => $ids, 'notify' => $issue ? 'issue' : 'reminder',
            'due' => $issue ? Carbon::parse($values['due_on'])->format('d/m/Y') : null];
    }

    private function assertIntact(VAPFileVersion $version): void
    {
        if (! $version->intact()) {
            throw ValidationException::withMessages(['version_id' => 'Não foi possível confirmar a integridade do ficheiro. Recupere uma cópia válida.']);
        }
    }
}
