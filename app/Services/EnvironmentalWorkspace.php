<?php

namespace App\Services;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\EnvironmentalPlan;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Support\EnvironmentalLimits;
use App\Support\EnvironmentalMonitoring;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class EnvironmentalWorkspace
{
    public function __construct(
        private readonly EnvironmentalMonitoring $monitoring,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly EquipmentLinks $links,
        private readonly EnvironmentalImpacts $impacts,
    ) {}

    /** @return list<array{id:int,name:string}> */
    public function team(User $user, int $lab): array
    {
        return $user->can('edit_temperatures') && ! session()->has('impersonate')
            ? $this->ownership->eligibleUsers($lab)->orderBy('name')->get(['id', 'name'])->toArray() : [];
    }

    /** @return list<array<string,mixed>> */
    public function plans(User $user, int $lab, ?int $focus = null): array
    {
        $canSeeEquipment = $user->can('view_iequipments');
        $plans = EnvironmentalPlan::schedule($lab)->orderByDesc('active')->orderBy('due_at')->orderBy('area')->orderBy('location')->get();
        $devices = InventoryItem::forLaboratory($lab)->equipment()->with('equipmentControl')
            ->whereKey($plans->pluck('equipment_id')->filter()->unique()->all())->get()
            ->filter(fn (InventoryItem $item) => ! $item->equipmentControl || $item->equipmentControl->lab_id === $lab)->keyBy('id');
        $open = EnvironmentalCondition::where('lab_id', $lab)->unresolved()->whereNotNull('plan_id')
            ->groupBy('plan_id')->toBase()->selectRaw('plan_id, count(*) as total, min(id) as first_id')->get()->keyBy('plan_id');

        return $plans->map(function (EnvironmentalPlan $plan) use ($canSeeEquipment, $devices, $open, $focus): array {
            $device = $devices->get($plan->equipment_id);
            $option = $device ? EquipmentLinks::option($device) : null;
            $due = $plan->active ? Carbon::parse($plan->due_at) : null;
            $deviations = $open->get($plan->id);
            $plan->offsetUnset('due_at');
            $plan->syncOriginal();

            return [
                ...$plan->only(['id', 'area', 'location', 'owner_id', 'interval_minutes', 'version', 'active', 'limits', 'instructions', 'effective_at']),
                'owner' => $plan->owner?->name, 'revision' => $plan->revision(),
                'equipment_required' => (bool) $plan->equipment_id, 'equipment' => $canSeeEquipment ? $option : null,
                'unavailable' => $plan->equipment_id && (! $option || ! $option['ready']),
                'due_at' => $due?->toIso8601String(), 'due' => (bool) $due?->lte(now()),
                'open_count' => (int) ($deviations->total ?? 0), 'first_open' => $deviations->first_id ?? null,
                'history' => $plan->id === $focus ? $this->planHistory($plan) : [],
            ];
        })->sortBy(fn (array $row): int => match (true) {
            $row['open_count'] > 0 => 0, ! $row['active'] => 4, $row['unavailable'] => 1, $row['due'] => 2, default => 3,
        })->values()->all();
    }

    /** @return list<array<string,mixed>> */
    private function planHistory(EnvironmentalPlan $plan): array
    {
        return $plan->history()->with('causer:id,name')->get()->map(function (ISOActivityLog $event): array {
            $after = $event->attribute_changes['attributes'] ?? [];

            return [
                'version' => $after['version'] ?? null, 'at' => $event->created_at, 'by' => $event->causer?->name,
                'description' => $event->description, 'reason' => $event->properties['reason'] ?? null,
                'interval_minutes' => $after['interval_minutes'] ?? null,
                'limits' => is_string($after['limits'] ?? null) ? json_decode($after['limits'], true) : ($after['limits'] ?? []),
            ];
        })->all();
    }

    /** @return array<string,mixed> */
    public function queue(int $lab): array
    {
        $query = EnvironmentalCondition::where('lab_id', $lab)->unresolved();
        $total = (clone $query)->count();
        $rows = $query->with(['deviation.owner:id,name', 'plan.owner:id,name'])
            ->orderByRaw('(select due_on from environmental_deviations d where d.condition_id = environmental_conditions.id and d.lab_id = environmental_conditions.lab_id) asc nulls first')
            ->oldest('recorded_at')->oldest('id')->limit(5)->get();

        return [
            'total' => $total,
            'rows' => $rows->map(fn (EnvironmentalCondition $reading): array => [
                ...$reading->only(['id', 'area', 'location', 'recorded_at', ...array_keys(EnvironmentalLimits::CHANNELS), ...EnvironmentalLimits::FIELDS]),
                'state' => $reading->deviation?->state ?? 'open',
                'owner' => $reading->deviation?->owner?->name ?? $reading->plan?->owner?->name,
                'due_on' => $reading->deviation?->due_on?->toDateString(),
            ])->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function reading(User $actor, EnvironmentalCondition $reading): array
    {
        return [
            ...Arr::except($reading->attributesToArray(), $actor->can('view_iequipments') ? [] : ['equipment_id', 'equipment_snapshot']),
            'recorded_by' => $reading->recordedBy?->name,
            'time_locked' => (bool) ($reading->plan_id || $reading->equipment_id),
            'revision' => $reading->revision(),
        ];
    }

    /** @return array<string,mixed> */
    public function detail(User $actor, EnvironmentalCondition $source): array
    {
        $lab = $source->lab_id;
        $canSeeLots = $actor->can('view_samples');
        $canSeeCase = $actor->can('view_occurrences');
        $deviation = $source->deviation;
        abort_if($deviation && $deviation->lab_id !== $lab, 404);
        $case = $deviation?->nonConformity;
        abort_if($case && (int) $case->lab_id !== $lab, 404);
        $verified = $deviation?->state === 'verified';
        $plan = $this->monitoring->currentPlan($source);
        abort_if($source->plan_id && ! $plan, 404);
        $candidate = $verified ? ['reading' => $deviation->recovery, 'issue' => null] : $this->monitoring->recovery($source, $plan);
        $reading = $candidate['reading'];
        abort_if($reading && $reading->lab_id !== $lab, 404);
        $sign = ! session()->has('impersonate');
        $manage = $sign && $actor->can('edit_temperatures');

        return [
            'reading' => $this->reading($actor, $source),
            'plan' => $plan ? $this->capturePlan($actor, $plan) : null,
            'deviation' => [
                ...($deviation?->only(['owner_id', 'due_on', 'affected_from', 'containment', 'impact', 'cause',
                    'correction', 'corrected_at', 'disposition', 'rationale', 'verified_at', 'verification']) ?? []),
                'state' => $deviation?->state ?? 'open', 'revision' => $source->workRevision(),
                'confirmation_limits' => EnvironmentalLimits::confirmation($plan?->limits ?? [], $source->only(EnvironmentalLimits::FIELDS)),
                'repeat_readings' => $source->followUps()->where('lab_id', $lab)->latest('recorded_at')->latest('id')
                    ->get(['id', 'recorded_at', 'status', 'plan_version'])->toArray(),
                'correction_not_before' => $source->correctionNotBefore()->toIso8601String(),
                'owner' => $deviation?->owner?->name, 'has_case' => (bool) $case,
                'events' => $this->events($actor, $deviation),
            ],
            'recovery' => $reading ? $this->reading($actor, $reading) : null,
            'recoveryIssue' => $candidate['issue'],
            'equipment' => $this->links->panels($actor, $lab, 'environmental_condition', [$source->id])[$source->id] ?? null,
            'lots' => $canSeeLots && $deviation ? $this->impacts->linkedLots($deviation) : [],
            'linkedCase' => $canSeeCase && $case ? QualityControlDeviations::card($case) + ['title' => $case->title] : null,
            'team' => $this->team($actor, $lab), 'contextLabId' => $lab,
            'can' => [
                'reopen' => $verified && $manage && ! $case?->verified_at,
                'manage' => $manage, 'measure' => $sign && $actor->can('add_temperatures'),
                'lots' => $manage && $canSeeLots && $actor->can('edit_samples'),
                'report' => $sign && $canSeeCase && $actor->can('add_occurrences'),
                'link' => $manage && $canSeeCase && $actor->can('edit_occurrences'),
            ],
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    public function events(User $actor, ?EnvironmentalDeviation $deviation): Collection
    {
        $lots = $actor->can('view_samples');
        $cases = $actor->can('view_occurrences');

        return collect($deviation?->events)->reverse()->values()->map(function (array $event) use ($lots, $cases): array {
            $op = $event['operation'];
            $visible = match ($op) {
                'impact', 'exclude' => $lots,
                'link' => $cases,
                default => true,
            };

            return [
                'operation' => $op, 'title' => EnvironmentalDeviation::EVENTS[$op],
                'at' => $event['at'], 'by' => $event['by'],
                'details' => $visible ? Arr::except($event['details'], $lots ? [] : ['lot_count']) : [],
                'files' => $visible ? $event['files'] : [],
            ];
        });
    }

    /** @return array<string,mixed>|null */
    public static function forEquipment(InventoryItem $item): ?array
    {
        $plans = EnvironmentalPlan::where('lab_id', $item->lab_id)->where('equipment_id', $item->id)
            ->orderByDesc('active')->orderBy('area')->orderBy('location')->get(['id', 'area', 'location', 'active']);
        $readings = EnvironmentalCondition::where('lab_id', $item->lab_id)->where('equipment_id', $item->id);
        $count = (clone $readings)->count();

        return $count || $plans->isNotEmpty() ? [
            'plans' => $plans, 'count' => $count, 'open' => $readings->unresolved()->count(),
            'url' => route('environmental-conditions.index', ['equipment_id' => $item->id]),
        ] : null;
    }

    /** @return array<string,mixed> */
    private function capturePlan(User $actor, EnvironmentalPlan $plan): array
    {
        $device = $plan->equipment_id ? InventoryItem::forLaboratory($plan->lab_id)->equipment()->with('equipmentControl')->find($plan->equipment_id) : null;
        $option = $device && (! $device->equipmentControl || $device->equipmentControl->lab_id === $plan->lab_id) ? EquipmentLinks::option($device) : null;

        return [
            ...$plan->only(['id', 'version', 'active', 'owner_id', 'instructions', 'area', 'location', 'limits']),
            'revision' => $plan->revision(), 'equipment_required' => (bool) $plan->equipment_id,
            'equipment' => $actor->can('view_iequipments') ? $option : null,
            'unavailable' => $plan->equipment_id && (! $option || ! $option['ready']),
        ];
    }
}
