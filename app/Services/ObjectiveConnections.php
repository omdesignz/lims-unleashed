<?php

namespace App\Services;

use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ObjectiveConnections
{
    public const TYPES = ['non_conformity', 'corrective_action'];

    public function __construct(private readonly ReviewDecisionSources $sources, private readonly RiskConnections $connections) {}

    /**
     * @param  Collection<int,QualityObjective>  $items
     * @return array<int,list<array<string,mixed>>>
     */
    public function load(User $reader, int $lab, Collection $items): array
    {
        $ids = $items->flatMap(fn (QualityObjective $objective): array => $objective->measurements->where('lab_id', $lab)->pluck('id')->all());
        if (! $ids->count()) {
            return [];
        }
        $links = DB::table('quality_objective_links')->where('lab_id', $lab)->whereIntegerInRaw('measurement_id', $ids->all())
            ->orderBy('source_type')->orderBy('source_id')->get();
        $keys = $links->groupBy('source_type')->map(fn (Collection $rows): array => $rows->pluck('source_id')->unique()->values()->all())->all();
        $visible = $reader->can('view_occurrences');
        $available = $visible ? $this->sources->load($reader, $lab, $keys) : $this->sources->objectiveChecks($lab, $keys);

        return $links->groupBy('measurement_id')->map(fn (Collection $rows): array => $rows->map(fn (object $link): array => [
            'type' => $link->source_type, 'id' => $link->source_id,
            ...($available[$link->source_type.':'.$link->source_id] ?? ['missing' => true]),
        ])->all())->all();
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function change(User $actor, QualityObjectiveMeasurement $entry, array $data): array
    {
        abort_unless($actor->can('view_occurrences') && $actor->can(QualityObjective::MANAGE), 403);
        $type = $data['source_type'];
        $id = (int) $data['source_id'];
        $key = ['lab_id' => $entry->lab_id, 'measurement_id' => $entry->id, 'source_type' => $type, 'source_id' => $id];
        $found = DB::table('quality_objective_links')->where($key);
        if ($data['operation'] === 'link') {
            $case = VAPNonConformity::query()->where('lab_id', $entry->lab_id);
            if ($type === 'corrective_action') {
                $case->whereIn('id', VAPNonConformityAction::query()->where('lab_id', $entry->lab_id)->whereKey($id)->select('nc_id'));
            } else {
                $case->whereKey($id);
            }
            if (! $case->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['source_id' => 'A origem já não está disponível. Volte a escolhê-la.']);
            }
        }
        $source = $this->connections->source($actor, $entry->lab_id, $type, $id);
        if ($data['operation'] === 'unlink') {
            if (! $found->delete()) {
                throw ValidationException::withMessages(['source_id' => 'A ligação já não existe.']);
            }
        } else {
            if (! $source || $source['stamp'] !== $data['source_stamp']) {
                throw ValidationException::withMessages(['source_id' => 'A origem mudou ou já não está disponível. Volte a escolhê-la.']);
            }
            if ($found->exists()) {
                throw ValidationException::withMessages(['source_id' => 'Este registo já está associado ao período.']);
            }
            DB::table('quality_objective_links')->insert($key);
        }

        return ['source_type' => $type, 'source_id' => $id, 'source_reference' => $source['reference'] ?? null];
    }

    public static function usesAction(int $lab, int $id): bool
    {
        return DB::table('quality_objective_links')->where('lab_id', $lab)->where('source_type', 'corrective_action')->where('source_id', $id)->exists();
    }

    public static function hasCase(VAPNonConformity $case): bool
    {
        return DB::table('quality_objective_links')->where('lab_id', $case->lab_id)->where(fn ($query) => $query
            ->where(fn ($query) => $query->where('source_type', 'non_conformity')->where('source_id', $case->id))
            ->orWhere(fn ($query) => $query->where('source_type', 'corrective_action')
                ->whereIn('source_id', $case->actions()->where('lab_id', $case->lab_id)->select('id'))))->exists();
    }

    /** @return list<array<string,mixed>> */
    public function forCase(User $reader, VAPNonConformity $case): array
    {
        if (! $reader->canAny(QualityObjective::READ)) {
            return [];
        }
        $ids = $case->actions->where('lab_id', $case->lab_id)->pluck('id')->all();
        $links = DB::table('quality_objective_links as links')
            ->join('quality_objective_measurements as entries', 'entries.id', '=', 'links.measurement_id')
            ->where('links.lab_id', $case->lab_id)->where('entries.lab_id', $case->lab_id)->whereNull('entries.deleted_at')
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('links.source_type', 'non_conformity')->where('links.source_id', $case->id))
                ->orWhere(fn ($query) => $query->where('links.source_type', 'corrective_action')->whereIntegerInRaw('links.source_id', $ids)))
            ->orderByDesc('entries.period_start')->get(['entries.objective_id', 'entries.period_start', 'links.source_type', 'links.source_id']);
        if ($links->isEmpty()) {
            return [];
        }
        $rows = app(ObjectiveRegister::class)->rows($reader, $case->lab_id, $links->pluck('objective_id')->unique()->values()->all())->keyBy('id');

        return $links->filter(fn (object $link): bool => $rows->has($link->objective_id))->map(function (object $link) use ($rows): array {
            $row = $rows[$link->objective_id];
            $period = collect($row['track'])->firstWhere('start', $link->period_start);

            return [
                ...Arr::only($row, ['id', 'reference', 'title', 'frequency']),
                'period' => $link->period_start, 'stage' => $period['label'] ?? $row['label'],
                'url' => route('quality-objectives.show', [$row['id'], 'period' => $link->period_start]),
                'action_id' => $link->source_type === 'corrective_action' ? $link->source_id : null,
            ];
        })->values()->all();
    }
}
