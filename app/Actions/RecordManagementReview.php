<?php

namespace App\Actions;

use App\Http\Requests\ReviewMinutesRequest;
use App\Http\Requests\StoreManagementReviewRequest;
use App\Http\Requests\UpdateManagementReviewRequest;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\User;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ManagementReviewBriefing;
use App\Services\ManagementReviewDecisions;
use App\Support\ManagementReviewNotifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordManagementReview
{
    private const EVENTS = [
        'started' => 'Iniciou a revisão', 'scheduled' => 'Agendou a revisão', 'rescheduled' => 'Alterou a agenda', 'draft' => 'Guardou a acta',
        'assess' => 'Analisou uma entrada', 'submit' => 'Submeteu a acta para aprovação',
        'approve' => 'Aprovou a acta', 'return' => 'Devolveu a acta', 'reopen' => 'Reabriu a revisão',
        'record' => 'Registou uma acta externa',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly ManagementReviewBriefing $briefing,
        private readonly ManagementReviewDecisions $decisions,
        private readonly RecordReviewDecision $work,
        private readonly ManagementReviewNotifier $notifications,
    ) {}

    public function schedule(StoreManagementReviewRequest $request, int $lab): ManagementReview
    {
        $review = DB::transaction(function () use ($request, $lab): ManagementReview {
            $actor = $this->access->operator($request->user()->id, $lab, 'add_occurrences');
            $review = new ManagementReview([...Arr::except($request->validated(), ['context_lab_id']), 'lab_id' => $lab, 'status' => 'planned']);
            $this->validateTeam($review);
            abort_unless($review->save(), 409);
            $review->reference = 'MR-'.now()->format('Y').'-'.str_pad((string) $review->id, 6, '0', STR_PAD_LEFT);
            $this->persist($review, $actor, 'scheduled', [], managed: $request->has('context_lab_id'));

            return $review;
        }, 3);
        rescue(fn () => $this->notifications->meeting($review, 'scheduled'));

        return $review;
    }

    public function save(UpdateManagementReviewRequest $request, ManagementReview $record): string
    {
        [$review, $notification, $event] = DB::transaction(function () use ($request, $record): array {
            $actor = $this->access->operator($request->user()->id, $record->lab_id, 'edit_occurrences');
            $review = ManagementReview::query()->where('lab_id', $record->lab_id)->lockForUpdate()->findOrFail($record->id);
            $before = $review->getRawOriginal();
            $managed = $review->workflow_revision > 0 || $request->has('context_lab_id');
            if ($managed || $request->filled('revision')) {
                $this->ensureCurrent($review, $request->validated('revision'));
            }
            if ($managed && (! $review->editable() || $request->validated('status') === 'completed')) {
                throw ValidationException::withMessages(['status' => 'Use a aprovação ou a reabertura para alterar uma acta submetida.']);
            }
            $completed = $review->status === 'completed';
            $starting = $review->status === 'planned' && $request->validated('status') === 'in_progress';
            $review->fill(Arr::except($request->validated(), ['revision', 'context_lab_id']));
            if ($review->period_to && $review->period_to->gt($review->review_date)) {
                throw ValidationException::withMessages(['review_date' => 'A data da reunião é anterior ao fim do período.']);
            }
            $this->validateTeam($review);
            $changed = $review->isDirty(['review_date', 'conducted_by_id', 'participant_ids', 'scope', 'agenda', 'period_from', 'period_to']);
            $event = $changed ? 'rescheduled' : ($starting && ! $review->isDirty('summary') ? 'started' : 'draft');
            $notification = $changed ? 'scheduled' : null;
            if (! $managed) {
                // Older clients record an existing approval. They cannot sign a prepared packet or activate proposals.
                if ($review->status === 'completed') {
                    if (! $completed || $review->isDirty('approved_by_id')) {
                        $review->approved_at = now();
                    }
                    $event = 'record';
                    $notification = $completed ? null : 'completed';
                } else {
                    $review->approved_at = null;
                }
            }

            $this->persist($review, $actor, $event, $before, managed: $managed);

            return [$review, $notification, $event];
        }, 3);

        if ($notification) {
            rescue(fn () => $this->notifications->meeting($review, $notification));
        }

        return $event;
    }

    public function minutes(ReviewMinutesRequest $request, int $reviewId): void
    {
        $lab = $request->integer('context_lab_id');
        [$review, $event, $activated] = DB::transaction(function () use ($request, $reviewId, $lab): array {
            $actor = $this->access->operator($request->user()->id, $lab, 'edit_occurrences');
            abort_unless($actor->can('view_occurrences'), 403);
            $review = ManagementReview::query()->where('lab_id', $lab)->lockForUpdate()->findOrFail($reviewId);
            $this->ensureCurrent($review, $request->validated('revision'));
            $before = $review->getRawOriginal();
            $event = $request->validated('operation');
            $valid = match ($event) {
                'assess' => $review->editable(),
                'submit' => $review->editable() && $review->status === 'in_progress',
                'approve', 'return' => $review->pendingApproval(),
                'reopen' => $review->status === 'completed',
            };
            if (! $valid) {
                throw ValidationException::withMessages(['operation' => 'A revisão já não está nesta fase. Actualize a página.']);
            }

            $reason = $request->validated('reason');
            if ($event === 'assess' || $event === 'submit') {
                $items = $event === 'submit' ? $this->decisions->review($actor, $review) : [];
                $packet = $this->briefing->live($actor, $review, $items);
                if ($event === 'assess') {
                    $key = $request->validated('input_key');
                    $topic = collect($packet['topics'])->firstWhere('key', $key);
                    abort_unless($topic, 403);
                    $this->ensureInputs($request, $topic['version']);
                    $review->input_notes = [...($review->input_notes ?? []), $key => [
                        'assessment' => $request->validated('assessment'), 'note' => $request->validated('note'),
                        'by' => $actor->name, 'user_id' => $actor->id, 'at' => now()->toIso8601String(), 'version' => $topic['version'],
                    ]];
                    $reason = ManagementReviewBriefing::TOPICS[$key];
                } else {
                    $this->ensureInputs($request, $packet['fingerprint']);
                    $this->submit($review, $actor, $packet, $items);
                    if ($review->approved_by_id === $actor->id) {
                        $event = 'approve';
                    }
                }
            } elseif ($event === 'return' || $event === 'reopen') {
                abort_if($event === 'return' && ! $review->canReturn($actor), 403);
                $review->status = 'in_progress';
                $review->submitted_at = null;
                $review->approved_at = null;
                $review->minutes = null;
            }
            $activated = [];
            if ($event === 'approve') {
                abort_unless($review->approved_by_id === $actor->id, 403);
                if ($this->briefing->visible($actor, $review->minutes)['restricted']) {
                    throw ValidationException::withMessages(['operation' => 'Não tem acesso a todas as entradas desta acta. Devolva-a para revisão.']);
                }
                $review->status = 'completed';
                $review->approved_at = now();
                $review->issue++;
                $activated = $this->work->activate($review, $actor);
            }
            $this->persist($review, $actor, $event, $before, $reason);

            return [$review, $event, $activated];
        }, 3);

        $notification = ['submit' => 'approval', 'approve' => 'completed', 'return' => 'returned'][$event] ?? null;
        if ($notification) {
            rescue(fn () => $this->notifications->meeting($review, $notification));
        }
        foreach ($activated as $decision) {
            rescue(fn () => $this->notifications->decision($decision, 'activate'));
        }
    }

    /**
     * @param  array<string,mixed>  $packet
     * @param  list<array<string,mixed>>  $decisions
     */
    private function submit(ManagementReview $review, User $actor, array $packet, array $decisions): void
    {
        $items = collect($decisions)->where('state', '!=', 'withdrawn');
        $proposals = $items->where('state', 'proposed');
        $owners = $proposals->pluck('owner_id')->unique();
        $people = $this->ownership->eligibleUsers($review->lab_id)->lockForUpdate()
            ->whereKey(array_values(array_unique(array_filter([$review->approved_by_id, $review->conducted_by_id, ...($review->participant_ids ?? []), ...$owners]))))
            ->with(['permissions', 'roles.permissions'])->get()->keyBy('id');
        $approver = $people->get($review->approved_by_id);
        $errors = [];
        if (blank($review->summary)) {
            $errors['summary'] = 'Registe a conclusão da revisão.';
        }
        if (blank($review->decisions) && $items->isEmpty()) {
            $errors['decisions'] = 'Acrescente uma decisão ou registe a deliberação da direcção.';
        }
        if ($items->contains('restricted', true)) {
            $errors['decisions'] = 'Uma decisão inclui uma entrada reservada. Peça a um responsável com acesso que submeta a acta.';
        } elseif ($early = $proposals->firstWhere('due_on', '<', $review->review_date->toDateString())) {
            $errors['decisions'] = 'O prazo de execução da proposta '.$early['reference'].' é anterior à reunião. Actualize o plano.';
        } elseif ($missing = $proposals->firstWhere('missing_source', true)) {
            $errors['decisions'] = 'A origem da proposta '.$missing['reference'].' já não está disponível. Reveja a ligação antes de submeter.';
        }
        if ($owners->contains(fn (?int $id): bool => ! $people->get($id)?->can('view_occurrences'))) {
            $errors['owner_id'] = 'Reveja as propostas. Um responsável deixou de ter acesso às revisões deste laboratório.';
        }
        if (! $people->has($review->conducted_by_id)) {
            $errors['conducted_by_id'] = 'Indique na agenda quem conduziu a revisão.';
        }
        if (! $approver?->can('edit_occurrences') || ! $approver->can('view_occurrences')) {
            $errors['approved_by_id'] = 'Escolha uma pessoa activa com acesso à aprovação.';
        } elseif ($this->briefing->visible($approver, $packet)['restricted']) {
            $errors['approved_by_id'] = 'Quem aprova precisa de acesso às entradas apresentadas.';
        }
        if (collect($packet['topics'])->contains('changed', true)) {
            $errors['input_revision'] = 'Há entradas alteradas após a análise. Confirme os novos valores antes de submeter.';
        }
        if (array_diff(array_keys($review->input_notes ?? []), array_column($packet['topics'], 'key'))) {
            $errors['input_revision'] = 'A acta inclui entradas que não pode consultar. Peça a um responsável com acesso que a submeta.';
        }
        if ($review->period_to?->gt(today()) || $review->review_date->gt(today())) {
            $errors['review_date'] = 'A reunião ou o período ainda não terminou. Actualize a agenda se antecipou a reunião.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $this->validateTeam($review);
        $review->submitted_at = now();
        $review->submitted_by_id = $actor->id;
        $review->minutes = [
            ...$packet, 'prepared_by' => $actor->name, 'captured_at' => now()->toIso8601String(),
            'leader' => $people->get($review->conducted_by_id)->name, 'approver' => $approver->name,
            'participants' => $people->only($review->participant_ids ?? [])->pluck('name')->values()->all(),
            'commitments' => $items->map(fn (array $item): array => [
                ...Arr::only($item, ['id', 'reference', 'category', 'decision', 'criterion', 'owner', 'due_on', 'verify_on', 'input_key', 'state', 'await_resolution']),
                'source' => $item['source'] ? Arr::only($item['source'], ['type', 'id', 'reference', 'state', 'title']) : null,
            ])->values()->all(),
        ];
    }

    private function validateTeam(ManagementReview $review): void
    {
        if ($review->participant_ids !== null) {
            $review->participant_ids = array_values(array_diff(array_map('intval', $review->participant_ids), [$review->conducted_by_id]));
        }
        $ids = array_unique(array_filter([$review->conducted_by_id, $review->approved_by_id, ...($review->participant_ids ?? [])]));
        if ($ids && $this->ownership->eligibleUsers($review->lab_id)->whereKey(array_values($ids))->lockForUpdate()->get(['id'])->count() !== count($ids)) {
            throw ValidationException::withMessages(['participant_ids' => 'A equipa mudou. Reveja as pessoas indicadas na agenda e na acta.']);
        }
    }

    private function ensureCurrent(ManagementReview $review, ?string $revision): void
    {
        if ($review->revision() !== $revision) {
            throw ValidationException::withMessages(['revision' => 'A revisão mudou. Actualize a página antes de guardar.']);
        }
    }

    private function ensureInputs(ReviewMinutesRequest $request, string $revision): void
    {
        if ($request->validated('input_revision') !== $revision) {
            throw ValidationException::withMessages(['input_revision' => 'As entradas ou decisões mudaram. Actualize a revisão e confirme os valores.']);
        }
    }

    /** @param array<string,mixed> $before */
    private function persist(ManagementReview $review, User $actor, string $event, array $before, ?string $reason = null, bool $managed = true): void
    {
        if ($managed) {
            $review->workflow_revision++;
        }
        abort_unless($review->save(), 409);
        ISOActivityLog::recordQualityChange($review->refresh(), $actor, $event, self::EVENTS[$event].' · '.$review->reference, $before, $reason);
        $this->access->operator($actor->id, $review->lab_id, $event === 'scheduled' ? 'add_occurrences' : 'edit_occurrences');
    }
}
