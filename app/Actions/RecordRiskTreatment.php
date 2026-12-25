<?php

namespace App\Actions;

use App\Http\Requests\QualityRecordRequest;
use App\Http\Requests\QualityRiskRequest;
use App\Models\ISOActivityLog;
use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\ImprovementSources;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\RiskConnections;
use App\Services\RiskRegister;
use App\Support\QualityRecords;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordRiskTreatment
{
    private const EVENTS = [
        'updated' => 'Actualizou o registo', 'rated' => 'Registou a avaliação', 'reopened' => 'Reabriu o registo',
        'note' => 'Registou a evolução', 'add' => 'Atribuiu uma medida', 'edit' => 'Alterou uma medida',
        'complete' => 'Concluiu uma medida', 'undo' => 'Reabriu uma medida', 'remove' => 'Retirou uma medida',
        'link' => 'Associou um registo', 'unlink' => 'Retirou uma ligação', 'condition' => 'Alterou a condição de verificação', 'implement' => 'Registou a execução do plano',
        'verify' => 'Confirmou a eficácia', 'rework' => 'Verificou que o plano não foi eficaz',
        'decide' => 'Registou a decisão', 'revise' => 'Devolveu o plano à execução', 'close' => 'Encerrou o acompanhamento',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
        private readonly RiskConnections $connections,
        private readonly NonConformityEvidence $evidence,
    ) {}

    public function create(QualityRiskRequest $request): QualityRisk
    {
        return DB::transaction(function () use ($request): QualityRisk {
            $lab = $request->integer('context_lab_id');
            $actor = $this->access->operator($request->user()->id, $lab, QualityRisk::MANAGE);
            $values = $request->values();
            $risk = new QualityRisk([...Arr::except($values, ['audit_check_id', 'source_id', 'source_type', 'source_stamp', 'await_resolution', 'basis', 'assess_later']), 'lab_id' => $lab, 'created_by_id' => $actor->id]);
            $risk->next_review_at ??= $this->nextReview($risk);
            $this->validatePlan($risk);
            abort_unless($risk->save(), 409);
            if (isset($values['audit_check_id'])) {
                if (isset($values['source_type']) && ($values['source_type'] !== 'audit_check' || (int) $values['source_id'] !== (int) $values['audit_check_id'])) {
                    throw ValidationException::withMessages(['source_id' => 'Confirme a origem do registo.']);
                }
                $values['source_type'] = 'audit_check';
                $values['source_id'] = $values['audit_check_id'];
            }
            if (isset($values['source_type'])) {
                $this->event($risk, $actor, 'link', null, $this->connections->connect($actor, $risk, $values));
                abort_unless($risk->save(), 409);
            }
            if ($risk->likelihood !== null) {
                $this->rate($risk, $actor, $values['basis'] ?? 'Primeira avaliação');
            }
            ISOActivityLog::recordQualityChange($risk->refresh(), $actor, 'created',
                $risk->kind === 'opportunity' ? 'Registou a oportunidade' : 'Registou o risco', []);

            return $risk;
        }, 3);
    }

    public function execute(QualityRecordRequest $request, int $id, string $operation): QualityRisk
    {
        return DB::transaction(function () use ($request, $id, $operation): QualityRisk {
            $lab = $request->integer('context_lab_id');
            $permission = in_array($operation, ['complete', 'note', 'implement'], true) && ! $request->user()->can(QualityRisk::MANAGE)
                ? 'view_occurrences' : QualityRisk::MANAGE;
            $actor = $this->access->operator($request->user()->id, $lab, $permission);
            $risk = $this->records->change($request, QualityRisk::class, $id, $operation, self::EVENTS[$operation],
                function (QualityRisk $risk) use ($operation, $actor, $request): void {
                    if (($risk->status === 'closed') !== ($operation === 'reopened')) {
                        throw ValidationException::withMessages(['revision' => 'Esta operação não corresponde ao estado actual. Reabra o registo para o alterar.']);
                    }
                    $data = $request->values();
                    $note = $data['note'] ?? $data['reason'] ?? null;
                    $detail = match ($operation) {
                        'updated' => $this->update($risk, $data),
                        'rated' => $this->reassess($risk, $actor, $data),
                        'reopened', 'revise' => $this->restart($risk, $operation),
                        'link', 'unlink', 'condition' => $this->link($risk, $actor, $operation, $data),
                        'add', 'edit', 'complete', 'undo', 'remove' => $this->measure($risk, $actor, $operation, $data),
                        default => $this->follow($risk, $actor, $operation, $data),
                    };
                    $files = $this->evidence->add($risk, $data['attachment_files'] ?? []);
                    $this->event($risk, $actor, $operation, $note, [...$detail, 'files' => $files]);
                });
            $this->access->operator($actor->id, $lab, $permission);

            return $risk;
        }, 3);
    }

    public function archive(QualityRiskRequest $request, int $id): void
    {
        DB::transaction(function () use ($request, $id): void {
            $this->access->operator($request->user()->id, $request->integer('context_lab_id'), QualityRisk::MANAGE);
            $this->records->archive($request, QualityRisk::class, $id, 'Arquivou o registo', function (QualityRisk $risk): void {
                if ($risk->audit_check_id || DB::table('quality_risk_links')->where('risk_id', $risk->id)->exists() || RiskRegister::pointsToDecision($risk)
                    || ImprovementSources::linked($risk->lab_id, 'risk', $risk->id)
                    || ($risk->status === 'open' && ($risk->measures()->exists() || $risk->plan_done_at || $risk->outcome || $risk->criterion))) {
                    throw ValidationException::withMessages(['revision' => 'Conserve os registos associados e conclua o trabalho em curso antes de arquivar.']);
                }
            });
        });
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function update(QualityRisk $risk, array $values): array
    {
        if ($values['kind'] !== $risk->kind) {
            throw ValidationException::withMessages(['kind' => 'O tipo faz parte da referência e não pode mudar.']);
        }
        $risk->fill(Arr::except($values, ['reason']));
        if ((array_key_exists('next_review_at', $values) && ! $values['next_review_at'])
            || ($risk->isDirty('review_interval_months') && ! array_key_exists('next_review_at', $values))) {
            $risk->next_review_at = $this->nextReview($risk);
        }
        $changed = $risk->isDirty(['treatment', 'plan', 'criterion', 'controls', 'target_likelihood', 'target_impact', 'effect', 'cause', 'area', 'title']);
        if ($changed && ($risk->plan_done_at || $risk->decided())) {
            if (blank($values['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => 'Fundamente a alteração. Será necessária nova execução ou decisão.']);
            }
            $this->resetDecision($risk);
            $risk->plan_done_at = null;
        }
        if ($risk->disposition() && $risk->measures()->whereNull('completed_at')->exists()) {
            throw ValidationException::withMessages(['treatment' => 'Conclua ou retire as medidas pendentes antes de alterar a decisão.']);
        }
        if ($risk->decided() && ! $risk->next_review_at) {
            throw ValidationException::withMessages(['next_review_at' => 'Indique quando vai voltar a avaliar o registo.']);
        }
        $this->validatePlan($risk);

        return [
            'plan' => $risk->plan, 'criterion' => $risk->criterion, 'target' => $risk->target_likelihood ? $risk->target_likelihood * $risk->target_impact : null,
            'owner' => $risk->owner?->name, 'reviewer' => $risk->reviewer?->name, 'next_review_at' => $risk->next_review_at?->toDateString(),
            'due_at' => $risk->due_at?->toDateString(), 'verify_on' => $risk->verify_on?->toDateString(),
        ];
    }

    private function validatePlan(QualityRisk $risk): void
    {
        if ($risk->owner_id && $risk->isDirty('owner_id')) {
            $this->member($risk->lab_id, $risk->owner_id);
        }
        if ($risk->reviewer_id && $risk->isDirty('reviewer_id')) {
            $this->member($risk->lab_id, $risk->reviewer_id, true);
        }
        if ($risk->disposition()) {
            $risk->outcome = $risk->decided() ? $risk->outcome : null;
            $risk->target_impact = $risk->target_likelihood = $risk->criterion = $risk->due_at = $risk->verify_on = null;
        }
        if ($risk->due_at && $risk->verify_on?->lt($risk->due_at)) {
            throw ValidationException::withMessages(['verify_on' => 'A verificação não pode anteceder o prazo de execução.']);
        }
        if ($risk->exists && $risk->due_at && $risk->isDirty('due_at')
            && $risk->measures()->whereNull('completed_at')->where('due_on', '>', $risk->due_at->toDateString())->exists()) {
            throw ValidationException::withMessages(['due_at' => 'Há medidas com prazo posterior. Ajuste primeiro essas medidas.']);
        }
    }

    private function member(int $lab, ?int $id, bool $reviewer = false): User
    {
        $member = $id ? $this->ownership->eligibleUsers($lab)->lockForUpdate()->find($id) : null;
        if (! $member || ! $member->canAny($reviewer ? [QualityRisk::MANAGE] : QualityRisk::READ)) {
            throw ValidationException::withMessages([$reviewer ? 'reviewer_id' : 'owner_id' => $reviewer
                ? 'Escolha um gestor de riscos activo deste laboratório.' : 'Escolha uma pessoa activa com acesso aos riscos deste laboratório.']);
        }

        return $member;
    }

    private function resetDecision(QualityRisk $risk): void
    {
        $risk->outcome = $risk->verified_at = $risk->checked_sources = null;
    }

    private function nextReview(QualityRisk $risk): ?string
    {
        return $risk->review_interval_months ? today()->addMonthsNoOverflow($risk->review_interval_months)->toDateString() : null;
    }

    private function rate(QualityRisk $risk, User $actor, string $note): void
    {
        $rating = $risk->ratings()->create([...$risk->only(['likelihood', 'impact']), 'note' => $note, 'rated_by_id' => $actor->id, 'rated_at' => now()]);
        abort_unless($rating->exists, 409);
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function reassess(QualityRisk $risk, User $actor, array $data): array
    {
        $risk->fill(Arr::only($data, ['likelihood', 'impact']));
        $detail = [];
        $risk->next_review_at = $data['next_review_at'] ?? $this->nextReview($risk);
        if ($risk->outcome === 'effective' && $risk->targetMet($risk->likelihood, $risk->impact) === false) {
            $this->resetDecision($risk);
            $risk->plan_done_at = null;
            $risk->outcome = 'ineffective';
            if (isset($data['due_at'], $data['verify_on'])) {
                $risk->fill(Arr::only($data, ['due_at', 'verify_on']));
            }
            $detail = ['outcome' => 'ineffective', 'due_at' => $risk->due_at?->toDateString(), 'verify_on' => $risk->verify_on?->toDateString()];
        } elseif ($risk->decided() && $risk->disposition() && $risk->isDirty(['likelihood', 'impact'])) {
            $this->resetDecision($risk);
        }
        if ($risk->decided() && ! $risk->next_review_at) {
            throw ValidationException::withMessages(['next_review_at' => 'Defina a data da próxima avaliação.']);
        }
        $this->rate($risk, $actor, $data['note']);

        return ['score' => $risk->likelihood * $risk->impact, 'next_review_at' => $risk->next_review_at?->toDateString(), ...$detail];
    }

    /** @return array<string,mixed> */
    private function restart(QualityRisk $risk, string $op): array
    {
        if ($op === 'revise' && ! $risk->plan_done_at && ! $risk->decided()) {
            throw ValidationException::withMessages(['operation' => 'O plano já se encontra em execução.']);
        }
        $risk->status = 'open';
        $risk->closed_at = null;
        if ($op === 'revise') {
            $risk->plan_done_at = null;
        }
        $this->resetDecision($risk);
        $risk->next_review_at ??= $this->nextReview($risk);

        return [];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function measure(QualityRisk $risk, User $actor, string $op, array $data): array
    {
        if ($risk->plan_done_at || $risk->decided() || $risk->disposition()) {
            throw ValidationException::withMessages(['operation' => 'As medidas só podem mudar durante a execução. Reveja o plano antes de continuar.']);
        }
        $measure = $op === 'add'
            ? (new QualityRiskMeasure)->forceFill(['lab_id' => $risk->lab_id, 'risk_id' => $risk->id])
            : $risk->measures()->where('lab_id', $risk->lab_id)->lockForUpdate()->findOrFail($data['measure_id']);
        if (($op === 'undo') !== (bool) $measure->completed_at) {
            throw ValidationException::withMessages(['operation' => 'Esta medida mudou. Confirme a situação actual.']);
        }
        if ($op === 'complete') {
            abort_unless($actor->can(QualityRisk::MANAGE) || $actor->id === $measure->owner_id, 403);
            $measure->completed_at = now();
            $measure->completed_by_id = $actor->id;
        } elseif ($op === 'undo') {
            $measure->completed_at = $measure->completed_by_id = null;
        } elseif ($op === 'remove') {
            abort_unless($measure->delete(), 409);
        } else {
            $measure->fill(Arr::only($data, ['description', 'owner_id', 'due_on']));
            $this->member($risk->lab_id, $measure->owner_id);
            if ($risk->due_at && $measure->due_on->gt($risk->due_at)) {
                throw ValidationException::withMessages(['due_on' => 'O prazo da medida ultrapassa o prazo do plano.']);
            }
        }
        if ($op !== 'remove') {
            abort_unless($measure->save(), 409);
        }

        return [
            'measure_id' => $measure->id, 'description' => $measure->description, 'assignee_id' => $measure->owner_id,
            'assignee' => $measure->owner?->name, 'due_on' => $measure->due_on->toDateString(),
        ];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function link(QualityRisk $risk, User $actor, string $op, array $data): array
    {
        $detail = $this->connections->connect($actor, $risk, $data, $op);
        if ($risk->decided() && ($op === 'condition' || $detail['await_resolution'])) {
            $this->resetDecision($risk);
        }

        return $detail;
    }

    /** @param array{kind:string,id:int,revision:string} $source */
    public function attachCase(User $actor, VAPNonConformity $case, array $source): void
    {
        abort_unless($actor->can(QualityRisk::MANAGE) && $actor->can('view_occurrences'), 403);
        $risk = QualityRisk::query()->where('lab_id', $case->lab_id)->lockForUpdate()->findOrFail($source['id']);
        if ($risk->status !== 'open' || $risk->revision() !== $source['revision']) {
            throw ValidationException::withMessages(['source' => 'O risco mudou ou já foi encerrado. Volte ao registo antes de abrir o dossier.']);
        }
        $before = $risk->getRawOriginal();
        $detail = $this->link($risk, $actor, 'link', ['source_type' => 'non_conformity', 'source_id' => $case->id, 'await_resolution' => true]);
        $this->event($risk, $actor, 'link', null, $detail);
        abort_unless($risk->save(), 409);
        ISOActivityLog::recordQualityChange($risk->refresh(), $actor, 'link', self::EVENTS['link'], $before);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function follow(QualityRisk $risk, User $actor, string $op, array $data): array
    {
        if ($op === 'note') {
            abort_unless($actor->can(QualityRisk::MANAGE) || $risk->owner_id === $actor->id
                || $risk->measures()->whereNull('completed_at')->where('owner_id', $actor->id)->exists(), 403);

            return [];
        }
        $sources = $this->connections->links($actor, $risk->lab_id, collect([$risk]))[$risk->id] ?? [];
        $check = RiskConnections::check($risk, $sources);
        $stage = $check['outdated'] ? ($risk->disposition() ? 'disposition' : 'verify') : $risk->stage();
        $expected = match ($op) {
            'implement' => ['implement', 'rework'],
            'verify' => ['verify'],
            'rework' => $risk->disposition() ? [] : ['verify', 'monitor'],
            'close' => ['monitor'],
            'decide' => ['disposition'],
            default => [],
        };
        if (! in_array($stage, $expected, true) || $risk->missingPlan() || ! $risk->likelihood) {
            throw ValidationException::withMessages(['operation' => 'Confirme a avaliação, a fase actual e os campos do plano antes de continuar.']);
        }
        if ($risk->measures()->whereNull('completed_at')->exists()) {
            throw ValidationException::withMessages(['operation' => 'Conclua todas as medidas do plano antes de continuar.']);
        }
        $owner = $this->member($risk->lab_id, $risk->owner_id);
        if ($risk->reviewer_id) {
            $this->member($risk->lab_id, $risk->reviewer_id, true);
        }
        if ($op === 'implement') {
            abort_unless($actor->can(QualityRisk::MANAGE) || $actor->id === $risk->owner_id, 403);
            $risk->plan_done_at = now();
            $this->resetDecision($risk);
        } else {
            abort_unless($actor->can(QualityRisk::MANAGE) && (! $risk->reviewer_id || $risk->reviewer_id === $actor->id), 403);
            if ($op !== 'rework' && ($check['blocked'] || $check['source_revision'] !== ($data['source_revision'] ?? null))) {
                throw ValidationException::withMessages(['source_revision' => 'Verifique o seguimento das origens. Existem registos pendentes, alterados ou sem acesso.']);
            }
            if ($op === 'close') {
                if (! $risk->next_review_at || $risk->next_review_at->lt(today())) {
                    throw ValidationException::withMessages(['operation' => 'Actualize a avaliação em atraso antes de encerrar o acompanhamento.']);
                }
                $risk->status = 'closed';
                $risk->closed_at = now();
                $risk->next_review_at = null;

                return ['score' => $risk->likelihood * $risk->impact, 'outcome' => $risk->outcome, 'closed' => true];
            }
            if ($op !== 'decide') {
                $risk->fill(Arr::only($data, ['likelihood', 'impact']));
                if ($op === 'verify' && ! $risk->targetMet($risk->likelihood, $risk->impact)) {
                    throw ValidationException::withMessages(['impact' => 'O resultado não atingiu a meta. Registe a falta de eficácia e reveja o plano.']);
                }
                $this->rate($risk, $actor, $data['note']);
            }
            if ($op === 'rework') {
                $this->resetDecision($risk);
                $risk->plan_done_at = null;
                $risk->outcome = 'ineffective';
                $risk->fill(Arr::only($data, ['due_at', 'verify_on']));
            } else {
                $risk->outcome = $op === 'verify' ? 'effective' : ($risk->kind === 'risk' ? 'accepted' : 'declined');
                $risk->verified_at = $op === 'verify' ? now() : null;
                $risk->checked_sources = $check['source_revision'];
                if (! empty($data['close'])) {
                    $risk->status = 'closed';
                    $risk->closed_at = now();
                    $risk->next_review_at = null;
                } else {
                    $risk->next_review_at = $data['next_review_at'] ?? $this->nextReview($risk);
                    if (! $risk->next_review_at) {
                        throw ValidationException::withMessages(['next_review_at' => 'Marque a próxima avaliação ou encerre o registo.']);
                    }
                }
            }
        }

        return [
            'owner' => $owner->name, 'plan' => $risk->plan, 'criterion' => $risk->criterion,
            'score' => $risk->likelihood * $risk->impact, 'target' => $risk->target_likelihood ? $risk->target_likelihood * $risk->target_impact : null,
            'outcome' => $risk->outcome, 'closed' => $risk->status === 'closed', 'next_review_at' => $risk->next_review_at?->toDateString(),
            'due_at' => $risk->due_at?->toDateString(), 'verify_on' => $risk->verify_on?->toDateString(),
        ];
    }

    /** @param array<string,mixed> $detail */
    private function event(QualityRisk $risk, User $actor, string $operation, ?string $note, array $detail): void
    {
        $risk->workflow_revision++;
        $risk->events = [...($risk->events ?? []), [
            'operation' => $operation, 'label' => self::EVENTS[$operation], 'revision' => $risk->workflow_revision,
            'user_id' => $actor->id, 'by' => $actor->name, 'at' => now()->toIso8601String(), 'note' => $note, ...$detail,
        ]];
    }
}
