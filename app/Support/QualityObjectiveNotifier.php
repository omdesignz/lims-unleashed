<?php

namespace App\Support;

use App\Models\QualityObjective;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ObjectiveRegister;

final class QualityObjectiveNotifier
{
    public function __construct(private readonly NotificationTemplateService $templates, private readonly LaboratoryWorkflowOwnership $ownership, private readonly ObjectiveRegister $register) {}

    public function send(QualityObjective $objective, string $operation): void
    {
        $event = collect($objective->events)->last();
        $period = $event['period_start'] ?? null;
        $entry = $period ? $objective->measurements()->where('lab_id', $objective->lab_id)->where('period_start', $period)->first() : null;
        $detail = match ($operation) {
            'created', 'updated' => 'Acompanhe as medições deste objectivo.',
            'reopen' => 'O objectivo foi reaberto. Reveja os resultados.',
            'measure' => $objective->meets($event['value']) === false
                && collect($objective->periods())->contains(fn (array $row): bool => $row['closed'] && $row['start']->toDateString() === $period)
                    ? 'A medição ficou fora da meta. É necessário analisar o desvio.' : null,
            'plan' => 'Execute o plano até '.$entry->due_on->format('d/m/Y').'.',
            'implement', 'reassign' => 'Verifique a eficácia até '.$entry->verify_on->format('d/m/Y').'.',
            'rework' => 'A eficácia não ficou demonstrada. Reveja a análise e o plano.',
            'verify' => 'A eficácia da resposta ao desvio foi confirmada.',
            'close' => 'O objectivo foi encerrado.',
            default => null,
        };
        $recipient = match ($operation) {
            'plan' => $entry->owner_id,
            'implement', 'reassign' => $entry->reviewer_id,
            default => $objective->owner_id,
        };
        if (! $detail) {
            return;
        }
        $recipients = collect([$recipient]);
        if (in_array($operation, ['measure', 'rework'], true)) {
            $recipients->push($objective->created_by_id);
        }
        $readers = $this->ownership->eligibleUsers($objective->lab_id)->whereKey($recipients->filter()->unique()->values()->all())->get()
            ->filter(fn (User $reader): bool => $reader->can(QualityObjective::MANAGE) || ($reader->id === $recipient && $reader->canAny(QualityObjective::READ)));
        if ($readers->isEmpty()) {
            return;
        }
        $this->templates->notify($readers, 'quality.objective.assigned', [
            'lab_id' => $objective->lab_id, 'objective_id' => $objective->id, 'document_number' => $objective->reference(),
            'revision' => $objective->workflow_revision, 'operation' => $operation, 'period' => $period,
            'document_url' => $objective->url($period), 'detail' => $detail,
        ]);
    }

    /** @param  array<string,mixed>  $context */
    public function current(User $notifiable, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $reader = $this->ownership->eligibleUsers($lab)->find($notifiable->id);
        $item = QualityObjective::query()->where('lab_id', $lab)->find($context['objective_id'] ?? null);
        if (! $item || ! $reader?->canAny(QualityObjective::READ) || ! isset($context['revision'], $context['operation'])) {
            return false;
        }
        $period = $context['period'] ?? null;
        $operation = $context['operation'];
        $later = collect($item->events)->where('revision', '>', $context['revision']);
        if ($later->whereIn('operation', ['close', 'reopen'])->isNotEmpty()
            || ($period && $later->where('period_start', $period)->whereIn('operation', ['plan', 'implement', 'verify', 'rework', 'reassign'])->isNotEmpty())) {
            return false;
        }
        $owner = $reader->id === $item->owner_id;
        if ($operation === 'close') {
            return $owner && $item->status === 'closed' && ! $this->register->one($reader, $item)['reopen'];
        }
        if ($item->status !== 'active') {
            return false;
        }
        if (! $period) {
            return $owner && in_array($operation, ['created', 'updated', 'reopen'], true) && ! $later->contains('operation', 'updated');
        }
        $row = collect($this->register->one($reader, $item)['track'])->firstWhere('start', $period);
        if (! $row) {
            return false;
        }

        return match ($operation) {
            'plan' => $row['stage'] === 'implement' && $row['mine'],
            'implement', 'reassign' => $row['can_verify'],
            'measure', 'rework' => $row['stage'] === ($operation === 'measure' ? 'plan' : 'rework')
                && $later->where('period_start', $period)->whereIn('operation', ['measure', 'correct'])->isEmpty()
                && ($owner || ($reader->id === $item->created_by_id && $reader->can(QualityObjective::MANAGE))),
            'verify' => $row['stage'] === 'verified' && $owner,
            default => false,
        };
    }
}
