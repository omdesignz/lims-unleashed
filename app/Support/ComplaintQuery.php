<?php

namespace App\Support;

use App\Models\Complaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Reads the complaints of one laboratory: the register, the board by stage and how
 * long the laboratory takes to answer.
 */
class ComplaintQuery
{
    public const STATUSES = ['open', 'in_review', 'resolved', 'closed'];

    public const SEVERITIES = ['low', 'medium', 'high', 'critical'];

    /** Days a complaint may wait before somebody confirms it was received. */
    public const ACKNOWLEDGE_WITHIN = 2;

    private const LANE_LIMIT = 20;

    /** @param array<string, mixed> $filters
     * @return Builder<Complaint>
     */
    public function query(int $labId, array $filters): Builder
    {
        $query = Complaint::query()->where('lab_id', $labId);

        foreach (['status', 'severity'] as $field) {
            $query->when($filters[$field] ?? null, fn (Builder $query, string $value) => $query->where($field, $value));
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.addcslashes($filters['search'], '\\%_').'%';
            $query->where(fn (Builder $query) => $query->whereAny(['reference', 'title', 'description', 'reported_by_name'], 'ilike', $term)
                ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'ilike', $term)));
        }

        return match ($filters['scope'] ?? null) {
            'mine' => $this->unanswered($query)->where('assigned_to_id', auth()->id()),
            'unassigned' => $this->unanswered($query)->whereNull('assigned_to_id'),
            'unacknowledged' => $query->where('status', 'open')->whereRaw('coalesce(received_at, created_at) < ?', [$this->acknowledgeBefore()]),
            'critical' => $this->unanswered($query)->whereIn('severity', ['high', 'critical']),
            default => $query,
        };
    }

    /**
     * @param  Builder<Complaint>  $query
     * @return array{total: int, open: int, resolved: int, mine: int, unassigned: int, unacknowledged: int, critical: int}
     */
    public function stats(Builder $query): array
    {
        $open = "status in ('open', 'in_review')";
        $counts = (clone $query)->toBase()->selectRaw("count(*) as total,
            count(case when {$open} then 1 end) as open,
            count(case when status in ('resolved', 'closed') then 1 end) as resolved,
            count(case when {$open} and assigned_to_id = ? then 1 end) as mine,
            count(case when {$open} and assigned_to_id is null then 1 end) as unassigned,
            count(case when status = 'open' and coalesce(received_at, created_at) < ? then 1 end) as unacknowledged,
            count(case when {$open} and severity in ('high', 'critical') then 1 end) as critical", [auth()->id(), $this->acknowledgeBefore()])->first();

        return array_map('intval', (array) $counts);
    }

    /**
     * Each stage with the complaints that wait longest first; answered ones, the latest first.
     *
     * @param  Builder<Complaint>  $query
     * @return array<string, array{count: int, records: list<array<string, mixed>>}>
     */
    public function board(Builder $query): array
    {
        $rows = (clone $query)->toBase()->selectRaw("id, status, count(*) over (partition by status) as stage_count,
            row_number() over (partition by status order by case when status in ('resolved', 'closed') then resolved_at end desc nulls last,
                array_position(array['critical', 'high', 'medium', 'low']::varchar[], severity::varchar), coalesce(received_at, created_at), id) as position");
        $positions = DB::query()->fromSub($rows, 'stages')->where('position', '<=', self::LANE_LIMIT)->orderBy('position')->get();
        $records = Complaint::query()->whereKey($positions->pluck('id'))->with(['customer:id,name', 'assignedTo:id,name'])->get()->keyBy('id');

        return collect(self::STATUSES)->mapWithKeys(function (string $status) use ($positions, $records): array {
            $lane = $positions->where('status', $status);

            return [$status => [
                'count' => (int) ($lane->first()->stage_count ?? 0),
                'records' => $lane->map(fn (object $row): array => $this->card($records[$row->id]))->values()->all(),
            ]];
        })->all();
    }

    /** @return array<string, mixed> */
    public function card(Complaint $complaint): array
    {
        $received = $complaint->received_at ?? $complaint->created_at;

        return [
            ...$complaint->only(['id', 'reference', 'title', 'status', 'severity', 'reported_by_name', 'assigned_to_id']),
            'customer' => $complaint->customer?->name,
            'owner' => $complaint->assignedTo?->name,
            'is_late' => $complaint->status === 'open' && (bool) $received?->lt($this->acknowledgeBefore()),
            'age_days' => (int) $received?->diffInDays($complaint->resolved_at ?? now()),
            'received_at' => $received?->toIso8601String(),
            'resolved_at' => $complaint->resolved_at?->toIso8601String(),
        ];
    }

    /**
     * How the laboratory answers: the last six months, and the last year on average.
     *
     * @return array<string, mixed>
     */
    public function performance(int $labId): array
    {
        $complaints = fn () => Complaint::query()->where('lab_id', $labId)->toBase()->whereNull('deleted_at');
        $months = collect(range(5, 0))->map(fn (int $ago) => now()->startOfMonth()->subMonths($ago));
        $monthly = fn (string $column): array => $complaints()->whereRaw("{$column} >= ?", [$months->first()])
            ->selectRaw("to_char({$column}, 'YYYY-MM') as month_key, count(*) as aggregate")->groupByRaw("to_char({$column}, 'YYYY-MM')")
            ->pluck('aggregate', 'month_key')->all();
        $received = $monthly('coalesce(received_at, created_at)');
        $answered = $monthly('resolved_at');
        $year = now()->subYear();
        $mean = fn (string $column): ?float => ($seconds = $complaints()->where($column, '>=', $year)
            ->selectRaw("avg(extract(epoch from ({$column} - coalesce(received_at, created_at)))) as mean")->value('mean')) === null
                ? null : round(max(0, (float) $seconds) / 86400, 1);

        return [
            'acknowledge_days' => $mean('acknowledged_at'),
            'answer_days' => $mean('resolved_at'),
            'months' => $months->map(fn ($month): array => [
                'label' => $month->translatedFormat('M Y'),
                'received' => (int) ($received[$month->format('Y-m')] ?? 0),
                'answered' => (int) ($answered[$month->format('Y-m')] ?? 0),
            ])->all(),
            'customers' => Complaint::query()->where('complaints.lab_id', $labId)->toBase()->whereNull('complaints.deleted_at')
                ->join('customers', 'customers.id', '=', 'complaints.customer_id')
                ->whereRaw('coalesce(complaints.received_at, complaints.created_at) >= ?', [$year])
                ->selectRaw("customers.id, customers.name, count(*) as total, count(case when complaints.status in ('open', 'in_review') then 1 end) as open")
                ->groupBy('customers.id', 'customers.name')->orderByDesc('total')->orderBy('customers.name')->limit(8)->get()
                ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name, 'count' => (int) $row->total, 'open' => (int) $row->open])->all(),
        ];
    }

    /**
     * What happened to the complaint, newest first.
     *
     * @return list<array{id: int, status: string|null, from: string|null, created: bool, actor: string|null, at: string|null, owner: string|null}>
     */
    public function history(Complaint $complaint): array
    {
        return Activity::query()->where('subject_type', $complaint->getMorphClass())->where('subject_id', $complaint->id)
            ->where('description', 'like', '%reclamação ISO 17025')->with('causer:id,name')->latest('id')->limit(50)->get()
            ->map(fn (Activity $entry): array => [
                'id' => $entry->id,
                'status' => $entry->getProperty('status'),
                'from' => $entry->getProperty('from'),
                'owner' => $entry->getProperty('owner'),
                'created' => str_starts_with((string) $entry->description, 'Registou'),
                'actor' => $entry->causer?->name,
                'at' => $entry->created_at?->toIso8601String(),
            ])->all();
    }

    /** @param Builder<Complaint> $query
     * @return Builder<Complaint>
     */
    private function unanswered(Builder $query): Builder
    {
        return $query->whereIn('status', ['open', 'in_review']);
    }

    private function acknowledgeBefore(): \DateTimeInterface
    {
        return now()->subDays(self::ACKNOWLEDGE_WITHIN);
    }
}
