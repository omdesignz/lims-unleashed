<?php

namespace App\Actions;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\EnvironmentalControl;
use App\Services\EnvironmentalImpacts;
use App\Services\EquipmentLinks;
use App\Services\NonConformityEvidence;
use App\Support\EnvironmentalMonitoring;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HandleEnvironmentalDeviation
{
    private const STEPS = [
        'open' => ['contain', 'link', 'impact', 'exclude'],
        'investigating' => ['investigate', 'assign', 'link', 'impact', 'exclude'],
        'verification' => ['verify', 'return', 'assign', 'link', 'impact', 'exclude'],
        'verified' => ['reopen'],
    ];

    public function __construct(
        private readonly EnvironmentalControl $control,
        private readonly EnvironmentalImpacts $impacts,
        private readonly EnvironmentalMonitoring $monitoring,
        private readonly NonConformityEvidence $files,
    ) {}

    /** @param array<string,mixed> $values */
    public function execute(int $user, int $lab, int $id, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $id, $values): void {
            $actor = $this->control->operator($user, $lab);
            $op = $values['operation'];
            $source = $this->lock($lab, $id, $values['revision']);
            $deviation = $source->deviation;
            if (! in_array($op, self::STEPS[$deviation->state], true)) {
                throw ValidationException::withMessages(['operation' => 'A etapa mudou. Reveja o seguimento deste desvio.']);
            }
            $details = match ($op) {
                'contain', 'assign' => $this->assign($source, $actor, $values),
                'impact' => $this->impact($deviation, $actor, $values),
                'exclude' => $this->exclude($deviation, $actor, $values),
                'investigate' => $this->investigate($source, $values),
                'link' => $this->link($deviation, $actor, $values),
                'verify' => $this->verify($source, $actor, $values),
                'return', 'reopen' => $this->reopen($deviation, $values['reason']),
            };
            $this->record($deviation, $actor, $op, $details, $values['attachment_files'] ?? []);
            $this->control->operator($user, $lab);
        }, 3);
    }

    private function lock(int $lab, int $id, string $revision): EnvironmentalCondition
    {
        $source = EnvironmentalCondition::where('lab_id', $lab)->lockForUpdate()->findOrFail($id);
        $deviation = $source->deviation()->lockForUpdate()->first();
        abort_if($deviation && $deviation->lab_id !== $lab, 404);
        $source->setRelation('deviation', $deviation);
        if ($source->status !== 'critical' || ! hash_equals($source->workRevision(), $revision)) {
            throw ValidationException::withMessages(['revision' => 'A leitura ou o seguimento mudou. Reabra o desvio.']);
        }
        if (! $deviation) {
            $source->setRelation('deviation', $source->deviation()->create(['lab_id' => $lab, 'state' => 'open'])->refresh());
        }

        return $source;
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function assign(EnvironmentalCondition $source, User $actor, array $values): array
    {
        $deviation = $source->deviation;
        $owner = $this->control->owner($source->lab_id, $values['owner_id']);
        $deviation->owner_id = $owner->id;
        $deviation->due_on = $values['due_on'];
        $details = ['owner' => $owner->name, 'due_on' => $values['due_on']];
        if ($values['operation'] === 'assign') {
            if (! $deviation->isDirty(['owner_id', 'due_on'])) {
                throw ValidationException::withMessages(['reason' => 'Não há alterações ao responsável ou ao prazo.']);
            }

            return $details + ['reason' => $values['reason']];
        }
        if (Carbon::parse($values['affected_from'])->gt($source->recorded_at)) {
            throw ValidationException::withMessages(['affected_from' => 'O período de impacto deve incluir a leitura que originou o desvio.']);
        }
        $deviation->forceFill(Arr::only($values, ['containment', 'affected_from', 'impact']));
        $deviation->state = 'investigating';
        if (! empty($values['lot_ids'])) {
            $this->impacts->flag($deviation, $actor, $values['lot_ids'], $values['impact']);
        }

        return $details + ['lot_count' => count($values['lot_ids'] ?? [])];
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function impact(EnvironmentalDeviation $deviation, User $actor, array $values): array
    {
        $this->impacts->flag($deviation, $actor, $values['lot_ids'], $values['reason']);

        return ['lot_count' => count($values['lot_ids']), 'reason' => $values['reason']];
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function exclude(EnvironmentalDeviation $deviation, User $actor, array $values): array
    {
        $this->impacts->exclude($deviation, $actor, $values['impact_id'], $values['reason']);

        return Arr::only($values, ['reason', 'impact_id']);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function investigate(EnvironmentalCondition $source, array $values): array
    {
        $deviation = $source->deviation;
        $corrected = Carbon::parse($values['corrected_at']);
        $earliest = $source->correctionNotBefore();
        if ($corrected->lt($earliest->copy()->startOfMinute())) {
            throw ValidationException::withMessages(['corrected_at' => 'A correcção não pode anteceder o desvio nem a última reabertura da investigação.']);
        }
        if ($deviation->non_conformity_id && $values['disposition'] !== 'escalate') {
            throw ValidationException::withMessages(['disposition' => 'O desvio já está associado a uma não conformidade.']);
        }
        $deviation->forceFill(Arr::only($values, ['cause', 'correction', 'disposition', 'rationale']));
        $deviation->corrected_at = $corrected->max($earliest);
        $deviation->state = 'verification';

        return $deviation->only(['cause', 'correction', 'disposition', 'rationale', 'corrected_at']);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function link(EnvironmentalDeviation $deviation, User $actor, array $values): array
    {
        abort_unless($actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);
        $case = VAPNonConformity::where('lab_id', $deviation->lab_id)->lockForUpdate()->findOrFail($values['non_conformity_id']);
        if (! in_array($case->status, ['opened', 'in_progress'], true) || $case->verified_at
            || $case->workflow_revision !== (int) $values['case_revision']) {
            throw ValidationException::withMessages(['non_conformity_id' => 'O dossier mudou. Escolha uma não conformidade em aberto.']);
        }
        $this->associate($deviation, $case);

        return ['reason' => $values['reason']];
    }

    private function associate(EnvironmentalDeviation $deviation, VAPNonConformity $case): void
    {
        if ($deviation->verified_at || $deviation->non_conformity_id) {
            throw ValidationException::withMessages(['source' => 'O desvio já foi verificado ou tem uma não conformidade associada.']);
        }
        $deviation->non_conformity_id = $case->id;
        if ($deviation->disposition === 'local') {
            $deviation->disposition = 'escalate';
        }
    }

    /** @param array<string,mixed> $source */
    public function attachCase(User $actor, VAPNonConformity $case, array $source): void
    {
        abort_unless($actor->can('view_temperatures'), 403);
        try {
            $reading = $this->lock((int) $case->lab_id, $source['id'], $source['revision']);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['source' => 'O desvio mudou. Volte à leitura antes de criar a não conformidade.']);
        }
        $this->associate($reading->deviation, $case);
        $this->record($reading->deviation, $actor, 'link', ['reason' => 'Não conformidade aberta a partir da leitura.']);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function verify(EnvironmentalCondition $source, User $actor, array $values): array
    {
        $deviation = $source->deviation;
        if ($deviation->disposition === 'escalate' && ! $deviation->non_conformity_id) {
            throw ValidationException::withMessages(['operation' => 'Associe a não conformidade indicada na investigação.']);
        }
        EquipmentLinks::ensureAnswered($source->lab_id, 'environmental_condition', $source->id, 'operation');
        $recovery = $this->monitoring->recovery($source, $this->monitoring->currentPlan($source, true), true);
        $reading = $recovery['reading'];
        if ($recovery['issue'] || $reading->id !== (int) $values['recovery_id']
            || ! hash_equals($reading->revision(), $values['recovery_revision'])) {
            throw ValidationException::withMessages(['recovery_id' => $recovery['issue'] ?? 'A leitura de confirmação mudou. Reveja a última medição.']);
        }
        $deviation->forceFill([
            'state' => 'verified', 'verified_by_id' => $actor->id, 'verified_at' => now(),
            'recovery_id' => $reading->id, 'verification' => $values['verification'],
        ]);

        return ['recovery_id' => $reading->id, 'revision' => $reading->revision(), 'reason' => $values['verification']];
    }

    /** @return array<string,mixed> */
    private function reopen(EnvironmentalDeviation $deviation, string $reason): array
    {
        if ($deviation->verified_at) {
            if ($deviation->non_conformity_id && VAPNonConformity::withTrashed()->where('lab_id', $deviation->lab_id)
                ->whereKey($deviation->non_conformity_id)->whereNotNull('verified_at')->exists()) {
                throw ValidationException::withMessages(['operation' => 'Reabra primeiro a não conformidade cuja eficácia já foi verificada.']);
            }
            EnvironmentalImpacts::flagAgain($deviation->lab_id, deviation: $deviation->id);
        }
        $deviation->forceFill([
            'state' => 'investigating', 'verified_at' => null, 'verified_by_id' => null, 'verification' => null,
            'recovery_id' => null, 'cause' => null, 'correction' => null, 'corrected_at' => null, 'disposition' => null, 'rationale' => null,
        ]);

        return ['reason' => $reason];
    }

    /** @param array<string,mixed> $details
     * @param list<UploadedFile> $attachments */
    private function record(EnvironmentalDeviation $deviation, User $actor, string $op, array $details, array $attachments = []): void
    {
        $before = $deviation->getRawOriginal();
        $deviation->events = [...$deviation->events, [
            'operation' => $op, 'by' => $actor->name, 'actor_id' => $actor->id, 'at' => now()->toIso8601String(),
            'details' => $details, 'files' => $this->files->add($deviation, $attachments),
        ]];
        abort_unless($deviation->save(), 409);
        ISOActivityLog::recordQualityChange($deviation->refresh(), $actor, $op, EnvironmentalDeviation::EVENTS[$op], $before, $details['reason'] ?? null);
    }
}
