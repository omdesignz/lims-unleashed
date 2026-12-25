<?php

namespace App\Actions;

use App\Models\ISOActivityLog;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\EnvironmentalControl;
use App\Services\NonConformityEvidence;
use App\Services\ProficiencyControl;
use App\Services\ProficiencyFollowUp;
use App\Services\ProficiencyImpacts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HandleProficiencyFinding
{
    public function __construct(
        private readonly ProficiencyControl $control,
        private readonly EnvironmentalControl $people,
        private readonly ProficiencyFollowUp $followUp,
        private readonly ProficiencyImpacts $impacts,
        private readonly NonConformityEvidence $files,
    ) {}

    /** @param array<string,mixed> $values */
    public function execute(int $user, int $lab, int $id, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $id, $values): void {
            $actor = $this->control->operator($user, $lab);
            $round = $this->lock($lab, $id, $values['revision']);
            $op = $values['operation'];
            $row = ProficiencyFollowUp::rows($round)->get($values['key']);
            abort_unless($row, 404);
            $repeated = in_array($row['key'], $this->followUp->repeated($round, [$row['key']]), true);
            if (! in_array($op, ProficiencyFollowUp::steps($round, $row, $repeated), true)) {
                throw ValidationException::withMessages(['operation' => match (true) {
                    $round->isClosed() => 'A ronda está fechada. Reabra-a antes de mexer no seguimento.',
                    in_array($op, ['investigate', 'verify'], true) && ProficiencyFollowUp::mustEscalate($row, $repeated) => 'Este resultado trata-se numa não conformidade. Abra-a ou associe uma em aberto.',
                    default => 'A etapa mudou. Reveja o seguimento deste resultado.',
                }]);
            }
            $finding = $this->finding($round, $row);
            $details = match ($op) {
                'assess', 'assign' => $this->assign($finding, $actor, $values),
                'impact' => $this->impact($finding, $actor, $values),
                'exclude' => $this->exclude($finding, $actor, $values),
                'investigate' => $this->investigate($finding, $values),
                'link' => $this->link($finding, $actor, $values),
                'verify' => $this->verify($finding, $actor, $values),
                'return', 'reopen' => $this->reopen($finding, $values['reason']),
            };
            $this->record($finding, $actor, $op, $details, $values['attachment_files'] ?? []);
            $this->control->operator($user, $lab);
        }, 3);
    }

    private function lock(int $lab, int $id, string $revision): ProficiencyTest
    {
        $round = ProficiencyTest::where('lab_id', $lab)->lockForUpdate()->findOrFail($id);
        $round->setRelation('findings', $round->findings()->with('nonConformity')->lockForUpdate()->get());
        abort_if($round->findings->contains(fn (ProficiencyFinding $finding): bool => $finding->lab_id !== $lab), 404);
        if (! hash_equals($round->workRevision(), $revision)) {
            throw ValidationException::withMessages(['revision' => 'A ronda ou o seguimento mudou. Reabra a ronda antes de continuar.']);
        }

        return $round;
    }

    /** @param array<string,mixed> $row */
    private function finding(ProficiencyTest $round, array $row): ProficiencyFinding
    {
        return $row['finding'] ?? $round->findings()->create(['lab_id' => $round->lab_id, 'name' => $row['name'], 'name_key' => $row['key'], 'state' => 'open'])->refresh();
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function assign(ProficiencyFinding $finding, User $actor, array $values): array
    {
        $owner = $this->people->owner($finding->lab_id, $values['owner_id']);
        $finding->owner_id = $owner->id;
        $finding->due_on = $values['due_on'];
        $details = ['owner' => $owner->name, 'due_on' => $values['due_on']];
        if ($values['operation'] === 'assign') {
            if (! $finding->isDirty(['owner_id', 'due_on'])) {
                throw ValidationException::withMessages(['reason' => 'Não há alterações ao responsável ou ao prazo.']);
            }

            return $details + ['reason' => $values['reason']];
        }
        $finding->impact = $values['impact'];
        $finding->state = 'investigating';
        if (! empty($values['lot_ids'])) {
            $this->impacts->flag($finding, $actor, $values['lot_ids'], $values['impact']);
        }

        return $details + ['impact' => $values['impact'], 'lot_count' => count($values['lot_ids'] ?? [])];
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function impact(ProficiencyFinding $finding, User $actor, array $values): array
    {
        $this->impacts->flag($finding, $actor, $values['lot_ids'], $values['reason']);

        return ['lot_count' => count($values['lot_ids']), 'reason' => $values['reason']];
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function exclude(ProficiencyFinding $finding, User $actor, array $values): array
    {
        $this->impacts->exclude($finding, $actor, $values['impact_id'], $values['reason']);

        return Arr::only($values, ['reason', 'impact_id']);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function investigate(ProficiencyFinding $finding, array $values): array
    {
        $reopened = collect($finding->events)->whereIn('operation', ['return', 'reopen'])->last();
        if ($reopened && $values['corrected_on'] < substr($reopened['at'], 0, 10)) {
            throw ValidationException::withMessages(['corrected_on' => 'A nova correcção não pode ser anterior à reabertura da investigação.']);
        }
        $finding->forceFill(Arr::only($values, ['cause', 'correction', 'corrected_on', 'rationale']));
        $finding->state = 'verification';

        return Arr::only($values, ['cause', 'correction', 'corrected_on', 'rationale']);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function link(ProficiencyFinding $finding, User $actor, array $values): array
    {
        abort_unless($actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);
        $case = VAPNonConformity::where('lab_id', $finding->lab_id)->lockForUpdate()->findOrFail($values['non_conformity_id']);
        if (! in_array($case->status, ['opened', 'in_progress'], true) || $case->verified_at || $case->workflow_revision !== (int) $values['case_revision']) {
            throw ValidationException::withMessages(['non_conformity_id' => 'O dossier mudou. Escolha uma não conformidade em aberto.']);
        }
        $finding->non_conformity_id = $case->id;

        return ['number' => $case->nc_number, 'reason' => $values['reason']];
    }

    /**
     * One non-conformity takes every result of the round still without one.
     *
     * @param  array<string,mixed>  $source
     */
    public function attachCase(User $actor, VAPNonConformity $case, array $source): void
    {
        abort_unless($actor->can('view_proficiency_tests'), 403);
        try {
            $round = $this->lock((int) $case->lab_id, $source['id'], $source['revision']);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['source' => 'A ronda mudou. Volte a ela antes de criar a não conformidade.']);
        }
        $rows = $round->isClosed() ? collect() : ProficiencyFollowUp::pending($round)->filter(fn (array $row): bool => ! $row['finding']?->non_conformity_id);
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['source' => 'Os resultados desta ronda já estão tratados ou noutra não conformidade.']);
        }
        foreach ($rows as $row) {
            $finding = $this->finding($round, $row);
            $finding->non_conformity_id = $case->id;
            $this->record($finding, $actor, 'link', ['number' => $case->nc_number, 'reason' => 'Não conformidade aberta a partir da ronda.']);
        }
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function verify(ProficiencyFinding $finding, User $actor, array $values): array
    {
        $evidence = match ($values['evidence']) {
            'chart' => $this->control->confirmed($actor, $finding, $values['evidence_id']),
            'round' => $this->laterRound($finding, $values['evidence_id']),
            'document' => [],
        };
        $finding->forceFill(['state' => 'verified', 'verified_by_id' => $actor->id, 'verified_at' => now(), 'verification' => $values['verification']]);

        return ['evidence' => $values['evidence'], ...$evidence, 'reason' => $values['verification']];
    }

    /** @return array{round_id: int, label: string} */
    private function laterRound(ProficiencyFinding $finding, int $id): array
    {
        $round = ProficiencyTest::where('lab_id', $finding->lab_id)->sharedLock()->find($id);
        $cell = $round ? collect($round->ownResults())->firstWhere('name_key', $finding->name_key) : null;
        if (! $round || $round->id === $finding->proficiency_test_id || ($cell['outcome'] ?? null) !== 'satisfactory'
            || $round->deadlineDate()?->toDateString() < $finding->corrected_on->toDateString()) {
            throw ValidationException::withMessages(['evidence_id' => 'Escolha uma ronda posterior à correcção, com resultado satisfatório neste parâmetro.']);
        }

        return ['round_id' => $round->id, 'label' => $round->round_reference];
    }

    /** @return array<string,mixed> */
    private function reopen(ProficiencyFinding $finding, string $reason): array
    {
        if ($finding->verified_at) {
            ProficiencyImpacts::flagAgain($finding->lab_id, finding: $finding->id);
        }
        $finding->forceFill([
            'state' => 'investigating', 'verified_at' => null, 'verified_by_id' => null, 'verification' => null,
            'cause' => null, 'correction' => null, 'corrected_on' => null, 'rationale' => null,
        ]);

        return ['reason' => $reason];
    }

    /** @param array<string,mixed> $details
     * @param list<UploadedFile> $attachments */
    private function record(ProficiencyFinding $finding, User $actor, string $op, array $details, array $attachments = []): void
    {
        $before = $finding->getRawOriginal();
        $finding->events = [...$finding->events, [
            'operation' => $op, 'by' => $actor->name, 'actor_id' => $actor->id, 'at' => now()->toIso8601String(),
            'details' => $details, 'files' => $this->files->add($finding, $attachments),
        ]];
        abort_unless($finding->save(), 409);
        ISOActivityLog::recordQualityChange($finding->refresh(), $actor, $op, ProficiencyFinding::EVENTS[$op].": {$finding->name}.", $before, $details['reason'] ?? null);
    }
}
