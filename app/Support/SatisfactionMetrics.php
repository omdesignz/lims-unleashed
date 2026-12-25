<?php

namespace App\Support;

use App\Models\Rating;
use App\Models\RatingRequest;
use App\Support\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SatisfactionMetrics
{
    /** A proportion counts each completed questionnaire once, irrespective of how many questions it contained. */
    private const TOTALS = 'count(*) as total, count(*) filter (where '.Rating::SATISFIED.') as satisfied,
        count(*) filter (where lowest_score <= 2) as low, avg(score_total::numeric / nullif(score_count, 0)) as average,
        count(*) filter (where reply_requested) as requested, count(complaint_id) as complaints';

    /** @param list<int> $recheck
     * @return array{pending:int,overdue:int,closed:int}
     */
    private function lowFollowUp(Builder $responses, array $recheck): array
    {
        $low = $responses->clone()->where('lowest_score', '<=', 2);
        $closed = $low->clone()->where('follow_up_status', 'closed')->whereIntegerNotInRaw('id', $recheck)->count();
        $totals = $low->selectRaw('count(*) as total, count(*) filter (where due_on < ?) as overdue', [today()->toDateString()])->toBase()->first();

        return ['pending' => $totals->total - $closed, 'overdue' => $totals->overdue, 'closed' => $closed];
    }

    /** @param array<string,mixed> $filters
     * @param  list<int>  $recheck
     * @return array<string,mixed>
     */
    public function dashboard(int $lab, array $filters, array $recheck): array
    {
        $end = CarbonImmutable::parse($filters['end_date'] ?? today())->startOfDay();
        $start = CarbonImmutable::parse($filters['start_date'] ?? $end->startOfMonth()->subMonths(5))->startOfDay();
        $type = $filters['type'] ?? null;
        $summary = $this->period($lab, $start, $end, $type);
        $yearly = $start->diffInMonths($end) >= 18;
        $mask = $yearly ? 'YYYY' : 'YYYY-MM';
        $query = $this->responses($lab, $start, $end, $type);
        $buckets = $query->clone()->selectRaw("to_char(created_at, '{$mask}') as bucket, ".self::TOTALS)
            ->groupBy('bucket')->toBase()->get()->keyBy('bucket');
        $trend = [];
        for ($date = $yearly ? $start->startOfYear() : $start->startOfMonth(); $date <= $end; $date = $yearly ? $date->addYear() : $date->addMonth()) {
            $key = $date->format($yearly ? 'Y' : 'Y-m');
            $trend[] = [
                'bucket' => $key, 'from' => $date->max($start)->toDateString(),
                'to' => ($yearly ? $date->endOfYear() : $date->endOfMonth())->min($end)->toDateString(),
                ...$this->summary($buckets->get($key)),
            ];
        }
        $subjects = $query->clone()->selectRaw('rateable_type, '.self::TOTALS)->groupBy('rateable_type')->orderBy('rateable_type')
            ->toBase()->get()->map(fn (object $row): array => ['type' => $row->rateable_type, ...$this->summary($row)]);
        $before = $this->responses($lab, CarbonImmutable::parse($summary['previous']['from']), CarbonImmutable::parse($summary['previous']['to']), $type);
        $previous = $this->criteria($before);

        return [
            'presets' => collect(['this_month', 'last_month', 'last_quarter', '12m'])->map(function (string $key): array {
                [$from, $to] = ReportPeriod::preset($key)->dates();

                return ['label' => ReportPeriod::PRESETS[$key], 'from' => $from, 'to' => $to];
            })->all(),
            ...$summary, 'trend' => $trend, 'subjects' => $subjects, 'low_follow_up' => $this->lowFollowUp($query, $recheck),
            'criteria' => $this->criteria($query)->map(fn (array $row, string $key): array => [
                ...$row, 'previous' => $previous->get($key)['average'] ?? null,
            ])->sortBy([['low_rate', 'desc'], ['average', 'asc'], ['name', 'asc']])->values(),
        ];
    }

    /** @return array<string,mixed> */
    public function period(int $lab, CarbonImmutable $start, CarbonImmutable $end, ?string $type = null): array
    {
        [$previousStart, $previousEnd] = ReportPeriod::between($start->toDateString(), $end->toDateString())->before()->moments();
        $current = $this->responses($lab, $start, $end, $type);
        $previous = $this->responses($lab, $previousStart, $previousEnd, $type);
        $invitations = RatingRequest::query()->where('lab_id', $lab)->where('channel', 'portal')->where('status', '!=', 'revoked')
            ->whereBetween('created_at', [$start->startOfDay(), $end->endOfDay()])
            ->when($type, fn (Builder $query) => $query->where('rateable_type', $type))
            ->selectRaw('count(*) as issued, count(*) filter (where exists (select 1 from ratings r
                where r.rating_request_id = rating_requests.id and r.deleted_at is null and r.created_at <= ?)) as answered', [$end->endOfDay()])
            ->toBase()->first();

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            ...$this->summary($current->selectRaw(self::TOTALS)->toBase()->first()),
            'previous' => [
                'from' => $previousStart->toDateString(), 'to' => $previousEnd->toDateString(),
                ...$this->summary($previous->selectRaw(self::TOTALS)->toBase()->first()),
            ],
            'issued' => $invitations->issued, 'answered' => $invitations->answered,
            'response_rate' => self::rate($invitations->answered, $invitations->issued),
        ];
    }

    private function responses(int $lab, CarbonImmutable $start, CarbonImmutable $end, ?string $type): Builder
    {
        return Rating::query()->customers($lab)->where('score_count', '>', 0)
            ->whereBetween('created_at', [$start->startOfDay(), $end->endOfDay()])
            ->when($type, fn (Builder $query) => $query->where('rateable_type', $type));
    }

    /** Count only integer scores on the original questionnaire. */
    public static function scores(Builder $query): Builder
    {
        return $query->clone()->crossJoin(DB::raw("lateral jsonb_each(case when jsonb_typeof(criteria::jsonb) = 'object'
                then criteria::jsonb else '{}'::jsonb end) as answer(key, score)"))
            ->whereRaw("answer.score::text ~ '^[1-5]$'");
    }

    /** Use the labels the respondent actually saw. A renamed question starts a new comparison. */
    private function criteria(Builder $query): Collection
    {
        return self::scores($query)->selectRaw("rateable_type, answer.key, coalesce((select part->>'name' from jsonb_array_elements(
                    case when jsonb_typeof(metadata::jsonb->'criteria_snapshot') = 'array' then metadata::jsonb->'criteria_snapshot' else '[]'::jsonb end
                ) as part where part->>'id' = answer.key limit 1), 'Critério #' || answer.key) as label,
                count(*) as total, count(*) filter (where answer.score::text in ('1','2')) as low,
                avg(answer.score::text::integer) as average")
            ->groupByRaw('rateable_type, answer.key, label')->toBase()->get()
            ->mapWithKeys(fn (object $row): array => [$row->rateable_type.'|'.$row->key.'|'.$row->label => [
                'type' => $row->rateable_type, 'id' => $row->key, 'name' => $row->label,
                'average' => round((float) $row->average, 2), 'total' => $row->total, 'low' => $row->low,
                'low_rate' => self::rate($row->low, $row->total),
            ]]);
    }

    /** @return array<string,int|float|null> */
    private function summary(?object $row): array
    {
        return [
            'total' => (int) ($row->total ?? 0), 'average' => isset($row->average) ? round((float) $row->average, 2) : null,
            'satisfied' => (int) ($row->satisfied ?? 0), 'satisfaction' => self::rate($row->satisfied ?? 0, $row->total ?? 0),
            'low' => (int) ($row->low ?? 0), 'low_rate' => self::rate($row->low ?? 0, $row->total ?? 0),
            'requested' => (int) ($row->requested ?? 0), 'complaints' => (int) ($row->complaints ?? 0),
        ];
    }

    private static function rate(int $count, int $total): ?float
    {
        return $total ? round($count / $total * 100, 2) : null;
    }
}
