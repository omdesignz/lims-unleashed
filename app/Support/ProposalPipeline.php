<?php

namespace App\Support;

use App\Http\Resources\VAPProposalResource;
use App\Models\VAPProposal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The commercial pipeline of a laboratory: where each proposal stands, which ones
 * need a word with the customer, and how often proposals are won.
 */
class ProposalPipeline
{
    public const READY = ['PENDING', 'REVISED'];

    public const WAITING = ['SENT', 'VIEWED'];

    public const DECIDED = ['ACCEPTED', 'REJECTED'];

    public const STAGES = ['ready', 'sent', 'viewed', 'accepted', 'lost'];

    /** Days a proposal may stand still before someone should look at it. */
    public const UNSENT_AFTER = 3;

    public const UNANSWERED_AFTER = 5;

    public const EXPIRING_WITHIN = 5;

    private const LANE_SIZE = 6;

    /** What moves a proposal along. Everything else in its log is a side effect of one of these. */
    private const MOVEMENTS = ['created_by_staff', 'sent', 'reminded', 'viewed_by_client', 'accepted', 'rejected', 'revised'];

    /** Adds `stage_at`: when the proposal last moved. */
    public function withStage(Builder $query): Builder
    {
        $query->getQuery()->columns ??= ['proposals.*'];

        return $query->selectRaw($this->stageExpression().' as stage_at', $this->stageBindings());
    }

    /** Keeps the proposals whose validity has not ended. */
    public function valid(Builder $query): Builder
    {
        return $query->where(fn (Builder $dates): Builder => $dates
            ->whereNull('expiry_date')->orWhere('expiry_date', '>=', today()->toDateString()));
    }

    /** Keeps the proposals of one stage. An open proposal past its validity is lost, as a rejected one is. */
    public function inStage(Builder $query, string $stage): Builder
    {
        return match ($stage) {
            'ready' => $this->valid($query)->whereIn('status', self::READY),
            'accepted' => $query->where('status', 'ACCEPTED'),
            'lost' => $query->where(fn (Builder $lost): Builder => $lost
                ->where('status', 'REJECTED')->orWhere(fn (Builder $late): Builder => $late->expired())),
            default => $this->valid($query)->where('status', strtoupper($stage)),
        };
    }

    /** Keeps the open proposals that stopped, or that end before the customer has decided. */
    public function followUp(Builder $query): Builder
    {
        return $this->valid($query)->whereIn('status', [...self::READY, ...self::WAITING])
            ->where(fn (Builder $signal): Builder => $signal
                ->where('expiry_date', '<=', today()->addDays(self::EXPIRING_WITHIN)->toDateString())
                ->orWhere(fn (Builder $still): Builder => $this->stillFor($still->whereIn('status', self::READY), self::UNSENT_AFTER))
                ->orWhere(fn (Builder $still): Builder => $this->stillFor($still->whereIn('status', self::WAITING), self::UNANSWERED_AFTER)));
    }

    /** Why an open proposal needs attention now, or null. Follows the same rules as the query above. */
    public static function signal(VAPProposal $proposal): ?string
    {
        if ($proposal->isExpired() || ! in_array($proposal->status, [...self::READY, ...self::WAITING], true)) {
            return null;
        }
        if ($proposal->days_until_expiry !== null && $proposal->days_until_expiry <= self::EXPIRING_WITHIN) {
            return 'expiring';
        }
        $still = $proposal->stage_at ? (int) Carbon::parse($proposal->stage_at)->startOfDay()->diffInDays(today()) : 0;

        return match (true) {
            in_array($proposal->status, self::READY, true) => $still >= self::UNSENT_AFTER ? 'unsent' : null,
            $still < self::UNANSWERED_AFTER => null,
            $proposal->status === 'SENT' => 'unopened',
            default => 'undecided',
        };
    }

    /**
     * The first records of each stage: open ones by deadline, closed ones by most recent decision.
     *
     * @return array<string, array{count: int, value: float, records: list<array<string, mixed>>}>
     */
    public function lanes(Builder $query, Request $request): array
    {
        return collect(self::STAGES)->mapWithKeys(function (string $key) use ($query, $request): array {
            $lane = $this->inStage(clone $query, $key);
            $totals = (clone $lane)->toBase()->selectRaw('count(*) as records, coalesce(sum(total), 0) as amount')->first();
            $records = $this->withStage($lane)
                ->with(['customer:id,name,code', 'user:id,name', 'complianceAgreement:id,proposal_id,rejection_reason'])
                ->when(in_array($key, ['accepted', 'lost'], true),
                    fn (Builder $recent): Builder => $recent->orderByDesc('stage_at'),
                    fn (Builder $next): Builder => $next->orderBy('expiry_date'))
                ->orderByDesc('proposals.id')->limit(self::LANE_SIZE)->get();

            return [$key => [
                'count' => (int) $totals->records,
                'value' => (float) $totals->amount,
                'records' => $records->map(fn (VAPProposal $proposal): array => [
                    ...collect(VAPProposalResource::make($proposal)->resolve($request))->except('compliance_agreement')->all(),
                    'rejection_reason' => $proposal->status === 'REJECTED' ? $proposal->complianceAgreement?->rejection_reason : null,
                ])->all(),
            ]];
        })->all();
    }

    /**
     * What was offered and won in each of the last months, and how those decisions went.
     *
     * @return array{decided: int, accepted: int, accepted_value: float, rate: ?float, decision_days: ?float, months: list<array{month: string, offered: float, accepted: float}>, reasons: list<array{id: int, number: string, customer: ?string, reason: string, total: float}>}
     */
    public function performance(Builder $query, int $months = 6): array
    {
        $since = today()->startOfMonth()->subMonths($months - 1);
        $offered = (clone $query)->where('created_at', '>=', $since)->toBase()->get(['created_at', 'total']);
        $decided = $this->withStage((clone $query)->whereIn('status', self::DECIDED))
            ->with(['customer:id,name', 'complianceAgreement:id,proposal_id,rejection_reason'])
            ->whereRaw($this->stageExpression().' >= ?', [...$this->stageBindings(), $since])
            ->orderByDesc('stage_at')->get();
        $accepted = $decided->where('status', 'ACCEPTED');
        $monthOf = fn (mixed $date): string => Carbon::parse($date)->format('Y-m');
        $byMonth = fn (Collection $rows, string $date): Collection => $rows->groupBy(fn (object $row): string => $monthOf($row->{$date}))
            ->map(fn (Collection $group): float => (float) $group->sum('total'));
        [$offeredByMonth, $acceptedByMonth] = [$byMonth($offered, 'created_at'), $byMonth($accepted, 'stage_at')];

        return [
            'decided' => $decided->count(),
            'accepted' => $accepted->count(),
            'accepted_value' => (float) $accepted->sum('total'),
            'rate' => $decided->isEmpty() ? null : round($accepted->count() / $decided->count() * 100, 1),
            'decision_days' => $decided->isEmpty() ? null : round($decided->avg(
                fn (VAPProposal $proposal): float => max(0, $proposal->created_at->diffInDays(Carbon::parse($proposal->stage_at)))), 1),
            'months' => collect(range(0, $months - 1))->map(function (int $offset) use ($since, $offeredByMonth, $acceptedByMonth): array {
                $month = $since->copy()->addMonths($offset)->format('Y-m');

                return ['month' => $month, 'offered' => $offeredByMonth[$month] ?? 0.0, 'accepted' => $acceptedByMonth[$month] ?? 0.0];
            })->all(),
            'reasons' => $decided->where('status', 'REJECTED')->filter(fn (VAPProposal $proposal): bool => filled($proposal->complianceAgreement?->rejection_reason))
                ->take(5)->map(fn (VAPProposal $proposal): array => [
                    'id' => $proposal->id, 'number' => $proposal->proposal_number, 'customer' => $proposal->customer?->name,
                    'reason' => $proposal->complianceAgreement->rejection_reason, 'total' => (float) $proposal->total,
                ])->values()->all(),
        ];
    }

    /** @return list<string> */
    public static function movements(): array
    {
        return self::MOVEMENTS;
    }

    private function stillFor(Builder $query, int $days): Builder
    {
        return $query->whereRaw($this->stageExpression().' < ?', [...$this->stageBindings(), today()->subDays($days - 1)]);
    }

    private function stageExpression(): string
    {
        $marks = implode(', ', array_fill(0, count(self::MOVEMENTS), '?'));

        return "coalesce((select max(movement.created_at) from activity_log movement where movement.subject_type = ? and movement.subject_id = proposals.id and movement.description in ({$marks})), case when proposals.status in ('ACCEPTED', 'REJECTED') then proposals.updated_at else proposals.created_at end)";
    }

    /** @return list<string> */
    private function stageBindings(): array
    {
        return [(new VAPProposal)->getMorphClass(), ...self::MOVEMENTS];
    }
}
