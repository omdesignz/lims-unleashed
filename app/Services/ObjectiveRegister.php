<?php

namespace App\Services;

use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\User;
use App\Support\QualityIndicators;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ObjectiveRegister
{
    public const STAGES = [
        'absent' => 'Falta justificada', 'missing' => 'Por medir', 'plan' => 'Analisar desvio', 'implement' => 'Em execução',
        'verify' => 'Por verificar', 'verified' => 'Eficácia confirmada', 'rework' => 'Sem eficácia',
        'recheck' => 'Rever eficácia', 'running' => 'A decorrer', 'nodata' => 'Sem dados', 'met' => 'Cumpre',
        'closed' => 'Encerrado', 'scheduled' => 'Agendado', 'reopen' => 'Rever encerramento',
        'unassigned' => 'Atribuir responsável', 'done' => 'Avaliar encerramento',
    ];

    public const OPEN = ['plan', 'implement', 'verify', 'rework', 'recheck'];

    public const QUEUES = ['all', 'mine', 'missing', 'shortfalls', 'verify', 'late', 'closed'];

    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityIndicators $indicators,
        private readonly ObjectiveConnections $links,
    ) {}

    /** @return Collection<int,array{id:int,name:string,reviewer:bool,can_view_cases:bool}> */
    public function people(int $lab, ?array $ids = null): Collection
    {
        return $this->ownership->eligibleUsers($lab)->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
            ->with(['permissions', 'roles.permissions'])->orderBy('name')->get(['id', 'name'])
            ->filter(fn (User $member): bool => $member->canAny(QualityObjective::READ))
            ->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name, 'reviewer' => $member->can(QualityObjective::MANAGE), 'can_view_cases' => $member->can('view_occurrences')])
            ->keyBy('id');
    }

    /** @return Builder<QualityObjective> */
    public function query(int $lab): Builder
    {
        return QualityObjective::query()->where('lab_id', $lab)->with(['owner:id,name',
            'measurements' => fn ($entries) => $entries->where('lab_id', $lab),
        ])->orderBy('status')->orderBy('title')->orderBy('id');
    }

    /** @return Collection<int,array<string,mixed>> */
    public function rows(User $reader, int $lab, ?array $ids = null): Collection
    {
        if (! $reader->canAny(QualityObjective::READ) || $ids === []) {
            return collect();
        }
        $items = $this->query($lab)->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))->get();

        return $this->present($reader, $lab, $items);
    }

    /**
     * Report results only for periods that ended in range. Keep unresolved work
     * visible even when the original objective ended before the report.
     *
     * @return Collection<int,array<string,mixed>>
     */
    public function during(User $reader, int $lab, string $from, string $to): Collection
    {
        return $this->rows($reader, $lab)
            ->filter(fn (array $row): bool => $row['starts_on'] <= $to &&
                (! $row['ends_on'] || $row['ends_on'] >= $from || $row['pending'] || $row['missing'] || $row['reopen']))
            ->map(function (array $row) use ($from, $to): array {
                $periods = collect($row['track'])->filter(fn (array $period): bool => $period['closed'] && $period['end'] >= $from && $period['end'] <= $to);
                $measured = $periods->whereNotNull('value');
                $last = $measured->last();

                return [
                    ...Arr::except($row, ['track', 'next_reading']), 'reporting' => true,
                    'last' => $last ? Arr::only($last, ['start', 'end', 'value', 'met', 'distance']) : null,
                    'measured' => $measured->count(), 'met' => $measured->where('met', true)->count(),
                    'missed' => $measured->where('met', false)->count(), 'absent' => $periods->where('stage', 'absent')->count(),
                ];
            })->values();
    }

    /** @return array<string,mixed> */
    public function one(User $reader, QualityObjective $objective): array
    {
        $objective->loadMissing(['owner:id,name', 'measurements' => fn ($query) => $query->where('lab_id', $objective->lab_id)]);

        return $this->present($reader, $objective->lab_id, collect([$objective]), true)->first();
    }

    /**
     * @param  Collection<int,QualityObjective>  $items
     * @return Collection<int,array<string,mixed>>
     */
    public function present(User $reader, int $lab, Collection $items, bool $detail = false): Collection
    {
        if ($items->isEmpty()) {
            return collect();
        }
        $links = $this->links->load($reader, $lab, $items);
        $ids = $items->flatMap(fn (QualityObjective $objective): array => [
            $objective->owner_id,
            ...$objective->measurements->flatMap(fn (QualityObjectiveMeasurement $entry): array => [
                $entry->owner_id, $entry->reviewer_id, $entry->recorded_by_id, $entry->implemented_by_id, $entry->verified_by_id,
            ]),
        ])->filter()->unique()->values()->all();
        $people = $this->people($lab, $ids);
        $manager = $reader->can(QualityObjective::MANAGE);

        return $items->toBase()->map(function (QualityObjective $objective) use ($reader, $people, $links, $detail, $manager): array {
            $entries = $objective->measurements->keyBy('id');
            $readings = collect($objective->track($this->indicators))->keyBy('start');
            $frozen = collect($objective->closed_results)->keyBy('start');
            $track = $readings->map(function (array $reading) use ($readings, $objective, $entries, $links, $reader, $people, $detail, $manager, $frozen): array {
                $saved = $frozen->get($reading['start']);
                $drift = $saved && self::readingKey($saved) !== self::readingKey($reading);
                $period = $saved ? [...$reading, ...$saved] : $reading;
                $entry = $entries->get($period['id']);
                $sources = $links[$period['id']] ?? [];
                $blocked = array_any($sources, fn (array $item): bool => ! ($item['ready'] ?? false));
                $proof = $entry?->confirmation_start?->toDateString();
                $confirmation = $proof ? $readings->get($proof) : null;
                $revision = self::digest([self::readingKey($reading), array_map(fn (array $item): array => Arr::only($item, ['type', 'id', 'ready', 'revision', 'restricted', 'missing']), $sources)]);
                $checked = self::verificationKey($revision, $confirmation);
                $stale = $entry?->effective && ($blocked || $entry->checked_revision !== $checked);
                $stage = match (true) {
                    $stale => 'recheck',
                    $entry?->effective === true => 'verified',
                    $entry?->effective === false => 'rework',
                    (bool) $entry?->implemented_at => 'verify',
                    filled($entry?->action_plan) => 'implement',
                    ! $period['closed'] => 'running',
                    $period['met'] === false || $sources !== [] => 'plan',
                    $period['met'] === true => 'met',
                    filled($entry?->absence_reason) => 'absent',
                    $objective->source === QualityObjective::MANUAL => 'missing',
                    default => 'nodata',
                };
                $pending = in_array($stage, self::OPEN, true);
                $checking = in_array($stage, ['verify', 'recheck'], true);
                $assigned = $checking ? $entry->reviewer_id : ($stage === 'implement' ? $entry->owner_id : $objective->owner_id);
                $person = $people->get($assigned);
                $unavailable = $pending && (! $person || ($checking && (! $person['reviewer'] || ($sources && ! $person['can_view_cases']))));
                $due = match ($stage) {
                    'verify', 'recheck' => $entry->verify_on->toDateString(),
                    'implement' => $entry->due_on->toDateString(),
                    'plan', 'missing', 'running', 'rework' => $period['end'],
                    default => null,
                };
                $summary = [
                    ...$period, 'stage' => $stage, 'label' => self::STAGES[$stage], 'pending' => $pending,
                    'blocked' => $blocked, 'drift' => $drift, 'deadline' => $due, 'late' => $due && $due < today()->toDateString(),
                    'assigned' => $person['name'] ?? null, 'unavailable' => $unavailable,
                    'mine' => ($pending || $stage === 'missing') && $reader->id === $assigned,
                    'period_revision' => $revision,
                ];
                if (! $detail) {
                    return $summary;
                }

                return [
                    ...$summary, 'sources' => $reader->can('view_occurrences') ? $sources : array_fill(0, count($sources), ['restricted' => true]), 'live' => $drift ? $reading : null,
                    'absence_reason' => $entry?->absence_reason,
                    'recorded_by' => $people->get($entry?->recorded_by_id)['name'] ?? null,
                    'recorded_at' => ($entry?->recorded_at ?? $entry?->created_at)?->toIso8601String(),
                    'can_implement' => $stage === 'implement' && ($manager || $entry->owner_id === $reader->id) && $entry->reviewer_id !== $reader->id,
                    'can_verify' => $checking && ! $unavailable && $manager && $entry->reviewer_id === $reader->id && $entry->implemented_by_id !== $reader->id,
                    'follow_up' => $entry?->action_plan ? [
                        ...$entry->only(['analysis', 'action_plan', 'criterion', 'owner_id', 'reviewer_id', 'implemented_by_id', 'implementation', 'verification', 'effective']),
                        'due_on' => $entry->due_on->toDateString(), 'verify_on' => $entry->verify_on->toDateString(),
                        'owner' => $people->get($entry->owner_id)['name'] ?? null, 'reviewer' => $people->get($entry->reviewer_id)['name'] ?? null,
                        'implemented_at' => $entry->implemented_at?->toIso8601String(), 'verified_at' => $entry->verified_at?->toIso8601String(),
                        'implemented_by' => $people->get($entry->implemented_by_id)['name'] ?? null, 'verified_by' => $people->get($entry->verified_by_id)['name'] ?? null,
                        'confirmation_start' => $proof,
                    ] : null,
                ];
            })->values();
            $summary = $this->summary($objective, $track, $reader, $people->has($objective->owner_id));
            if (! $detail) {
                return $summary;
            }

            return [
                ...$summary, ...$objective->only(['lab_id', 'plan', 'definition', 'conclusion', 'workflow_revision']),
                'can_measure' => $manager || $reader->id === $objective->owner_id,
                'locked' => $objective->measurements->isNotEmpty() || ($objective->source !== QualityObjective::MANUAL
                    && $track->contains(fn (array $period): bool => $period['closed'] || $period['value'] !== null)),
                'previous_cycle' => $objective->previous_id ? $this->cycle($objective, true) : null,
                'next_cycle' => $this->cycle($objective, false),
                'events' => collect($objective->events)->reverse()->map(function (array $event) use ($reader, $objective): array {
                    if (! $reader->can('view_occurrences')) {
                        unset($event['source_type'], $event['source_id'], $event['source_reference']);
                    }
                    $event['files'] = array_map(fn (array $file): array => [
                        'name' => $file['name'], 'size' => $file['size'], 'url' => route('quality-objectives.files', [$objective->id, $file['id']]),
                    ], $event['files'] ?? []);

                    return $event;
                })->values()->all(),
            ];
        });
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $track
     * @return array<string,mixed>
     */
    private function summary(QualityObjective $objective, Collection $track, User $reader, bool $assigned): array
    {
        $ended = $track->where('closed', true);
        $measured = $ended->whereNotNull('value');
        $pending = $track->where('pending', true);
        $missing = $track->where('stage', 'missing');
        $closed = $objective->status === 'closed';
        $reopen = $closed && ($track->contains('drift', true) || $pending->isNotEmpty() || $missing->isNotEmpty());
        $open = $pending->concat($missing)->sortBy(fn (array $row): string => ($row['stage'] === 'recheck' ? '0' : '1').$row['deadline'].$row['start']);
        $next = $open->first();
        $last = $measured->last();
        $current = $track->firstWhere('closed', false);
        $expired = $objective->ends_on?->isBefore(today()) ?? false;
        $stage = match (true) {
            $reopen => 'reopen',
            $closed => 'closed',
            (bool) $next => $next['stage'],
            ! $assigned => 'unassigned',
            $expired => 'done',
            $track->isEmpty() => 'scheduled',
            default => $ended->last()['stage'] ?? 'running',
        };
        $due = $next['deadline'] ?? ($closed ? null : ($current['end'] ?? $objective->ends_on?->toDateString()));
        $revision = self::digest([$objective->revision(), $track->map(fn (array $period): array => [
            $period['start'], $period['closed'], $period['period_revision'], $period['stage'],
        ])->all()]);
        $assurance = self::digest([$objective->target,
            $objective->direction, $objective->unit, $objective->source,
            $ended->reject(fn (array $period): bool => in_array($period['stage'], ['met', 'nodata'], true))
                ->map(fn (array $period): array => [$period['start'], $period['period_revision'], $period['stage']])->values()->all(),
            collect($objective->events)->whereIn('operation', ['verify', 'reopen', 'correct'])->last()['revision'] ?? null,
        ]);

        return [
            ...$objective->only(['id', 'title', 'source', 'unit', 'direction', 'target', 'baseline', 'frequency', 'owner_id', 'status']),
            'reference' => $objective->reference(), 'url' => $objective->url(), 'owner' => $objective->owner?->name, 'owner_missing' => ! $assigned,
            'starts_on' => $objective->starts_on->toDateString(), 'ends_on' => $objective->ends_on?->toDateString(),
            'track' => $track->all(), 'measured' => $measured->count(), 'met' => $measured->where('met', true)->count(),
            'absent' => $track->where('stage', 'absent')->count(),
            'missed' => $measured->where('met', false)->count(), 'missing' => $missing->count(), 'pending' => $pending->count(),
            'verify' => $pending->whereIn('stage', ['verify', 'recheck'])->count(), 'blocked' => $pending->where('blocked', true)->count(),
            'next_reading' => ! $closed && $missing->isNotEmpty() && ($reader->can(QualityObjective::MANAGE) || $reader->id === $objective->owner_id)
                ? [...Arr::only($missing->first(), ['start', 'from', 'end', 'closed', 'period_revision', 'note']), 'definition' => $objective->definition] : null,
            'last' => $last ? Arr::only($last, ['start', 'value', 'met', 'distance']) : null,
            'stage' => $stage, 'label' => self::STAGES[$stage], 'deadline' => $due, 'assigned' => $next ? $next['assigned'] : $objective->owner?->name,
            'focus' => $next['start'] ?? $track->firstWhere('drift', true)['start'] ?? $current['start'] ?? null, 'reopen' => $reopen,
            'late' => $open->contains('late', true), 'mine' => $objective->owner_id === $reader->id || $open->contains('mine', true),
            'ready' => $open->isEmpty() && ! $reopen && $last !== null,
            'revision' => $objective->revision(), 'progress_revision' => $revision, 'assurance' => $assurance,
        ];
    }

    /** @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public static function asSource(array $row): array
    {
        $unit = $row['unit'] ? ' '.$row['unit'] : '';
        $target = ($row['direction'] === 'at_least' ? '≥ ' : '≤ ').str_replace('.', ',', (string) $row['target']).$unit;
        $result = $row['last'] ? str_replace('.', ',', (string) $row['last']['value']).$unit : 'Sem medição';
        $status = $result.' · meta '.$target.(($row['reporting'] ?? false) ? ' · Hoje · ' : ' · ').$row['label'];

        return [
            ...Arr::only($row, ['id', 'reference', 'owner', 'deadline', 'late', 'url', 'ready', 'title']),
            'input_key' => 'objectives', 'type' => 'quality_objective', 'state' => $status,
            'revision' => $row['assurance'], 'record_revision' => $row['progress_revision'],
        ];
    }

    /** @param  Collection<int,array<string,mixed>>  $rows */
    public function filter(Collection $rows, string $queue, ?string $search = null): Collection
    {
        $term = Str::lower(Str::ascii(trim((string) $search)));

        return $rows->filter(function (array $row) use ($queue, $term): bool {
            if ($term !== '' && ! str_contains(Str::lower(Str::ascii(implode(' ', [$row['reference'], $row['title'], $row['owner'], $row['assigned']]))), $term)) {
                return false;
            }
            $active = $row['status'] === 'active' || $row['reopen'];

            return match ($queue) {
                'mine' => $active && $row['mine'],
                'shortfalls' => $row['pending'] || $row['reopen'],
                'verify' => $row['verify'] > 0,
                'missing' => $row['missing'] > 0,
                'late' => $row['late'],
                'closed' => $row['status'] === 'closed',
                default => true,
            };
        })->values();
    }

    /** @return array{reference:string,url:string,title:string}|null */
    private function cycle(QualityObjective $objective, bool $previous): ?array
    {
        $query = QualityObjective::query()->where('lab_id', $objective->lab_id);
        $item = ($previous ? $query->whereKey($objective->previous_id) : $query->where('previous_id', $objective->id))->first(['id', 'title']);

        return $item ? ['reference' => $item->reference(), 'url' => $item->url(), 'title' => $item->title] : null;
    }

    /** @param  array<string,mixed>  $reading */
    private static function readingKey(array $reading): array
    {
        return [$reading['start'], $reading['end'], $reading['value'] === null ? null : (float) $reading['value'], $reading['detail'], $reading['correction_revision'] ?? null];
    }

    /** @param  array<string,mixed>|null  $confirmation */
    public static function verificationKey(string $revision, ?array $confirmation): string
    {
        return self::digest([$revision, $confirmation ? self::readingKey($confirmation) : null]);
    }

    /** @param  array<mixed>  $values */
    private static function digest(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
