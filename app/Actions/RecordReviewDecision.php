<?php

namespace App\Actions;

use App\Http\Requests\ReviewDecisionRequest;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\User;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ManagementReviewDecisions;
use App\Services\NonConformityEvidence;
use App\Services\ReviewDecisionSources;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordReviewDecision
{
    private const EVENTS = [
        'propose' => 'Propôs uma decisão', 'edit' => 'Alterou a proposta', 'discard' => 'Retirou a proposta',
        'activate' => 'Aprovou a decisão', 'note' => 'Registou a evolução', 'implement' => 'Registou a execução',
        'verify' => 'Confirmou a eficácia', 'rework' => 'Pediu nova execução', 'reassign' => 'Actualizou o plano',
        'reopen' => 'Reabriu a decisão', 'withdraw' => 'Revogou a decisão',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly ReviewDecisionSources $sources,
        private readonly NonConformityEvidence $evidence,
    ) {}

    public function execute(ReviewDecisionRequest $request, int $reviewId, ?int $decisionId): ManagementReviewDecision
    {
        $operation = $request->validated('operation');
        $authoring = in_array($operation, ['propose', 'edit', 'discard'], true);
        $lab = $request->integer('context_lab_id');
        $permission = in_array($operation, ['note', 'implement'], true) ? 'view_occurrences' : 'edit_occurrences';

        return DB::transaction(function () use ($request, $reviewId, $decisionId, $operation, $permission, $authoring, $lab): ManagementReviewDecision {
            $actor = $this->access->operator($request->user()->id, $lab, $permission);
            abort_unless($actor->can('view_occurrences'), 403);
            $review = ManagementReview::query()->where('lab_id', $lab)->lockForUpdate()->findOrFail($reviewId);
            abort_unless(($decisionId === null) === ($operation === 'propose'), 404);
            $decision = $decisionId
                ? $review->commitments()->where('lab_id', $lab)->lockForUpdate()->findOrFail($decisionId)
                : (new ManagementReviewDecision)->forceFill(['lab_id' => $lab, 'review_id' => $reviewId]);
            if (($authoring ? $review : $decision)->revision() !== $request->validated('revision')) {
                throw ValidationException::withMessages(['revision' => 'O registo mudou. Actualize a página antes de continuar.']);
            }
            $before = $decision->getRawOriginal();
            if ($authoring) {
                if (! $review->editable() || $decision->status !== 'proposed') {
                    throw ValidationException::withMessages(['operation' => 'Apenas é possível alterar propostas antes de submeter a acta.']);
                }
                abort_if($decision->input_key && ! ReviewDecisionSources::allowed($actor, $decision->input_key), 403);
                if ($operation !== 'discard') {
                    if ($request->validated('due_on') < $review->review_date->toDateString()) {
                        throw ValidationException::withMessages(['due_on' => 'A execução da proposta não pode vencer antes da reunião.']);
                    }
                    $this->propose($request, $decision, $actor);
                }
                $review->workflow_revision++;
                abort_unless($review->save(), 409);
            } else {
                abort_unless($actor->can('edit_occurrences') || $decision->owner_id === $actor->id, 403);
                $this->follow($request, $decision, $actor);
            }
            if (in_array($operation, ['propose', 'edit', 'reassign'], true)) {
                $this->ensureOwner($decision);
            }
            $files = $this->evidence->add($decision, $request->validated('attachment_files') ?? []);
            $this->record($decision, $actor, $operation, $before, $request->validated('note'), $files);
            if ($operation === 'discard') {
                abort_unless($decision->delete(), 409);
            }
            $current = $this->access->operator($actor->id, $lab, $permission);
            abort_unless($current->can('view_occurrences') && ($current->can('edit_occurrences') || $decision->owner_id === $actor->id), 403);

            return $decision;
        }, 3);
    }

    private function propose(ReviewDecisionRequest $request, ManagementReviewDecision $decision, User $actor): void
    {
        $type = $request->validated('source_type');
        $key = $request->validated('input_key');
        if ($type) {
            $source = $this->sources->one($actor, $decision->lab_id, $type, $request->integer('source_id'));
            if (! $source || ($key && $key !== $source['input_key'])) {
                throw ValidationException::withMessages(['source_id' => 'A origem não está disponível nesta entrada do laboratório.']);
            }
            $key = $source['input_key'];
        }
        if ($key && ! ReviewDecisionSources::allowed($actor, $key)) {
            throw ValidationException::withMessages(['input_key' => 'A entrada não está disponível.']);
        }
        if ($request->boolean('await_resolution') && ! in_array($type, ReviewDecisionSources::GATES, true)) {
            throw ValidationException::withMessages(['await_resolution' => 'Escolha uma avaliação, reclamação, constatação, não conformidade, acção correctiva, objectivo, risco ou oportunidade.']);
        }
        $decision->fill([
            ...Arr::only($request->validated(), ['category', 'decision', 'criterion', 'owner_id', 'due_on', 'verify_on']),
            'input_key' => $key, 'source_type' => $type, 'source_id' => $request->validated('source_id'),
            'await_resolution' => $request->boolean('await_resolution'),
        ]);
    }

    private function ensureOwner(ManagementReviewDecision $decision): void
    {
        $owner = $this->ownership->eligibleUsers($decision->lab_id)->lockForUpdate()->find($decision->owner_id);
        if (! $owner?->can('view_occurrences')) {
            throw ValidationException::withMessages(['owner_id' => 'Escolha uma pessoa activa com acesso às revisões deste laboratório.']);
        }

        $decision->setRelation('owner', $owner);
    }

    private function follow(ReviewDecisionRequest $request, ManagementReviewDecision $decision, User $actor): void
    {
        $source = $decision->await_resolution
            ? $this->sources->one($actor, $decision->lab_id, $decision->source_type, $decision->source_id)
            : null;
        $stage = ManagementReviewDecisions::stage($decision, $source);
        $operation = $request->validated('operation');
        $allowed = match ($stage) {
            'open', 'rework' => ['note', 'implement', 'reassign', 'withdraw'],
            'implemented' => ['note', 'verify', 'rework', 'reassign', 'withdraw'],
            'verified', 'withdrawn' => ['reopen'],
            default => [],
        };
        if (! $decision->activated_at || ! in_array($operation, $allowed, true)) {
            throw ValidationException::withMessages(['operation' => 'Esta operação não corresponde à fase actual da decisão.']);
        }
        if ($stage !== $decision->status) {
            $decision->status = $stage;
            $decision->verified_at = $decision->checked_source = null;
        }
        if ($operation === 'implement') {
            $decision->implemented_at = now();
            $decision->status = 'implemented';
        } elseif ($operation === 'verify') {
            if ($decision->await_resolution && (! ($source['ready'] ?? false)
                || $source['revision'] !== $request->validated('source_revision'))) {
                throw ValidationException::withMessages(['source_revision' => 'A origem está pendente ou mudou. Reveja a eficácia no registo associado antes de confirmar.']);
            }
            $decision->verified_at = now();
            $decision->checked_source = $source['revision'] ?? null;
            $decision->status = 'verified';
        } elseif ($operation === 'reassign') {
            $decision->fill(Arr::only($request->validated(), ['owner_id', 'due_on', 'verify_on']));
        } elseif ($operation !== 'note') {
            $decision->status = ['reopen' => 'open', 'withdraw' => 'withdrawn', 'rework' => 'rework'][$operation];
            $decision->implemented_at = $decision->verified_at = $decision->checked_source = null;
        }
    }

    /** @return list<ManagementReviewDecision> */
    public function activate(ManagementReview $review, User $actor): array
    {
        $proposals = $review->commitments()->where('lab_id', $review->lab_id)->where('status', 'proposed')->lockForUpdate()->get();
        $linked = $proposals->whereNotNull('source_type')->groupBy('source_type')
            ->map(fn ($items): array => $items->pluck('source_id')->unique()->values()->all())->all();
        $available = $this->sources->load($actor, $review->lab_id, $linked);
        foreach ($proposals as $decision) {
            if ($decision->source_type && ! isset($available[$decision->source_type.':'.$decision->source_id])) {
                throw ValidationException::withMessages(['decisions' => 'A origem da proposta '.$decision->reference().' já não está disponível. Devolva a acta para rever a ligação.']);
            }
            $this->ensureOwner($decision);
            $before = $decision->getRawOriginal();
            $decision->activated_at = now();
            $decision->status = 'open';
            $this->record($decision, $actor, 'activate', $before);
        }

        return $proposals->all();
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  list<array<string,mixed>>  $files
     */
    private function record(ManagementReviewDecision $decision, User $actor, string $operation, array $before, ?string $note = null, array $files = []): void
    {
        $event = [
            'operation' => $operation, 'label' => self::EVENTS[$operation], 'note' => $note,
            'by' => $actor->name, 'user_id' => $actor->id, 'at' => now()->toIso8601String(),
            'owner_id' => $decision->owner_id, 'owner' => $decision->owner?->name,
            'due_on' => $decision->due_on->toDateString(), 'verify_on' => $decision->verify_on->toDateString(), 'files' => $files,
        ];
        $decision->events = [...$decision->events, $event];
        abort_unless($decision->save(), 409);
        ISOActivityLog::recordQualityChange($decision->refresh(), $actor, $operation, self::EVENTS[$operation].' · '.$decision->reference(), $before, $note);
    }
}
