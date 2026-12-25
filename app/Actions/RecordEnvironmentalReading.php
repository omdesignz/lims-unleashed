<?php

namespace App\Actions;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\EnvironmentalPlan;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Services\EnvironmentalControl;
use App\Services\EquipmentLinks;
use App\Support\EnvironmentalLimits;
use App\Support\EquipmentMetrologyGate;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RecordEnvironmentalReading
{
    private const EVENTS = [
        'created' => ['add_temperatures', 'Registou uma leitura ambiental'],
        'updated' => ['edit_temperatures', 'Corrigiu uma leitura ambiental'],
        'archived' => ['delete_temperatures', 'Arquivou uma leitura ambiental'],
    ];

    public function __construct(private readonly EnvironmentalControl $control, private readonly EquipmentMetrologyGate $equipment) {}

    /** @param array<string,mixed> $values */
    public function execute(int $user, int $lab, ?int $id, string $event, array $values): EnvironmentalCondition
    {
        return DB::transaction(function () use ($user, $lab, $id, $event, $values): EnvironmentalCondition {
            [$permission, $description] = self::EVENTS[$event];
            $actor = $this->control->operator($user, $lab, $permission);
            $record = $id ? EnvironmentalCondition::where('lab_id', $lab)->lockForUpdate()->findOrFail($id)
                : new EnvironmentalCondition(['lab_id' => $lab, 'recorded_by_id' => $actor->id]);
            if ($id && ! hash_equals($record->revision(), $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'A leitura mudou. Reabra a versão actual antes de continuar.']);
            }
            if ($id && ($record->follow_up_id || $record->followUps()->exists()
                || $record->deviation()->exists() || EnvironmentalDeviation::recoveryIds($lab, [$id])
                || EquipmentLinks::linkedIds($lab, 'environmental_condition', [$id]))) {
                throw ValidationException::withMessages(['revision' => 'A leitura é evidência de seguimento. Registe uma nova medição para preservar o histórico.']);
            }

            $before = $record->getRawOriginal();
            if ($event === 'archived') {
                abort_unless($record->delete(), 409);
            } else {
                $this->prepare($record, $actor, $values);
                $record->status = $record->evaluateStatus();
                if ($id && ! $record->isDirty()) {
                    throw ValidationException::withMessages(['reason' => 'Não há alterações para guardar.']);
                }
                abort_unless($record->save(), 409);
                $record->refresh();
            }

            ISOActivityLog::recordQualityChange($record, $actor, $event, $description, $before, $values['reason'] ?? null);
            $this->control->operator($user, $lab, $permission);

            return $record;
        }, 3);
    }

    /** @param array<string,mixed> $values */
    private function prepare(EnvironmentalCondition $record, User $actor, array $values): void
    {
        $at = Carbon::parse($values['recorded_at']);
        $lab = $record->lab_id;
        $planId = isset($values['plan_id']) ? (int) $values['plan_id'] : $record->plan_id;
        $equipmentId = isset($values['equipment_id']) ? (int) $values['equipment_id'] : $record->equipment_id;
        $area = Str::squish($values['area'] ?? $record->area ?? '');
        $location = Str::squish((string) (array_key_exists('location', $values) ? $values['location'] : $record->location));
        $location = $location === '' ? null : $location;
        if ($record->exists) {
            if ($record->plan_id !== $planId || $record->equipment_id !== $equipmentId) {
                throw ValidationException::withMessages(['revision' => 'A correcção não pode trocar o plano nem o instrumento.']);
            }
            if ($record->recorded_at->format('Y-m-d\TH:i') === $values['recorded_at']) {
                $at = $record->recorded_at;
            }
            if (($record->plan_id || $record->equipment_id) && ! $at->equalTo($record->recorded_at)) {
                throw ValidationException::withMessages(['recorded_at' => 'A hora faz parte da evidência do plano ou do instrumento. Registe uma nova leitura.']);
            }
        }

        $limits = Arr::only($values, EnvironmentalLimits::FIELDS);
        if ($planId) {
            $plan = EnvironmentalPlan::where('lab_id', $lab)->lockForUpdate()->findOrFail($planId);
            if (! $record->exists) {
                if (! $plan->active || ! hash_equals($plan->revision(), $values['plan_revision'])) {
                    throw ValidationException::withMessages(['plan_id' => 'O plano mudou ou foi suspenso. Volte a abrir o ponto.']);
                }
                if (isset($values['round_due_at'])) {
                    $this->confirmRound($plan, $at, $values['round_due_at']);
                }
                if ($at->lt($plan->effective_at)) {
                    throw ValidationException::withMessages(['recorded_at' => 'A leitura é anterior à versão actual do plano.']);
                }
                if ($plan->equipment_id && $equipmentId !== $plan->equipment_id) {
                    throw ValidationException::withMessages(['equipment_id' => 'Confirme o equipamento definido no plano.']);
                }
                $record->plan_id = $plan->id;
                $record->plan_version = $plan->version;
                $snapshot = $plan->limits;
            } else {
                $snapshot = $record->only(EnvironmentalLimits::FIELDS);
            }
            if ((filled($values['area'] ?? null) && $area !== $plan->area)
                || (array_key_exists('location', $values) && $location !== $plan->location)) {
                throw ValidationException::withMessages(['plan_id' => 'A área e a localização têm de corresponder ao ponto.']);
            }
            $area = $plan->area;
            $location = $plan->location;
        } elseif (! $record->exists || $record->area !== $area || $record->location !== $location) {
            if (EnvironmentalPlan::where('lab_id', $lab)->where('point_key', EnvironmentalControl::lockPoint($lab, $area, $location))->exists()) {
                throw ValidationException::withMessages(['plan_id' => 'Este ponto tem um plano. Seleccione-o para aplicar os respectivos limites.']);
            }
        }

        if (isset($values['follow_up_id'])) {
            $source = $this->confirmationSource($record, $values, $area, $location, $at);
            $record->follow_up_id = $source->id;
            $snapshot = EnvironmentalLimits::confirmation($snapshot ?? [], $source->only(EnvironmentalLimits::FIELDS));
        }

        if (isset($snapshot)) {
            $limits = $this->validatedLimits($snapshot, $values);
        }

        if (! $record->exists && $equipmentId) {
            $item = $this->control->instrument($actor, $lab, $equipmentId, $values['equipment_revision'] ?? null);
            $record->equipment_id = $item->id;
            $record->equipment_snapshot = $this->equipment->evidence($item->id, $lab, checked: collect([$item->id => $item]))
                + ['release' => EnvironmentalControl::releaseAtReading($item, $at)];
        }

        $record->fill([
            'area' => $area, 'location' => $location, 'recorded_at' => $at,
            ...Arr::only($values, [...array_keys(EnvironmentalLimits::CHANNELS), 'notes']), ...$limits,
        ]);
    }

    private function confirmRound(EnvironmentalPlan $plan, Carbon $at, string $expected): void
    {
        $current = EnvironmentalPlan::schedule($plan->lab_id)->whereKey($plan->id)->toBase()->first();
        $due = Carbon::parse($current->due_at);
        if (! $due->equalTo(Carbon::parse($expected)) || $due->isFuture()) {
            throw ValidationException::withMessages(['round_due_at' => 'Este ponto já foi medido ou o horário mudou. Actualize a ronda antes de continuar.']);
        }
        if ($at->lt($due->copy()->startOfMinute())) {
            throw ValidationException::withMessages(['recorded_at' => 'A leitura é anterior ao horário desta ronda. Use o registo individual para medições anteriores.']);
        }
    }

    /** @param array<string,mixed> $values */
    private function confirmationSource(EnvironmentalCondition $record, array $values, string $area, ?string $location, Carbon $at): EnvironmentalCondition
    {
        $source = EnvironmentalCondition::where('lab_id', $record->lab_id)->lockForUpdate()->findOrFail($values['follow_up_id']);
        if ($record->exists || $source->status !== 'critical' || $source->deviation?->verified_at
            || ! hash_equals($source->workRevision(), $values['follow_up_revision'])
            || EnvironmentalPlan::pointKey($source->area, $source->location) !== EnvironmentalPlan::pointKey($area, $location)) {
            throw ValidationException::withMessages(['follow_up_id' => 'O seguimento mudou. Reabra o desvio e confirme o ponto.']);
        }
        if ($at->lte($source->deviation?->corrected_at ?? $source->correctionNotBefore())) {
            throw ValidationException::withMessages(['recorded_at' => 'A medição de confirmação tem de ser posterior à leitura e à correcção.']);
        }

        return $source;
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $values
     * @return array<string,mixed>
     */
    private function validatedLimits(array $snapshot, array $values): array
    {
        foreach (EnvironmentalLimits::limits($values) as $key => $limit) {
            if ($limit !== ($snapshot[$key] ?? null)) {
                throw ValidationException::withMessages(['plan_id' => 'Os limites não correspondem à versão do plano ou ao desvio original.']);
            }
        }
        foreach (EnvironmentalLimits::CHANNELS as $field => [$lower, $upper, $label]) {
            if (isset($snapshot[$lower]) || isset($snapshot[$upper])) {
                if (! isset($values[$field])) {
                    throw ValidationException::withMessages([$field => "Este ponto exige a medição de {$label}."]);
                }
            } elseif (isset($values[$field])) {
                throw ValidationException::withMessages(['plan_id' => "O ponto não tem limites para {$label}. Reveja o plano antes de incluir a medição."]);
            }
        }

        return $snapshot;
    }
}
