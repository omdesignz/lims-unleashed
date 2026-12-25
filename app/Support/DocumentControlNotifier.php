<?php

namespace App\Support;

use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Support\Facades\DB;

final class DocumentControlNotifier
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly NotificationTemplateService $templates) {}

    /** @param list<int|null> $ids */
    public function send(VAPFile $file, VAPFileVersion $version, User $actor, string $event, array $ids, ?string $due = null): void
    {
        $targets = $this->ownership->eligibleUsers($file->lab_id)->whereKey(array_filter($ids))->whereKeyNot($actor->id)->get();
        if ($targets->isEmpty()) {
            return;
        }

        $detail = match ($event) {
            'approval' => 'Pareceres concluídos. Decida a aprovação.',
            'return' => 'Devolvido para correcção. Consulte o parecer.',
            'issue' => 'Leia e confirme a recepção até '.$due.'.',
            'reminder' => 'Ainda falta confirmar a leitura da revisão em vigor.',
            'change' => 'Há um pedido de revisão documental para avaliar.',
            default => 'Parecer pedido até '.$due.'.',
        };
        $this->templates->notify($targets, $event === 'review' ? 'documents.controlled_file.review_requested' : 'documents.controlled_file.action', [
            'lab_id' => $file->lab_id, 'actor_name' => $actor->name, 'file_id' => $file->id,
            'version_id' => $version->id, 'review_round' => $version->review_round, 'event' => $event,
            'document_label' => ($version->issue['name'] ?? $file->name).' · '.$version->revision_code, 'detail' => $detail,
            'document_url' => route('file-manager.show', [$file, 'version' => $version->id]),
        ]);
    }

    /** @param array<string,mixed> $context */
    public function current(User $recipient, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $actor = $this->ownership->eligibleUsers($lab)->find($recipient->id);
        $file = VAPFile::query()->where('lab_id', $lab)->where('archived', false)->whereNull('obsolete_at')->find($context['file_id'] ?? null);
        $version = $file?->versions->firstWhere('id', $context['version_id'] ?? null);
        if (! $actor || ! $version || ! $file->canBeConsultedBy($actor)) {
            return false;
        }
        $working = $file->revision_code === $version->revision_code && $version->review_round === ($context['review_round'] ?? null);

        return match ($context['event'] ?? '') {
            'review' => $working && $file->reviewing($actor),
            'approval' => $working && $file->status === 'in_review' && $file->canBeApprovedBy($actor)
                && (! $version->designated_approver_id || $version->designated_approver_id === $actor->id),
            'return' => $working && $file->status === 'draft' && $file->canBeWrittenBy($actor),
            'issue', 'reminder' => $version->is($file->versionInForce()) && VAPFile::query()->whereKey($file->id)
                ->distributedTo($actor)->unreadBy($actor)->exists(),
            'change' => $file->canBeWrittenBy($actor) && DB::table('v_file_quality_links')->where('lab_id', $lab)
                ->where('file_id', $file->id)->where('version_id', $version->id)->where('purpose', 'change')->whereNull('outcome')->exists(),
            default => false,
        };
    }
}
