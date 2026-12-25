<?php

namespace App\Actions;

use App\Models\CompetencePlan;
use App\Models\ISOActivityLog;
use App\Models\PersonnelQualification;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\StaffAccountAccess;
use App\Services\StaffAccountHistory;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ManageCompetenceAuthorization
{
    public function __construct(private readonly StaffAccountAccess $accounts, private readonly StaffAccountHistory $history) {}

    /** @param Collection<int,CompetencePlan> $plans */
    public static function reserved(Collection $plans, PersonnelQualification $qualification): bool
    {
        return $plans->contains(fn (CompetencePlan $plan): bool => $plan->status !== 'cancelled'
            && self::overlaps($qualification->capability, $qualification->department_id, $plan->capability, $plan->department_id));
    }

    private static function overlaps(string $first, ?int $firstDepartment, string $second, ?int $secondDepartment): bool
    {
        return (trim($first) === '*' || trim($second) === '*' || mb_strtolower(trim($first)) === mb_strtolower(trim($second)))
            && (! $firstDepartment || ! $secondDepartment || $firstDepartment === $secondDepartment);
    }

    public function checkScope(int $lab, User $trainee, string $capability, ?int $department, ?int $renewal, ?int $except = null, bool $resuming = false): void
    {
        $other = CompetencePlan::query()->where('lab_id', $lab)->where('user_id', $trainee->id)->whereIn('status', [...CompetencePlan::OPEN, 'suspended'])
            ->when($except, fn ($query) => $query->whereKeyNot($except))->lockForUpdate()->get();
        foreach ($other as $plan) {
            if (! self::overlaps($plan->capability, $plan->department_id, $capability, $department)) {
                continue;
            }
            if ($plan->status === 'suspended') {
                if ($plan->qualification_id !== $renewal) {
                    throw ValidationException::withMessages(['capability' => $trainee->name.' · Autorização suspensa. Inicie a renovação a partir da ficha '.$plan->reference().'.']);
                }
            } elseif (! $resuming || $plan->renewal_of_id !== $renewal) {
                throw ValidationException::withMessages(['capability' => $trainee->name.' · Já existe formação em curso para esta actividade. Abra o plano '.$plan->reference().' para associar a nova necessidade.']);
            }
        }

        $held = PersonnelQualification::query()->where('lab_id', $lab)->where('user_id', $trainee->id)->orderBy('id')->lockForUpdate()->get();
        if ($renewal) {
            $previous = $held->find($renewal);
            if (! $previous || trim($previous->capability) !== $capability || $previous->department_id !== $department
                || (! $previous->is_active && ! CompetencePlan::query()->where('lab_id', $lab)->where('qualification_id', $previous->id)->where('status', 'suspended')->exists())) {
                throw ValidationException::withMessages(['renewal_of_id' => 'A autorização de origem mudou ou pertence a outra pessoa ou âmbito.']);
            }
        }
        foreach ($held as $row) {
            if ($row->id !== $renewal && $row->is_active && $row->monitoringStatus() !== 'expired'
                && self::overlaps($row->capability, $row->department_id, $capability, $department)) {
                throw ValidationException::withMessages(['capability' => $trainee->name.' · Já existe uma autorização para este âmbito. Inicie a renovação a partir da autorização actual.']);
            }
        }
    }

    /** @param array<string,mixed> $values */
    public function decide(CompetencePlan $plan, User $actor, string $op, array $values): void
    {
        abort_unless(CompetencePlan::manages($actor) && $actor->id !== $plan->user_id, 403);
        $this->accounts->authorizeUpdate($actor, $plan->user_id, []);
        $lab = VAPLab::query()->findOrFail($plan->lab_id);
        $history = $this->history->snapshot($plan->user_id);
        $before = $this->evidence($plan);
        if ($op === 'authorize') {
            $this->checkScope($plan->lab_id, $plan->trainee, $plan->capability, $plan->department_id, $plan->renewal_of_id, $plan->id);
            $qualification = PersonnelQualification::query()->create([
                'lab_id' => $plan->lab_id, 'user_id' => $plan->user_id, 'capability' => $plan->capability,
                'department_id' => $plan->department_id, 'qualified_by_id' => $actor->id,
                'authorized_from' => today(), 'authorized_until' => $values['authorized_until'],
                'training_completed_at' => $plan->trained_on, 'training_reference' => $plan->training_reference,
                'is_active' => true, 'notes' => $plan->reference().' · '.$values['reason'],
            ]);
            abort_unless($qualification->exists, 409);
            $plan->qualification_id = $qualification->id;
            $this->retirePrevious($plan, $actor);
        } else {
            $qualification = PersonnelQualification::query()->where('lab_id', $plan->lab_id)->where('user_id', $plan->user_id)
                ->where('capability', $plan->capability)->where('department_id', $plan->department_id)->lockForUpdate()->findOrFail($plan->qualification_id);
            if ($op === 'resume') {
                if ($qualification->authorized_until?->lt(today())) {
                    throw ValidationException::withMessages(['reason' => 'A autorização caducou. Abra um novo ciclo de formação.']);
                }
                $this->checkScope($plan->lab_id, $plan->trainee, $plan->capability, $plan->department_id, $qualification->id, resuming: true);
            }
            abort_unless($qualification->update(['is_active' => $op === 'resume']), 409);
        }
        $plan->status = match ($op) {
            'authorize', 'resume' => 'authorized',
            'suspend' => 'suspended',
            'withdraw' => 'withdrawn',
        };
        $saved = $qualification->fresh();
        abort_unless($saved && $saved->is_active === ($plan->status === 'authorized')
            && $saved->only($qualification->getFillable()) == $qualification->only($qualification->getFillable()), 409);
        $after = $this->evidence($plan);
        $audit = $this->history->record('personnel_qualifications', $actor, $lab, [
            'lab_id' => $plan->lab_id, 'target_user_id' => $plan->user_id, 'plan_id' => $plan->id,
            'decision' => $op, 'reason' => $values['reason'], 'old' => $before, 'new' => $after,
        ]);
        $this->history->assertPersisted([$audit], $plan->user_id, $history);
    }

    private function retirePrevious(CompetencePlan $plan, User $actor): void
    {
        if (! $plan->renewal_of_id) {
            return;
        }
        $prior = $plan->renewalOf()->lockForUpdate()->firstOrFail();
        abort_unless($prior->update(['is_active' => false]) && ! $prior->fresh()->is_active, 409);
        $previous = CompetencePlan::query()->where('lab_id', $plan->lab_id)->where('user_id', $plan->user_id)
            ->where('qualification_id', $prior->id)->lockForUpdate()->first();
        if ($previous) {
            $before = $previous->getRawOriginal();
            $previous->status = 'replaced';
            $previous->events = [...$previous->events, [
                'operation' => 'replace', 'by' => $actor->name, 'at' => now()->toIso8601String(), 'cycle' => $previous->cycle,
                'actor_id' => $actor->id, 'reason' => 'Substituída pela autorização '.$plan->reference().'.', 'next_id' => $plan->id,
            ]];
            abort_unless($previous->save(), 409);
            ISOActivityLog::recordQualityChange($previous->refresh(), $actor, 'replaced', 'Renovou a autorização', $before);
        }
    }

    /** @return list<array<string,mixed>> */
    private function evidence(CompetencePlan $plan): array
    {
        return PersonnelQualification::query()->where('lab_id', $plan->lab_id)->where('user_id', $plan->user_id)
            ->orderBy('id')->lockForUpdate()->get()->map(fn (PersonnelQualification $entry): array => $entry->getRawOriginal())->values()->all();
    }
}
