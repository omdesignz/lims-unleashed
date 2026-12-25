<?php

namespace App\Actions;

use App\Models\EnvironmentalPlan;
use App\Models\ISOActivityLog;
use App\Services\EnvironmentalControl;
use App\Support\EnvironmentalLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaveEnvironmentalPlan
{
    public function __construct(private readonly EnvironmentalControl $control) {}

    /** @param array<string,mixed> $values */
    public function execute(int $user, int $lab, ?int $id, array $values): EnvironmentalPlan
    {
        return DB::transaction(function () use ($user, $lab, $id, $values): EnvironmentalPlan {
            $actor = $this->control->operator($user, $lab);
            $plan = $id ? EnvironmentalPlan::where('lab_id', $lab)->lockForUpdate()->findOrFail($id)
                : new EnvironmentalPlan(['lab_id' => $lab]);
            if ($id && ! hash_equals($plan->revision(), $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'O plano mudou. Volte a abrir o ponto.']);
            }
            $before = $plan->getRawOriginal();
            $operation = $values['operation'];
            if ($operation === 'configure') {
                $area = Str::squish($values['area']);
                $location = Str::squish((string) ($values['location'] ?? ''));
                $location = $location === '' ? null : $location;
                if ($id && ($plan->area !== $area || $plan->location !== $location)) {
                    throw ValidationException::withMessages(['area' => 'Crie um novo ponto para monitorizar outra localização.']);
                }
                if (! $id && EnvironmentalPlan::where('lab_id', $lab)->where('point_key', EnvironmentalControl::lockPoint($lab, $area, $location))->exists()) {
                    throw ValidationException::withMessages(['location' => 'Já existe um plano neste ponto. Reveja o plano existente.']);
                }
                $limits = EnvironmentalLimits::limits($values);
                if (! $limits) {
                    throw ValidationException::withMessages(['limits' => 'Defina pelo menos um limite de controlo.']);
                }
                $this->control->owner($lab, $values['owner_id']);
                if ($plan->equipment_id || isset($values['equipment_id'])) {
                    abort_unless($actor->can('view_iequipments'), 403);
                }
                if (isset($values['equipment_id'])) {
                    $this->control->instrument($actor, $lab, $values['equipment_id'], $values['equipment_revision']);
                }
                $plan->fill([
                    'area' => $area, 'location' => $location, 'owner_id' => $values['owner_id'],
                    'interval_minutes' => $values['interval_minutes'], 'equipment_id' => $values['equipment_id'] ?? null,
                    'instructions' => $values['instructions'] ?? null,
                ]);
                if (! $id || $plan->limits != $limits) {
                    $plan->limits = $limits;
                }
                if ($id && ! $plan->isDirty()) {
                    throw ValidationException::withMessages(['reason' => 'Não há alterações ao plano.']);
                }
            } else {
                $active = $operation === 'resume';
                if ($plan->active === $active) {
                    throw ValidationException::withMessages(['operation' => 'O estado do ponto já mudou.']);
                }
                if ($active) {
                    $this->control->owner($lab, (int) $plan->owner_id);
                    if ($plan->equipment_id) {
                        $this->control->instrument($actor, $lab, $plan->equipment_id, $values['equipment_revision'] ?? null);
                    }
                }
                $plan->active = $active;
            }

            $plan->version = ($plan->version ?? 0) + 1;
            $plan->effective_at = now()->startOfMinute();
            abort_unless($plan->save(), 409);
            $plan->refresh();
            $event = match ($operation) {
                'pause' => 'Suspendeu a monitorização',
                'resume' => 'Retomou a monitorização',
                default => $id ? 'Reviu o plano ambiental' : 'Definiu o plano ambiental',
            };
            ISOActivityLog::recordQualityChange($plan, $actor, $operation, $event, $before, $values['reason'] ?? null);
            $this->control->operator($user, $lab);

            return $plan;
        }, 3);
    }
}
