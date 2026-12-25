<?php

namespace App\Support;

use App\Models\QualityRisk;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\RiskConnections;
use Illuminate\Support\Carbon;

final class QualityRiskNotifier
{
    public function __construct(
        private readonly NotificationTemplateService $templates,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly RiskConnections $connections,
    ) {}

    public function send(QualityRisk $risk, string $operation): void
    {
        $event = collect($risk->events)->last();
        $measure = in_array($operation, ['add', 'edit', 'undo'], true);
        $review = in_array($risk->stage(), ['verify', 'disposition'], true) && in_array($operation, ['implement', 'reopened', 'updated', 'created', 'rated', 'condition'], true);
        $detail = match (true) {
            $measure => 'Foi-lhe atribuída uma medida com prazo até '.Carbon::parse($event['due_on'])->format('d/m/Y').'.',
            $review => $risk->disposition() ? 'Reveja a decisão proposta.' : 'Verifique a eficácia até '.$risk->verify_on->format('d/m/Y').'.',
            $operation === 'rework' || ($operation === 'rated' && $risk->outcome === 'ineffective') => 'A eficácia do plano não ficou demonstrada. Reveja as medidas e os prazos.',
            $operation === 'close' => 'O acompanhamento foi encerrado.',
            $operation === 'verify' => 'A eficácia do plano foi confirmada.',
            $operation === 'decide' => QualityRisk::OUTCOMES[$risk->outcome].'.',
            in_array($operation, ['created', 'updated', 'reopened', 'revise'], true) => 'Acompanhe o registo. '.QualityRisk::STAGES[$risk->stage()].'.',
            $operation === 'complete' && ! $risk->measures()->whereNull('completed_at')->exists() => 'Todas as medidas estão concluídas. Registe a execução do plano.',
            default => null,
        };
        if (! $detail) {
            return;
        }
        $recipient = match (true) {
            $measure => $event['assignee_id'],
            $review => $risk->reviewer_id ?? $risk->created_by_id,
            default => $risk->owner_id,
        };
        $reader = $recipient ? $this->ownership->eligibleUsers($risk->lab_id)->find($recipient) : null;
        if (! $reader?->canAny($review ? [QualityRisk::MANAGE] : QualityRisk::READ)) {
            return;
        }
        $this->templates->notify([$reader], 'quality.risk.assigned', [
            'lab_id' => $risk->lab_id, 'risk_id' => $risk->id, 'document_number' => $risk->reference(), 'detail' => $detail,
            'document_url' => route('risks.show', $risk), 'revision' => $risk->workflow_revision,
            'measure_id' => $measure ? $event['measure_id'] : null, 'review' => $review,
        ]);
    }

    /** @param array<string,mixed> $context */
    public function current(User $notifiable, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $reader = $this->ownership->eligibleUsers($lab)->find($notifiable->id);
        $risk = QualityRisk::query()->where('lab_id', $lab)->find($context['risk_id'] ?? null);
        if (! $risk || ! $reader?->canAny(QualityRisk::READ) || ! isset($context['revision'])) {
            return false;
        }
        $events = collect($risk->events);
        $later = $events->where('revision', '>', $context['revision']);
        if ($context['measure_id'] ?? null) {
            return $risk->status === 'open' && ! $later->where('measure_id', $context['measure_id'])->count()
                && $risk->measures()->where('lab_id', $lab)->where('owner_id', $reader->id)->whereNull('completed_at')->whereKey($context['measure_id'])->exists();
        }
        if ($later->whereNotIn('operation', ['note', 'add', 'edit', 'undo', 'remove', 'link'])->isNotEmpty()) {
            return false;
        }

        $operation = $events->firstWhere('revision', $context['revision'])['operation'] ?? null;
        if ($operation === 'complete' && $risk->measures()->whereNull('completed_at')->exists()) {
            return false;
        }
        if (in_array($operation, ['verify', 'decide', 'close'], true)) {
            if (! $risk->decided()) {
                return false;
            }
            if ($risk->checked_sources) {
                $sources = $this->connections->links($reader, $lab, collect([$risk]))[$risk->id] ?? [];
                $check = RiskConnections::check($risk, $sources);
                if ($check['blocked'] || $check['outdated']) {
                    return false;
                }
            }
        }

        return ($context['review'] ?? false)
            ? $reader->can(QualityRisk::MANAGE) && in_array($risk->stage(), ['verify', 'disposition'], true)
                && ($risk->reviewer_id ?? $risk->created_by_id) === $reader->id
            : $reader->id === $risk->owner_id;
    }
}
