<?php

namespace App\Support;

use App\Models\Complaint;
use App\Models\CustomerRequest;
use App\Models\User;
use App\Services\ComplaintConnections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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

        foreach (['status', 'severity', 'category'] as $field) {
            $query->when($filters[$field] ?? null, fn (Builder $query, string $value) => $query->where($field, $value));
        }

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', $filters['customer_id']);
        }
        if (! empty($filters['start_date'])) {
            $query->whereRaw('coalesce(received_at, created_at) >= ?', [$filters['start_date']]);
        }
        if (! empty($filters['end_date'])) {
            $query->whereRaw('coalesce(received_at, created_at) < ?', [Carbon::parse($filters['end_date'])->addDay()->toDateString()]);
        }
        if (filled($filters['search'] ?? null)) {
            $term = '%'.addcslashes($filters['search'], '\\%_').'%';
            $reference = fn (Builder $request): Builder => $request
                ->whereColumn('customer_requests.lab_id', 'complaints.lab_id')
                ->whereColumn('customer_requests.customer_id', 'complaints.customer_id')
                ->whereColumn('customer_requests.warehouse_id', 'complaints.warehouse_id')
                ->where('reference', 'ilike', $term);
            $query->where(fn (Builder $query) => $query->whereAny(['reference', 'title', 'description', 'reported_by_name', 'subject_reference'], 'ilike', $term)
                ->orWhereHas('relatedRequest', $reference)->orWhereHas('subjectRequest', fn (Builder $origin): Builder => $reference($origin->withTrashed()))
                ->orWhereHas('customer', fn (Builder $customer) => $customer->whereAny(['name', 'code'], 'ilike', $term)));
        }

        return match ($filters['scope'] ?? null) {
            'mine' => $query->where('status', '!=', 'closed')->where(fn (Builder $mine) => $mine->where('assigned_to_id', auth()->id())
                ->orWhere(fn (Builder $review) => $review->where('status', 'in_review')->whereNotNull('proposed_at')->where('reviewer_id', auth()->id()))),
            'portal' => $query->where('from_portal', true),
            'unread' => $query->where('from_portal', true)->whereHas('relatedRequest', $this->unread(...)),
            'review' => $query->where('status', 'in_review')->whereNotNull('proposed_at'),
            'follow_up' => $query->where('status', 'resolved'),
            'customer' => $query->whereNotNull('awaiting_customer_since'),
            'reopened' => $query->where('reopen_count', '>', 0)->where('status', '!=', 'closed'),
            'missed' => $query->whereNotNull('response_due_on')->whereRaw('resolved_at::date > response_due_on'),
            'silent' => $query->where('closure_basis', 'no_reply'),
            'accepted' => $query->where('feedback', 'accepted'),
            'ever_reopened' => $query->where('reopen_count', '>', 0),
            'overdue' => $query->where(fn (Builder $late) => $late
                ->where(fn (Builder $receipt) => $receipt->where('status', 'open')->whereRaw('coalesce(received_at, created_at) < ?', [$this->acknowledgeBefore()]))
                ->orWhere(fn (Builder $response) => $response->where('status', 'in_review')->where('response_due_on', '<', today()->toDateString()))
                ->orWhere(fn (Builder $follow) => $follow->where('status', 'resolved')->where('follow_up_on', '<', today()->toDateString()))),
            'recheck' => $query->whereIntegerInRaw('id', $filters['recheck_ids'] ?? []),
            'unassigned' => $this->unanswered($query)->whereNull('assigned_to_id'),
            'unacknowledged' => $query->where('status', 'open')->whereRaw('coalesce(received_at, created_at) < ?', [$this->acknowledgeBefore()]),
            'critical' => $this->unanswered($query)->whereIn('severity', ['high', 'critical']),
            default => $query,
        };
    }

    /** @param Builder<CustomerRequest> $request */
    private function unread(Builder $request): Builder
    {
        return $request->where('request_type', 'complaint')
            ->whereColumn('customer_requests.lab_id', 'complaints.lab_id')
            ->whereColumn('customer_requests.customer_id', 'complaints.customer_id')
            ->whereColumn('customer_requests.warehouse_id', 'complaints.warehouse_id')
            ->withUnreadMessages(false);
    }

    /**
     * @param  Builder<Complaint>  $query
     * @return Builder<Complaint>
     */
    public function cards(Builder $query): Builder
    {
        return $query->select([
            'id', 'reference', 'title', 'status', 'severity', 'reported_by_name', 'assigned_to_id', 'customer_id',
            'reviewer_id', 'category', 'from_portal', 'feedback', 'reopen_count', 'received_at', 'created_at',
            'resolved_at', 'proposed_at', 'awaiting_customer_since', 'response_due_on', 'follow_up_on',
        ])->with(['customer:id,name', 'assignedTo:id,name', 'reviewer:id,name'])
            ->withExists(['relatedRequest as has_unread' => $this->unread(...)]);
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
            count(case when status != 'closed' and (assigned_to_id = ? or (status = 'in_review' and proposed_at is not null and reviewer_id = ?)) then 1 end) as mine,
            count(case when {$open} and assigned_to_id is null then 1 end) as unassigned,
            count(case when status = 'open' and coalesce(received_at, created_at) < ? then 1 end) as unacknowledged,
            count(case when {$open} and severity in ('high', 'critical') then 1 end) as critical", [auth()->id(), auth()->id(), $this->acknowledgeBefore()])->first();

        return array_map('intval', (array) $counts);
    }

    /** @param Builder<Complaint> $query
     * @return array<string,int>
     */
    public function queues(Builder $query): array
    {
        $counts = (clone $query)->toBase()->selectRaw("count(*) filter (where from_portal) as portal,
            count(*) filter (where status = 'in_review' and proposed_at is not null) as review,
            count(*) filter (where status = 'resolved') as follow_up,
            count(*) filter (where awaiting_customer_since is not null) as customer,
            count(*) filter (where reopen_count > 0 and status != 'closed') as reopened,
            count(*) filter (where (status = 'open' and coalesce(received_at, created_at) < ?)
                or (status = 'in_review' and response_due_on < ?) or (status = 'resolved' and follow_up_on < ?)) as overdue",
            [$this->acknowledgeBefore(), today()->toDateString(), today()->toDateString()])->first();

        $counts->unread = (clone $query)->where('from_portal', true)->whereHas('relatedRequest', $this->unread(...))->count();

        return array_map('intval', (array) $counts);
    }

    /**
     * Each stage with the complaints that wait longest first; answered ones, the latest first.
     *
     * @param  Builder<Complaint>  $query
     * @return array<string, array{count: int, records: list<array<string, mixed>>}>
     */
    public function board(Builder $query, array $recheck = []): array
    {
        $rows = (clone $query)->toBase()->selectRaw("id, status, count(*) over (partition by status) as stage_count,
            row_number() over (partition by status order by case when status in ('resolved', 'closed') then resolved_at end desc nulls last,
                array_position(array['critical', 'high', 'medium', 'low']::varchar[], severity::varchar), coalesce(received_at, created_at), id) as position");
        $positions = DB::query()->fromSub($rows, 'stages')->where('position', '<=', self::LANE_LIMIT)->orderBy('position')->get();
        $records = $this->cards(Complaint::query()->whereKey($positions->pluck('id')))->get()->keyBy('id');

        return collect(self::STATUSES)->mapWithKeys(function (string $status) use ($positions, $records, $recheck): array {
            $lane = $positions->where('status', $status);

            return [$status => [
                'count' => (int) ($lane->first()->stage_count ?? 0),
                'records' => $lane->map(fn (object $row): array => $this->card($records[$row->id], $recheck))->values()->all(),
            ]];
        })->all();
    }

    /** @return array<string, mixed> */
    public function card(Complaint $complaint, array $recheck = []): array
    {
        $received = $complaint->received_at ?? $complaint->created_at;

        return [
            ...$complaint->only(['id', 'reference', 'title', 'status', 'severity', 'reported_by_name', 'assigned_to_id']),
            ...$complaint->only(['category', 'from_portal', 'feedback', 'reopen_count']),
            'has_unread' => $complaint->from_portal && ($complaint->has_unread ?? false),
            'stage' => in_array($complaint->id, $recheck, true) ? 'Rever encerramento' : self::stage($complaint),
            'outdated' => in_array($complaint->id, $recheck, true),
            'in_approval' => $complaint->inApproval(), 'reviewer' => $complaint->reviewer?->name,
            'awaiting_customer' => $complaint->awaiting_customer_since !== null,
            'response_due_on' => $complaint->response_due_on?->toDateString(),
            'follow_up_on' => $complaint->follow_up_on?->toDateString(),
            'deadline' => self::deadline($complaint), 'overdue' => self::overdue($complaint),
            'customer' => $complaint->customer?->name,
            'owner' => $complaint->assignedTo?->name,
            'is_late' => $complaint->status === 'open' && (bool) $received?->lt($this->acknowledgeBefore()),
            'age_days' => (int) $received?->diffInDays($complaint->resolved_at ?? now()),
            'received_at' => $received?->toIso8601String(),
            'resolved_at' => $complaint->resolved_at?->toIso8601String(),
        ];
    }

    public static function stage(Complaint $record): string
    {
        return match (true) {
            $record->status === 'closed' => 'Encerrada',
            $record->status === 'resolved' && $record->feedback === 'accepted' => 'Resposta aceite',
            $record->status === 'resolved' => 'Acompanhar resposta',
            $record->status === 'open' => 'Confirmar recepção',
            $record->inApproval() => 'Rever resposta',
            $record->awaiting_customer_since !== null => 'Aguarda informação',
            $record->feedback === 'disputed' => 'Nova análise pedida',
            ! $record->assigned_to_id || ! $record->response_due_on => 'Atribuir responsável e prazo',
            default => 'Em investigação',
        };
    }

    public static function deadline(Complaint $record): ?string
    {
        return match ($record->status) {
            'open' => ($record->received_at ?? $record->created_at)?->copy()->addDays(self::ACKNOWLEDGE_WITHIN)->toDateString(),
            'in_review' => $record->response_due_on?->toDateString(),
            'resolved' => $record->follow_up_on?->toDateString(),
            default => null,
        };
    }

    public static function overdue(Complaint $record): bool
    {
        if ($record->status === 'open') {
            return (bool) ($record->received_at ?? $record->created_at)?->lt(now()->subDays(self::ACKNOWLEDGE_WITHIN));
        }
        $date = self::deadline($record);

        return $date && $date < today()->toDateString();
    }

    /** @param Builder<Complaint> $base
     * @return list<int>
     */
    public function recheck(User $reader, int $lab, Builder $base): array
    {
        $items = (clone $base)->where('status', 'closed')->whereIn('id', DB::table('complaint_links')->where('lab_id', $lab)->select('complaint_id'))
            ->get(['id', 'status', 'checked_sources']);
        $links = app(ComplaintConnections::class)->load($reader, $lab, $items->modelKeys());

        return $items->filter(fn (Complaint $item): bool => ComplaintConnections::check($item, $links[$item->id] ?? [])['outdated'])->modelKeys();
    }

    /** @return Collection<int,array<string,mixed>> */
    public function pending(User $reader, int $lab): Collection
    {
        $base = $this->query($lab, []);
        $recheck = $this->recheck($reader, $lab, $base);

        return $base->where(fn (Builder $query) => $query->where('status', '!=', 'closed')->orWhereIntegerInRaw('id', $recheck))
            ->with(['assignedTo:id,name', 'reviewer:id,name'])->orderBy('id')
            ->get(['id', 'status', 'title', 'reference', 'severity', 'assigned_to_id', 'reviewer_id', 'created_at', 'received_at', 'feedback',
                'response_due_on', 'proposed_at', 'follow_up_on', 'awaiting_customer_since', 'reopen_count'])
            ->map(fn (Complaint $record): array => [
                'id' => $record->id, 'title' => $record->title, 'reference' => $record->reference(), 'url' => route('complaints.show', $record),
                'state' => in_array($record->id, $recheck, true) ? 'Rever encerramento' : self::stage($record),
                'owner' => $record->inApproval() ? $record->reviewer?->name : $record->assignedTo?->name,
                'deadline' => self::deadline($record), 'late' => self::overdue($record), 'status' => $record->status,
                'review' => $record->inApproval(), 'reopened' => $record->reopen_count > 0, 'critical' => $record->severity === 'critical',
                'outdated' => in_array($record->id, $recheck, true),
            ])->sortBy(fn (array $row): array => [! $row['outdated'], ! $row['late'], ! $row['critical'], $row['deadline'] ?? '', $row['id']])->values();
    }

    /**
     * Group complaints by receipt date. Only responses with an agreed deadline enter the timeliness measure.
     *
     * @return array{total:int,open:int,portal:int,follow_up:int,accepted:int,reopened:int,silent:int,measured:int,missed:int,categories:list<array{type:string,total:int,open:int}>}
     */
    public function period(int $labId, string $start, string $end): array
    {
        $groups = $this->query($labId, ['start_date' => $start, 'end_date' => $end])->toBase()
            ->selectRaw("category, count(*) as total, count(*) filter (where status in ('open', 'in_review')) as open,
                count(*) filter (where from_portal) as portal, count(*) filter (where status = 'resolved') as follow_up,
                count(*) filter (where reopen_count > 0) as reopened, count(*) filter (where feedback = 'accepted') as accepted,
                count(*) filter (where closure_basis = 'no_reply') as silent,
                count(*) filter (where resolved_at is not null and response_due_on is not null) as measured,
                count(*) filter (where resolved_at::date > response_due_on) as missed")
            ->groupBy('category')->orderByDesc('total')->orderBy('category')->get();
        $result = [];
        foreach (['total', 'open', 'portal', 'follow_up', 'accepted', 'reopened', 'silent', 'measured', 'missed'] as $field) {
            $result[$field] = (int) $groups->sum($field);
        }
        $result['categories'] = $groups->map(fn (object $row): array => [
            'type' => $row->category, 'total' => (int) $row->total, 'open' => (int) $row->open,
        ])->all();

        return $result;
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
        $year = today()->subYearNoOverflow()->addDay();
        $mean = fn (string $column): ?float => ($seconds = $complaints()->where($column, '>=', $year)
            ->selectRaw("avg(extract(epoch from ({$column} - coalesce(received_at, created_at)))) as mean")->value('mean')) === null
                ? null : round(max(0, (float) $seconds) / 86400, 1);

        return [
            'start' => $year->toDateString(),
            'end' => today()->toDateString(),
            'period' => $this->period($labId, $year->toDateString(), today()->toDateString()),
            'acknowledge_days' => $mean('acknowledged_at'),
            'answer_days' => $mean('resolved_at'),
            'months' => $months->map(fn ($month): array => [
                'label' => $month->translatedFormat('M Y'),
                'received' => (int) ($received[$month->format('Y-m')] ?? 0),
                'answered' => (int) ($answered[$month->format('Y-m')] ?? 0),
            ])->all(),
            'customers' => Complaint::query()->where('complaints.lab_id', $labId)->toBase()->whereNull('complaints.deleted_at')
                ->join('customers', 'customers.id', '=', 'complaints.customer_id')->whereNull('customers.deleted_at')
                ->whereRaw('coalesce(complaints.received_at, complaints.created_at) >= ?', [$year])
                ->selectRaw("customers.id, customers.name, customers.code, count(*) as total, count(case when complaints.status in ('open', 'in_review') then 1 end) as open")
                ->groupBy('customers.id', 'customers.name', 'customers.code')->orderByDesc('total')->orderBy('customers.name')->orderBy('customers.id')->limit(8)->get()
                ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name, 'code' => $row->code, 'count' => (int) $row->total, 'open' => (int) $row->open])->all(),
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
                'status' => $entry->getProperty('status'), 'operation' => $entry->getProperty('operation'),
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
