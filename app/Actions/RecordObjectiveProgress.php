<?php

namespace App\Actions;

use App\Http\Requests\QualityObjectiveRequest;
use App\Http\Requests\QualityRecordRequest;
use App\Models\ISOActivityLog;
use App\Models\ManagementReviewDecision;
use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\ImprovementSources;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\NonConformityEvidence;
use App\Services\ObjectiveConnections;
use App\Services\ObjectiveRegister;
use App\Services\RiskConnections;
use App\Support\QualityIndicators;
use App\Support\QualityRecords;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordObjectiveProgress
{
    private const EVENTS = [
        'reassign' => 'Reatribuiu a verificação de eficácia',
        'document_gap' => 'Justificou a ausência de medição',
        'updated' => 'Actualizou o objectivo', 'measure' => 'Registou o resultado', 'correct' => 'Corrigiu o resultado',
        'plan' => 'Planeou a resposta ao desvio', 'implement' => 'Registou a execução', 'verify' => 'Confirmou a eficácia',
        'rework' => 'Devolveu o desvio para nova análise', 'link' => 'Associou uma acção ou dossier', 'unlink' => 'Retirou uma ligação',
        'close' => 'Encerrou o objectivo', 'reopen' => 'Reabriu o objectivo',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly QualityRecords $records,
        private readonly ObjectiveRegister $register,
        private readonly ObjectiveConnections $links,
        private readonly RiskConnections $sources,
        private readonly NonConformityEvidence $evidence,
    ) {}

    public function create(QualityObjectiveRequest $request): QualityObjective
    {
        return DB::transaction(function () use ($request): QualityObjective {
            $lab = $request->integer('context_lab_id');
            $actor = $this->access->operator($request->user()->id, $lab, QualityObjective::MANAGE);
            $values = $this->definition($actor, $lab, $request->values());

            if (isset($values['previous_id'])) {
                $previous = QualityObjective::query()->where('lab_id', $lab)->where('status', 'closed')->lockForUpdate()->find($values['previous_id']);
                $row = $previous ? $this->register->one($actor, $previous) : null;
                if (! $row || $row['reopen'] || $row['next_cycle'] || $row['progress_revision'] !== $values['previous_revision']) {
                    throw ValidationException::withMessages(['previous_id' => 'O ciclo anterior mudou ou já foi retomado. Volte ao objectivo de origem.']);
                }
                if (! $row['ends_on'] || $values['starts_on'] <= $row['ends_on']) {
                    throw ValidationException::withMessages(['starts_on' => 'O novo ciclo deve começar depois do fim do anterior.']);
                }
            }

            return $this->records->create($request, QualityObjective::class, [...Arr::except($values, 'previous_revision'), 'created_by_id' => $actor->id],
                isset($previous) ? 'Iniciou novo ciclo de '.$previous->reference() : 'Definiu o objectivo');
        }, 3);
    }

    public function execute(QualityRecordRequest $request, int $id, string $operation): QualityObjective
    {
        return DB::transaction(function () use ($request, $id, $operation): QualityObjective {
            $lab = $request->integer('context_lab_id');
            $permission = in_array($operation, ['measure', 'implement'], true) && ! $request->user()->can(QualityObjective::MANAGE)
                ? 'view_occurrences' : QualityObjective::MANAGE;
            $actor = $this->access->operator($request->user()->id, $lab, $permission);
            $objective = $this->records->change($request, QualityObjective::class, $id, $operation, self::EVENTS[$operation],
                function (QualityObjective $objective) use ($operation, $actor, $request): void {
                    if (($objective->status === 'closed') !== ($operation === 'reopen')) {
                        throw ValidationException::withMessages(['revision' => 'A operação não corresponde ao estado actual do objectivo.']);
                    }
                    $data = $request->values();
                    $row = $this->register->one($actor, $objective);
                    $detail = match ($operation) {
                        'updated' => $this->update($objective, $actor, $data, $row['locked']),
                        'close' => $this->close($objective, $row, $data),
                        'reopen' => $this->reopen($objective),
                        default => $this->period($objective, $actor, $row, $operation, $data),
                    };
                    $files = $this->evidence->add($objective, $data['attachment_files'] ?? []);
                    $this->event($objective, $actor, ($detail['corrected'] ?? false) ? 'correct' : $operation, [
                        'note' => $data['note'] ?? null, 'reason' => $data['reason'] ?? null, 'files' => $files, ...$detail,
                    ]);
                });
            $this->access->operator($actor->id, $lab, $permission);

            return $objective;
        }, 3);
    }

    public function archive(QualityObjectiveRequest $request, int $id): void
    {
        DB::transaction(function () use ($request, $id): void {
            $actor = $this->access->operator($request->user()->id, $request->integer('context_lab_id'), QualityObjective::MANAGE);
            $this->records->archive($request, QualityObjective::class, $id, 'Arquivou o objectivo', function (QualityObjective $objective) use ($actor): void {
                $row = $this->register->one($actor, $objective);
                if (($objective->status === 'active' && $row['locked']) || $row['reopen'] || $row['next_cycle'] || $row['previous_cycle']
                    || ImprovementSources::linked($objective->lab_id, 'quality_objective', $objective->id)
                    || DB::table('quality_objective_links')->where('lab_id', $objective->lab_id)->whereIn('measurement_id', $objective->measurements->modelKeys())->exists()
                    || DB::table('quality_risk_links')->where('lab_id', $objective->lab_id)->where('source_type', 'quality_objective')->where('source_id', $objective->id)->exists()
                    || ManagementReviewDecision::query()->where('lab_id', $objective->lab_id)->where('source_type', 'quality_objective')->where('source_id', $objective->id)->exists()) {
                    throw ValidationException::withMessages(['revision' => 'Conclua o acompanhamento e conserve os objectivos com ligações a outros registos.']);
                }
            });
        });
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function definition(User $actor, int $lab, array $data, ?QualityObjective $current = null): array
    {
        $data['owner_id'] ??= $current?->owner_id ?? $actor->id;
        if (! $this->register->people($lab, [$data['owner_id']])->has($data['owner_id'])) {
            throw ValidationException::withMessages(['owner_id' => 'Escolha uma pessoa activa com acesso aos objectivos deste laboratório.']);
        }
        if ($data['source'] !== QualityObjective::MANUAL) {
            $data['unit'] = QualityIndicators::CATALOGUE[$data['source']][1] ?: null;
        }
        foreach (['target', 'baseline'] as $field) {
            if (isset($data[$field])) {
                $this->validateValue($data['unit'] ?? null, $data['source'], $field, (float) $data[$field]);
            }
        }

        return $data;
    }

    private function validateValue(?string $unit, string $source, string $field, float $value): void
    {
        if ($unit === '%' && ($value < 0 || $value > 100)) {
            throw ValidationException::withMessages([$field => 'Indique uma percentagem entre 0 e 100.']);
        }
        if ($source === 'complaints' && ($value < 0 || floor($value) !== $value)) {
            throw ValidationException::withMessages([$field => 'Indique um número inteiro de reclamações, a partir de zero.']);
        }
    }

    /** @param  array<string,mixed>  $data */
    private function update(QualityObjective $objective, User $actor, array $data, bool $locked): array
    {
        $previousEnd = $objective->ends_on;
        $objective->fill($this->definition($actor, $objective->lab_id, $data, $objective));
        if ($objective->previous_id && $objective->isDirty('starts_on') && QualityObjective::query()->where('lab_id', $objective->lab_id)
            ->whereKey($objective->previous_id)->whereDate('ends_on', '>=', $objective->starts_on)->exists()) {
            throw ValidationException::withMessages(['starts_on' => 'Evite a sobreposição com o ciclo anterior.']);
        }
        if ($objective->isDirty('ends_on') && QualityObjective::query()->where('lab_id', $objective->lab_id)->where('previous_id', $objective->id)->exists()) {
            throw ValidationException::withMessages(['ends_on' => 'Já existe um ciclo posterior. Conserve a data de fim.']);
        }
        if ($locked) {
            foreach (['frequency', 'source', 'target', 'direction', 'unit', 'starts_on', 'baseline', 'definition'] as $field) {
                if ($objective->isDirty($field)) {
                    throw ValidationException::withMessages([$field => 'A base de comparação já está fixada. Para a alterar, abra um novo ciclo.']);
                }
            }
            if ($objective->isDirty('ends_on') && ($previousEnd?->lt(today()) || $objective->ends_on?->lt(today()))) {
                throw ValidationException::withMessages(['ends_on' => 'Não altere retroactivamente os períodos já medidos.']);
            }
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function period(QualityObjective $objective, User $actor, array $row, string $operation, array $data): array
    {
        $period = collect($row['track'])->firstWhere('start', $data['period_start']);
        if (! $period) {
            throw ValidationException::withMessages(['period_start' => 'Escolha um período já iniciado deste objectivo.']);
        }
        if (isset($data['period_revision']) && $period['period_revision'] !== $data['period_revision']) {
            throw ValidationException::withMessages(['period_revision' => 'O valor ou as ligações do período mudaram. Actualize o objectivo.']);
        }
        $entry = $objective->measurements->firstWhere('id', $period['id']) ?? new QualityObjectiveMeasurement([
            'objective_id' => $objective->id, 'lab_id' => $objective->lab_id, 'period_start' => $period['start'],
        ]);
        $before = $entry->getRawOriginal();
        if ($operation === 'measure') {
            abort_unless($row['can_measure'], 403);
            $detail = $this->measure($objective, $entry, $period, $actor, $data);
        } elseif ($operation === 'document_gap') {
            if ($period['stage'] !== 'missing') {
                throw ValidationException::withMessages(['period_start' => 'Só pode justificar a falta de uma medição manual de um período concluído.']);
            }
            $entry->fill(['absence_reason' => $data['note'], 'recorded_by_id' => $actor->id, 'recorded_at' => now()]);
            $detail = [];
        } else {
            if (! $period['pending']) {
                throw ValidationException::withMessages(['period_start' => 'Escolha um desvio em aberto de um período concluído.']);
            }
            if (in_array($operation, ['link', 'unlink'], true)) {
                if (! $entry->exists) {
                    $this->saveEntry($entry, $actor, $operation, []);
                }
                $detail = $this->links->change($actor, $entry, $data);
            } else {
                $detail = match ($operation) {
                    'plan' => $this->plan($entry, $period, $data),
                    'reassign' => $this->reassign($entry, $period, $data),
                    'implement' => $this->implement($entry, $period, $actor, $data),
                    'verify', 'rework' => $this->verify($entry, $period, $actor, $row, $data),
                };
            }
        }
        if ($entry->isDirty()) {
            $this->saveEntry($entry, $actor, ($detail['corrected'] ?? false) ? 'correct' : $operation, $before, $data['reason'] ?? null);
        }

        return ['period_start' => $period['start'], 'value' => $period['value'], 'measurement_id' => $entry->id, ...$detail];
    }

    /** @param  array<string,mixed>  $before */
    private function saveEntry(QualityObjectiveMeasurement $entry, User $actor, string $operation, array $before, ?string $reason = null): void
    {
        abort_unless($entry->save(), 409);
        ISOActivityLog::recordQualityChange($entry->refresh(), $actor, $operation, self::EVENTS[$operation], $before, $reason);
    }

    /**
     * @param  array<string,mixed>  $period
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function measure(QualityObjective $objective, QualityObjectiveMeasurement $entry, array $period, User $actor, array $data): array
    {
        $corrected = false;
        if ($objective->source === QualityObjective::MANUAL) {
            if (! isset($data['value'])) {
                throw ValidationException::withMessages(['value' => 'Indique o valor do período.']);
            }
            $value = (float) $data['value'];
            $this->validateValue($objective->unit, $objective->source, 'value', $value);
            $corrected = $entry->value !== null && $entry->value !== $value;
            if ($corrected && blank($data['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => 'Explique a correcção do valor anterior.']);
            }
            $entry->value = $value;
            $entry->absence_reason = null;
        } elseif (blank($data['note'] ?? null)) {
            throw ValidationException::withMessages(['note' => 'Escreva o que explica o período.']);
        }
        $entry->fill(['note' => $data['note'] ?? $entry->note, 'recorded_by_id' => $actor->id, 'recorded_at' => now()]);

        return ['corrected' => $corrected, 'previous' => $period['value'], 'value' => $entry->value ?? $period['value']];
    }

    /**
     * @param  array<string,mixed>  $period
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function plan(QualityObjectiveMeasurement $entry, array $period, array $data): array
    {
        if (! in_array($period['stage'], ['plan', 'implement', 'rework', 'recheck'], true)) {
            throw ValidationException::withMessages(['operation' => 'Registe o resultado da verificação antes de rever o plano.']);
        }
        $people = $this->register->people($entry->lab_id, [$data['owner_id'], $data['reviewer_id']]);
        if (! $people->has($data['owner_id'])) {
            throw ValidationException::withMessages(['owner_id' => 'Escolha uma pessoa activa com acesso aos objectivos.']);
        }
        $this->validateReviewer($people->get($data['reviewer_id']), $period);
        $plan = Arr::only($data, ['analysis', 'action_plan', 'criterion', 'owner_id', 'due_on', 'reviewer_id', 'verify_on']);
        $entry->fill([...$plan, 'implementation' => null, 'implemented_by_id' => null, 'implemented_at' => null,
            'effective' => null, 'verification' => null, 'verified_at' => null, 'verified_by_id' => null, 'confirmation_start' => null, 'checked_revision' => null]);

        return [...$plan, 'owner' => $people[$entry->owner_id]['name'], 'reviewer' => $people[$entry->reviewer_id]['name']];
    }

    /**
     * @param  array<string,mixed>|null  $reviewer
     * @param  array<string,mixed>  $period
     */
    private function validateReviewer(?array $reviewer, array $period): void
    {
        if (! ($reviewer['reviewer'] ?? false)) {
            throw ValidationException::withMessages(['reviewer_id' => 'Escolha um gestor de objectivos deste laboratório.']);
        }
        if ($period['sources'] && ! $reviewer['can_view_cases']) {
            throw ValidationException::withMessages(['reviewer_id' => 'Escolha um gestor com acesso às não conformidades associadas.']);
        }
    }

    /**
     * @param  array<string,mixed>  $period
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function reassign(QualityObjectiveMeasurement $entry, array $period, array $data): array
    {
        if (! in_array($period['stage'], ['verify', 'recheck'], true)) {
            throw ValidationException::withMessages(['operation' => 'Só pode reatribuir uma verificação pendente.']);
        }
        if (in_array((int) $data['reviewer_id'], [$entry->owner_id, $entry->implemented_by_id, $entry->reviewer_id], true)) {
            throw ValidationException::withMessages(['reviewer_id' => 'Escolha outro gestor que não tenha participado na execução.']);
        }
        $reviewer = $this->register->people($entry->lab_id, [$data['reviewer_id']])->first();
        $this->validateReviewer($reviewer, $period);
        $entry->fill(Arr::only($data, ['reviewer_id', 'verify_on']));

        return ['reviewer_id' => $reviewer['id'], 'reviewer' => $reviewer['name'], 'verify_on' => $data['verify_on']];
    }

    /**
     * @param  array<string,mixed>  $period
     * @param  array<string,mixed>  $data
     */
    private function implement(QualityObjectiveMeasurement $entry, array $period, User $actor, array $data): array
    {
        if ($period['stage'] !== 'implement') {
            throw ValidationException::withMessages(['operation' => 'Defina o plano antes de registar a sua execução.']);
        }
        abort_unless($period['can_implement'], 403);
        $entry->fill(['implementation' => $data['note'], 'implemented_at' => now(), 'implemented_by_id' => $actor->id]);

        return [];
    }

    /**
     * @param  array<string,mixed>  $period
     * @param  array<string,mixed>  $row
     * @param  array<string,mixed>  $data
     */
    private function verify(QualityObjectiveMeasurement $entry, array $period, User $actor, array $row, array $data): array
    {
        if (! in_array($period['stage'], ['verify', 'recheck'], true)) {
            throw ValidationException::withMessages(['operation' => 'Registe a execução antes de verificar a eficácia.']);
        }
        abort_unless($period['can_verify'], 403);
        $effective = $data['operation'] === 'verify';
        if ($effective && $period['blocked']) {
            throw ValidationException::withMessages(['source_id' => 'Confirme primeiro a eficácia das acções e a conclusão dos dossiers associados.']);
        }
        $proof = null;
        if ($effective && isset($data['confirmation_start'])) {
            $proof = collect($row['track'])->firstWhere('start', $data['confirmation_start']);
            if (! $proof || ! $proof['closed'] || ! $proof['met'] || $proof['period_revision'] !== $data['confirmation_revision']
                || $proof['end'] < $entry->implemented_at->toDateString()
                || ($proof['recorded_at'] && $row['source'] === QualityObjective::MANUAL && $entry->implemented_at->gt($proof['recorded_at']))) {
                throw ValidationException::withMessages(['confirmation_start' => 'Escolha um resultado que cumpra a meta num período concluído após a execução.']);
            }
        }
        if ($effective && ! $proof && ! $period['sources'] && empty($data['attachment_files'])) {
            throw ValidationException::withMessages(['confirmation_start' => 'Indique um resultado posterior que confirme a melhoria ou junte evidência da verificação.']);
        }
        $entry->fill([
            'effective' => $effective, 'verification' => $data['note'], 'verified_at' => now(), 'verified_by_id' => $actor->id,
            'confirmation_start' => $proof['start'] ?? null,
            'checked_revision' => $effective ? ObjectiveRegister::verificationKey($period['period_revision'], $proof) : null,
        ]);

        return ['confirmation_start' => $proof['start'] ?? null, 'confirmation_value' => $proof['value'] ?? null];
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array<string,mixed>  $data
     */
    private function close(QualityObjective $objective, array $row, array $data): array
    {
        if ($data['progress_revision'] !== $row['progress_revision']) {
            throw ValidationException::withMessages(['progress_revision' => 'Os resultados ou as ligações mudaram. Reveja o objectivo antes de encerrar.']);
        }
        $track = collect($row['track']);
        $current = $track->firstWhere('closed', false);
        if (! $track->count() || $row['pending'] || $row['missing'] || ($current['met'] ?? null) === false) {
            throw ValidationException::withMessages(['conclusion' => 'Conclua os períodos em falta e o seguimento dos desvios antes de encerrar. Se o período em curso não cumpre a meta, aguarde o seu fim.']);
        }
        if ($current && $current['value'] === null && $objective->source === QualityObjective::MANUAL) {
            $track = $track->where('closed', true);
        }
        if ($track->isEmpty() || ($track->whereNotNull('value')->isEmpty() && ! $objective->ends_on?->lt(today()))) {
            throw ValidationException::withMessages(['conclusion' => 'Registe um resultado ou aguarde a data de fim para concluir sem avaliação.']);
        }
        if (($row['absent'] || $track->whereNotNull('value')->isEmpty()) && ! ($data['acknowledge_absence'] ?? false)) {
            throw ValidationException::withMessages(['acknowledge_absence' => 'Confirme os períodos sem medição e descreva a limitação na conclusão.']);
        }
        $end = min(today()->toDateString(), $track->last()['end']);
        $objective->fill(['status' => 'closed', 'conclusion' => $data['conclusion'], 'ends_on' => $end]);
        $objective->closed_at = now();
        $objective->closed_results = $track->map(fn (array $period): array => [
            ...Arr::only($period, ['start', 'from', 'value', 'detail', 'met', 'distance', 'correction_revision']),
            'end' => min($period['end'], $end), 'closed' => true,
        ])->values()->all();

        return ['note' => $data['conclusion'], 'ends_on' => $end, 'measured' => $track->whereNotNull('value')->count(), 'met' => $track->where('met', true)->count()];
    }

    private function reopen(QualityObjective $objective): array
    {
        $objective->status = 'active';
        $objective->closed_results = $objective->closed_at = $objective->conclusion = null;

        return [];
    }

    /** @param  array<string,mixed>  $source */
    public function attachCase(User $actor, VAPNonConformity $case, array $source): void
    {
        abort_unless($actor->can(QualityObjective::MANAGE) && $actor->can('view_occurrences'), 403);
        $objective = QualityObjective::query()->where('lab_id', $case->lab_id)->lockForUpdate()->findOrFail($source['id']);
        $row = $this->register->one($actor, $objective);
        $period = collect($row['track'])->firstWhere('start', $source['period_start']);
        if ($objective->status !== 'active' || $source['revision'] !== $row['progress_revision'] || ! ($period['pending'] ?? false)
            || collect($period['sources'])->contains('type', 'non_conformity')) {
            throw ValidationException::withMessages(['source' => 'O desvio mudou ou já tem um dossier. Volte ao objectivo antes de continuar.']);
        }
        $before = $objective->getRawOriginal();
        $detail = $this->period($objective, $actor, $row, 'link', [
            'operation' => 'link', 'period_start' => $period['start'], 'source_type' => 'non_conformity', 'source_id' => $case->id,
            'source_stamp' => $this->sources->source($actor, $case->lab_id, 'non_conformity', $case->id)['stamp'] ?? null,
        ]);
        $this->event($objective, $actor, 'link', $detail);
        abort_unless($objective->save(), 409);
        ISOActivityLog::recordQualityChange($objective->refresh(), $actor, 'link', self::EVENTS['link'], $before);
    }

    /** @param  array<string,mixed>  $detail */
    private function event(QualityObjective $objective, User $actor, string $operation, array $detail): void
    {
        $objective->workflow_revision++;
        $objective->events = [...($objective->events ?? []), [
            'operation' => $operation, 'label' => self::EVENTS[$operation], 'revision' => $objective->workflow_revision,
            'user_id' => $actor->id, 'by' => $actor->name, 'at' => now()->toIso8601String(), ...$detail,
        ]];
    }
}
