<?php

namespace App\Support;

use App\Models\VAPNonConformity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NonConformityQuery
{
    public const EXPORT_LIMIT = 5000;

    /** Records shown in each lane of the board; the lane always says how many there are. */
    private const LANE_LIMIT = 20;

    /** What makes two non-conformities repeat each other, in order of how much it says. */
    private const RECURRENCE = ['equipment_id', 'batch_number', 'test_method', 'occurrence_area'];

    /** @param array<string, mixed> $filters
     * @return Builder<VAPNonConformity>
     */
    public function query(int $labId, array $filters): Builder
    {
        $query = VAPNonConformity::query()->where('lab_id', $labId)
            ->when($filters['archived'] ?? false, fn (Builder $query) => $query->onlyTrashed());
        foreach (['status', 'severity', 'category'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }
        if (filled($filters['search'] ?? null)) {
            $term = '%'.addcslashes($filters['search'], '\\%_').'%';
            $query->where(fn (Builder $query) => $query->where('nc_number', 'ilike', $term)
                ->orWhere('title', 'ilike', $term)->orWhere('description', 'ilike', $term)
                ->orWhere('assigned_to', 'ilike', $term)->orWhere('sample_id', 'ilike', $term)
                ->orWhere('equipment_id', 'ilike', $term)->orWhere('batch_number', 'ilike', $term)
                ->orWhere('test_method', 'ilike', $term)->orWhere('occurrence_area', 'ilike', $term));
        }
        foreach (['start_date' => '>=', 'end_date' => '<='] as $field => $operator) {
            if (filled($filters[$field] ?? null)) {
                $query->whereDate('reported_at', $operator, $filters[$field]);
            }
        }

        return match ($filters['scope'] ?? null) {
            'mine' => $query->open()->where('assigned_to_id', auth()->id()),
            'unassigned' => $query->open()->whereNull('assigned_to_id')->where(fn (Builder $query) => $query->whereNull('assigned_to')->orWhere('assigned_to', '')),
            'overdue' => $query->open()->where('due_date', '<', now()),
            'awaiting' => $query->where('status', 'resolved'),
            default => $query,
        };
    }

    /** @param array<string, mixed> $filters
     * @return Collection<int, VAPNonConformity>
     */
    public function exportRows(int $labId, array $filters): Collection
    {
        $rows = $this->query($labId, $filters)->with(['lab:id,name', 'department:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::EXPORT_LIMIT + 1)->get();
        if ($rows->count() > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['export' => 'Limite de 5.000 registos por exportação. Restrinja os filtros.']);
        }

        return $rows;
    }

    /**
     * @param  Builder<VAPNonConformity>  $query
     * @return array<string, int|float|null>
     */
    public function stats(Builder $query): array
    {
        $counts = (clone $query)->toBase()->selectRaw("count(*) as total,
            count(case when status in ('opened', 'in_progress') then 1 end) as open,
            count(case when severity = 'critical' then 1 end) as critical,
            count(case when status in ('opened', 'in_progress') and due_date < ? then 1 end) as overdue,
            count(case when status in ('opened', 'in_progress') or severity = 'critical' then 1 end) as attention,
            count(case when status in ('opened', 'in_progress') and assigned_to_id = ? then 1 end) as mine,
            count(case when status in ('opened', 'in_progress') and assigned_to_id is null and coalesce(assigned_to, '') = '' then 1 end) as unassigned,
            count(case when status = 'resolved' then 1 end) as awaiting", [now(), auth()->id()])->first();
        $seconds = (clone $query)->toBase()->where('status', 'closed')->where('closed_at', '>=', now()->subYear())
            ->selectRaw('avg(extract(epoch from (closed_at - reported_at))) as mean')->value('mean');

        return [...array_map('intval', (array) $counts), 'mean_days' => $seconds === null ? null : round(max(0, (float) $seconds) / 86400, 1)];
    }

    /**
     * The register laid out by lifecycle stage, the nearest deadlines first.
     *
     * @param  Builder<VAPNonConformity>  $query
     * @return array<string, array{count: int, records: list<array<string, mixed>>}>
     */
    public function board(Builder $query): array
    {
        $stage = "case when status = 'resolved' and verified_at is not null then 'verified' else status end";
        $rows = (clone $query)->toBase()->selectRaw("id, {$stage} as stage, count(*) over (partition by {$stage}) as stage_count,
            row_number() over (partition by {$stage} order by case when status = 'closed' then closed_at end desc nulls last,
                due_date asc nulls last, array_position(array['critical', 'high', 'medium', 'low']::varchar[], severity::varchar), reported_at, id) as position");
        $positions = DB::query()->fromSub($rows, 'stages')->where('position', '<=', self::LANE_LIMIT)->orderBy('position')->get();
        $records = VAPNonConformity::withTrashed()->whereKey($positions->pluck('id'))
            ->with('assignedToUser:id,name')->withCount('actions')->get()->keyBy('id');

        return collect(['opened', 'in_progress', 'resolved', 'verified', 'closed'])->mapWithKeys(function (string $key) use ($positions, $records): array {
            $lane = $positions->where('stage', $key);

            return [$key => [
                'count' => (int) ($lane->first()->stage_count ?? 0),
                'records' => $lane->map(fn (object $row): array => $this->card($records[$row->id]))->values()->all(),
            ]];
        })->all();
    }

    /**
     * What a list or a board says about one record.
     *
     * @return array<string, mixed>
     */
    public function card(VAPNonConformity $record): array
    {
        $isOpen = in_array($record->status, ['opened', 'in_progress'], true);

        return [
            ...$record->only(['id', 'nc_number', 'title', 'status', 'severity', 'category', 'equipment_id', 'occurrence_area', 'workflow_revision', 'assigned_to_id', 'actions_count']),
            'owner' => $record->assignedToUser?->name ?? $record->assigned_to,
            'is_verified' => $record->verified_at !== null,
            'is_overdue' => $isOpen && $record->due_date?->isPast(),
            'is_archived' => $record->trashed(),
            'age_days' => (int) $record->reported_at?->diffInDays($record->closed_at ?? now()),
            ...collect(['reported_at', 'due_date', 'closed_at'])->mapWithKeys(fn (string $field): array => [$field => $record->{$field}?->format('Y-m-d\TH:i:s')]),
        ];
    }

    /**
     * Equipment, batches, methods and areas that appear in more than one record.
     *
     * @param  Builder<VAPNonConformity>  $query
     * @return list<array{field: string, value: string, count: int, open: int}>
     */
    public function recurring(Builder $query): array
    {
        return collect(self::RECURRENCE)->flatMap(fn (string $field) => (clone $query)->toBase()
            ->whereRaw("trim(coalesce({$field}, '')) <> ''")
            ->selectRaw("trim({$field}) as value, count(*) as total, count(case when status in ('opened', 'in_progress') then 1 end) as open")
            ->groupByRaw("trim({$field})")->havingRaw('count(*) > 1')->orderByDesc('total')->limit(8)->get()
            ->map(fn (object $row): array => ['field' => $field, 'value' => $row->value, 'count' => (int) $row->total, 'open' => (int) $row->open]))
            ->sortByDesc('count')->take(8)->values()->all();
    }

    /**
     * Other records of the last twelve months that share a cause candidate with this one.
     *
     * @return list<array<string, mixed>>
     */
    public function related(VAPNonConformity $record): array
    {
        $keys = collect(self::RECURRENCE)->filter(fn (string $field): bool => filled($record->{$field}));

        if ($keys->isEmpty()) {
            return [];
        }

        return VAPNonConformity::query()->where('lab_id', $record->lab_id)->whereKeyNot($record->id)
            ->where('reported_at', '>=', ($record->reported_at ?? now())->copy()->subYear())
            ->where(fn (Builder $query) => $keys->each(fn (string $field) => $query->orWhereRaw("lower(trim({$field})) = lower(trim(?))", [$record->{$field}])))
            ->latest('reported_at')->latest('id')->limit(6)->with('assignedToUser:id,name')->get()
            ->map(fn (VAPNonConformity $other): array => [
                ...$this->card($other),
                'shared' => $keys->filter(fn (string $field): bool => filled($other->{$field}) && mb_strtolower(trim($other->{$field})) === mb_strtolower(trim($record->{$field})))->values()->all(),
            ])->all();
    }

    /** @param Builder<VAPNonConformity> $query */
    public function charts(Builder $query): array
    {
        $charts = [];
        foreach ([
            'status' => ['opened' => 'Aberta', 'in_progress' => 'Em progresso', 'resolved' => 'Resolvida', 'closed' => 'Fechada'],
            'severity' => ['low' => 'Baixa', 'medium' => 'Média', 'high' => 'Alta', 'critical' => 'Crítica'],
            'category' => ['quality' => 'Qualidade', 'safety' => 'Segurança', 'environmental' => 'Ambiental', 'regulatory' => 'Regulatório', 'other' => 'Outro'],
        ] as $column => $labels) {
            $counts = (clone $query)->selectRaw("{$column}, count(*) as aggregate")->groupBy($column)->pluck('aggregate', $column);
            $charts[$column] = ['labels' => array_values($labels),
                'series' => array_map(fn (string $key): int => (int) ($counts[$key] ?? 0), array_keys($labels))];
        }
        $months = collect(range(5, 0))->map(fn (int $ago) => now()->startOfMonth()->subMonths($ago));
        $counts = (clone $query)->whereBetween('reported_at', [$months->first(), $months->last()->copy()->endOfMonth()])
            ->selectRaw("to_char(reported_at, 'YYYY-MM') as month_key, count(*) as aggregate")
            ->groupByRaw("to_char(reported_at, 'YYYY-MM')")->pluck('aggregate', 'month_key');
        $charts['trend'] = ['categories' => $months->map(fn ($month) => $month->translatedFormat('M Y'))->all(),
            'series' => [['name' => 'Reportadas', 'data' => $months->map(fn ($month): int => (int) ($counts[$month->format('Y-m')] ?? 0))->all()]]];

        return $charts;
    }
}
