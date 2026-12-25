<?php

namespace App\Actions;

use App\Models\ISOActivityLog;
use App\Models\ProficiencyPlan;
use App\Services\EnvironmentalControl;
use App\Services\ProficiencyControl;
use App\Services\ProficiencyCoverage;
use App\Support\ProficiencyPerformance;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaveProficiencyPlan
{
    public function __construct(
        private readonly ProficiencyControl $control,
        private readonly EnvironmentalControl $people,
        private readonly ProficiencyCoverage $coverage,
    ) {}

    /** @param array<string,mixed> $values */
    public function execute(int $user, int $lab, ?int $id, array $values): ProficiencyPlan
    {
        return DB::transaction(function () use ($user, $lab, $id, $values): ProficiencyPlan {
            $actor = $this->control->operator($user, $lab);
            $plan = $id ? ProficiencyPlan::where('lab_id', $lab)->lockForUpdate()->findOrFail($id) : new ProficiencyPlan(['lab_id' => $lab, 'active' => true]);
            if ($id && ! hash_equals($plan->revision(), $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'O plano mudou. Volte a abrir esta linha.']);
            }
            $before = $plan->getRawOriginal();
            $operation = $values['operation'];
            if ($operation === 'configure') {
                $this->configure($plan, $values);
            } else {
                $active = $operation === 'resume';
                if ($plan->active === $active) {
                    throw ValidationException::withMessages(['operation' => 'O estado desta linha já mudou.']);
                }
                $plan->active = $active;
            }

            abort_unless($plan->save(), 409);
            $plan->refresh();
            $event = match ($operation) {
                'pause' => 'Suspendeu a participação em ',
                'resume' => 'Retomou a participação em ',
                default => $id ? 'Reviu o plano de participação de ' : 'Incluiu no plano de participação ',
            };
            ISOActivityLog::recordQualityChange($plan, $actor, $operation, $event.$plan->parameter.'.', $before, $values['reason'] ?? null);
            $this->control->operator($user, $lab);

            return $plan;
        }, 3);
    }

    /** @param array<string,mixed> $values */
    private function configure(ProficiencyPlan $plan, array $values): void
    {
        $scope = array_map(fn (?string $text): ?string => Str::squish((string) $text) ?: null, Arr::only($values, ['parameter', 'matrix', 'method']) + ['matrix' => null, 'method' => null]);
        if ($plan->exists && ProficiencyPerformance::nameKey($plan->parameter) !== ProficiencyPerformance::nameKey($scope['parameter'])
            && ($entry = $this->coverage->entries($plan->lab_id)->firstWhere('id', $plan->id)) && ($entry['last'] || $entry['next'])) {
            throw ValidationException::withMessages(['parameter' => 'Esta linha já tem rondas. Crie outra para um parâmetro diferente.']);
        }
        if (ProficiencyPlan::withTrashed()->where('lab_id', $plan->lab_id)->where('scope_key', ProficiencyPlan::scopeKey(...$scope))->whereKeyNot($plan->id ?? 0)->exists()) {
            throw ValidationException::withMessages(['parameter' => 'Este parâmetro já está no plano, com a mesma matriz e o mesmo método.']);
        }
        $this->people->owner($plan->lab_id, $values['owner_id']);
        $plan->fill([...$scope, 'unit' => $values['unit'] ?? null, ...Arr::only($values, ['owner_id', 'interval_months', 'rationale']), 'alternative' => $values['alternative'] ?? null]);
        if ($plan->exists && ! $plan->isDirty()) {
            throw ValidationException::withMessages(['reason' => 'Não há alterações ao plano.']);
        }
    }
}
