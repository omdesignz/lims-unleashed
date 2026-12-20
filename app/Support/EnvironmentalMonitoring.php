<?php

namespace App\Support;

use App\Models\EnvironmentalCondition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads the environmental register of one laboratory: the filtered readings, and
 * the state of each monitored area (ISO/IEC 17025 clause 6.3.3).
 */
class EnvironmentalMonitoring
{
    public const EXPORT_LIMIT = 10000;

    /** Hours without a reading after which an area needs a new one. */
    public const LATE_AFTER_HOURS = 24;

    /** Days without a reading after which an area is no longer followed. */
    public const IDLE_AFTER_DAYS = 90;

    /** Readings kept per area for its trend. */
    private const TREND_POINTS = 60;

    private const STATE_ORDER = ['critical' => 0, 'late' => 1, 'pending' => 2, 'within_limits' => 3, 'idle' => 4];

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<EnvironmentalCondition>
     */
    public function query(int $labId, array $filters): Builder
    {
        $status = $filters['status'] ?? null;
        $term = trim((string) ($filters['search'] ?? ''));

        return EnvironmentalCondition::query()->where('lab_id', $labId)
            ->when($term !== '', fn (Builder $query) => $query->whereAny(['area', 'location', 'notes'], 'ilike', '%'.addcslashes($term, '\\%_').'%'))
            ->when($status, fn (Builder $query) => $status === 'archived' ? $query->onlyTrashed() : $query->where('status', $status))
            ->when(filled($filters['area'] ?? null), fn (Builder $query) => $query->where('area', $filters['area']))
            ->when(filled($filters['from'] ?? null), fn (Builder $query) => $query->whereDate('recorded_at', '>=', $filters['from']))
            ->when(filled($filters['to'] ?? null), fn (Builder $query) => $query->whereDate('recorded_at', '<=', $filters['to']));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, EnvironmentalCondition>
     */
    public function exportRows(int $labId, array $filters): Collection
    {
        $rows = $this->query($labId, $filters)->with('recordedBy:id,name')
            ->latest('recorded_at')->latest('id')->limit(self::EXPORT_LIMIT + 1)->get();

        if ($rows->count() > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['export' => 'Limite de 10.000 leituras por exportação. Restrinja as datas ou a área.']);
        }

        return $rows;
    }

    /**
     * One entry per monitored area, the ones that need attention first.
     *
     * @return list<array<string, mixed>>
     */
    public function areas(int $labId, int $days): array
    {
        $since = now()->subDays($days);
        $latest = EnvironmentalCondition::query()->where('lab_id', $labId)
            ->selectRaw('DISTINCT ON (area) *')
            ->orderBy('area')->orderByDesc('recorded_at')->orderByDesc('id')
            ->get();

        if ($latest->isEmpty()) {
            return [];
        }

        $summary = EnvironmentalCondition::query()->where('lab_id', $labId)->where('recorded_at', '>=', $since)
            ->groupBy('area')->toBase()->selectRaw(<<<'SQL'
                area, COUNT(*) AS readings,
                COUNT(*) FILTER (WHERE status = 'critical') AS excursions,
                COUNT(*) FILTER (WHERE status = 'within_limits') AS within_limits,
                MIN(temperature_c) AS temperature_low, MAX(temperature_c) AS temperature_high,
                MIN(humidity_percent) AS humidity_low, MAX(humidity_percent) AS humidity_high
                SQL)->get()->keyBy('area');

        $ranked = EnvironmentalCondition::query()->where('lab_id', $labId)->where('recorded_at', '>=', $since)
            ->selectRaw('id, area, recorded_at, temperature_c, humidity_percent, status, ROW_NUMBER() OVER (PARTITION BY area ORDER BY recorded_at DESC, id DESC) AS position')
            ->toBase();
        $trends = DB::query()->fromSub($ranked, 'readings')->where('position', '<=', self::TREND_POINTS)
            ->orderBy('area')->orderByDesc('position')->get()->groupBy('area');

        return $latest->map(function (EnvironmentalCondition $reading) use ($summary, $trends): array {
            $period = $summary->get($reading->area);
            $assessed = (int) ($period->excursions ?? 0) + (int) ($period->within_limits ?? 0);

            return [
                'area' => $reading->area,
                'location' => $reading->location,
                'state' => $this->state($reading),
                'latest' => [
                    'id' => $reading->id,
                    'recorded_at' => $reading->recorded_at->format('Y-m-d\TH:i:s'),
                    'status' => $reading->status,
                    ...$reading->only(['temperature_c', 'humidity_percent', 'pressure_kpa', 'co2_ppm']),
                ],
                'limits' => $reading->only(['temperature_min_c', 'temperature_max_c', 'humidity_min_percent', 'humidity_max_percent']),
                'readings' => (int) ($period->readings ?? 0),
                'excursions' => (int) ($period->excursions ?? 0),
                'compliance' => $assessed > 0 ? round((int) $period->within_limits / $assessed * 100, 1) : null,
                'range' => [
                    'temperature' => [$period->temperature_low ?? null, $period->temperature_high ?? null],
                    'humidity' => [$period->humidity_low ?? null, $period->humidity_high ?? null],
                ],
                'trend' => ($trends->get($reading->area) ?? collect())->map(fn (object $point): array => [
                    'at' => str_replace(' ', 'T', substr($point->recorded_at, 0, 19)),
                    'temperature' => $point->temperature_c === null ? null : (float) $point->temperature_c,
                    'humidity' => $point->humidity_percent === null ? null : (float) $point->humidity_percent,
                    'status' => $point->status,
                ])->values()->all(),
            ];
        })->sort(fn (array $a, array $b): int => [self::STATE_ORDER[$a['state']], $a['area']] <=> [self::STATE_ORDER[$b['state']], $b['area']])
            ->values()->all();
    }

    private function state(EnvironmentalCondition $reading): string
    {
        return match (true) {
            $reading->recorded_at->lt(now()->subDays(self::IDLE_AFTER_DAYS)) => 'idle',
            $reading->status === 'critical' => 'critical',
            $reading->recorded_at->lt(now()->subHours(self::LATE_AFTER_HOURS)) => 'late',
            default => $reading->status === 'within_limits' ? 'within_limits' : 'pending',
        };
    }
}
