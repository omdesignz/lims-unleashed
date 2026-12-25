<?php

namespace App\Support;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalPlan;
use App\Services\EnvironmentalControl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    private const SERIES = "case when plan_id is null then 'area:' || area else 'point:' || plan_id::text end";

    private const STATE_ORDER = ['critical' => 0, 'late' => 1, 'pending' => 2, 'within_limits' => 3, 'idle' => 4];

    /** @return array{environmental_entries_today:int, environmental_open:int, environmental_due:int, environmental_next_at:?string} */
    public function overview(int $lab): array
    {
        $schedule = DB::query()->fromSub(EnvironmentalPlan::schedule($lab)->where('active', true)->toBase(), 'schedule')
            ->selectRaw('count(*) filter (where due_at <= ?) as due, min(due_at) as next_at', [now()])->first();

        return [
            'environmental_entries_today' => EnvironmentalCondition::where('lab_id', $lab)->whereDate('recorded_at', today())->count(),
            'environmental_open' => EnvironmentalCondition::where('lab_id', $lab)->unresolved()->count(),
            'environmental_due' => (int) $schedule->due,
            'environmental_next_at' => $schedule->next_at ? Carbon::parse($schedule->next_at)->toIso8601String() : null,
        ];
    }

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
            ->when($status, fn (Builder $query) => match ($status) {
                'archived' => $query->onlyTrashed(),
                'pending' => $query->whereNotIn('status', ['within_limits', 'critical']),
                'unresolved' => $query->unresolved(),
                'verified' => $query->where('status', 'critical')->whereHas('deviation', fn (Builder $q) => $q->where('lab_id', $labId)->where('state', 'verified')),
                default => $query->where('status', $status),
            })
            ->when($filters['plan_id'] ?? null, fn (Builder $query, $id) => $query->where('plan_id', $id))
            ->when($filters['reading'] ?? null, fn (Builder $query, $id) => $query->whereKey($id))
            ->when($filters['equipment_id'] ?? null, fn (Builder $query, $id) => $query->where('equipment_id', $id))
            ->when($filters['manual'] ?? false, fn (Builder $query) => $query->whereNull('plan_id'))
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
        $rows = $this->query($labId, $filters)->with(['recordedBy:id,name', 'deviation.owner:id,name', 'deviation.nonConformity:id,lab_id,nc_number'])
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
            ->selectRaw('DISTINCT ON ('.self::SERIES.') *, '.self::SERIES.' as series')
            ->orderBy('series')->orderByDesc('recorded_at')->orderByDesc('id')
            ->get();

        if ($latest->isEmpty()) {
            return [];
        }

        $summary = EnvironmentalCondition::query()->where('lab_id', $labId)->where('recorded_at', '>=', $since)
            ->groupBy('series')->toBase()->selectRaw(self::SERIES.' as series, '.<<<'SQL'
                COUNT(*) AS readings,
                COUNT(*) FILTER (WHERE status = 'critical') AS excursions,
                COUNT(*) FILTER (WHERE status = 'within_limits') AS within_limits,
                MIN(temperature_c) AS temperature_low, MAX(temperature_c) AS temperature_high,
                MIN(humidity_percent) AS humidity_low, MAX(humidity_percent) AS humidity_high,
                MIN(pressure_kpa) AS pressure_low, MAX(pressure_kpa) AS pressure_high,
                MIN(co2_ppm) AS co2_low, MAX(co2_ppm) AS co2_high
                SQL)->get()->keyBy('series');

        $ranked = EnvironmentalCondition::query()->where('lab_id', $labId)->where('recorded_at', '>=', $since)
            ->select(['id', 'recorded_at', 'status', 'plan_version', ...array_keys(EnvironmentalLimits::CHANNELS), ...EnvironmentalLimits::FIELDS])
            ->selectRaw(self::SERIES.' as series, ROW_NUMBER() OVER (PARTITION BY '.self::SERIES.' ORDER BY recorded_at DESC, id DESC) AS position')
            ->toBase();
        $trends = DB::query()->fromSub($ranked, 'readings')->where('position', '<=', self::TREND_POINTS)
            ->orderBy('series')->orderByDesc('position')->get()->groupBy('series');

        return $latest->map(function (EnvironmentalCondition $reading) use ($summary, $trends): array {
            $period = $summary->get($reading->series);
            $assessed = (int) ($period->excursions ?? 0) + (int) ($period->within_limits ?? 0);

            return [
                'plan_id' => $reading->plan_id,
                'plan_version' => $reading->plan_version,
                'area' => $reading->area,
                'location' => $reading->location,
                'state' => $this->state($reading),
                'latest' => [
                    'id' => $reading->id,
                    'recorded_at' => $reading->recorded_at->format('Y-m-d\TH:i:s'),
                    'status' => $reading->status,
                    ...$reading->only(['temperature_c', 'humidity_percent', 'pressure_kpa', 'co2_ppm']),
                ],
                'limits' => $reading->only(EnvironmentalLimits::FIELDS),
                'readings' => (int) ($period->readings ?? 0),
                'excursions' => (int) ($period->excursions ?? 0),
                'compliance' => $assessed > 0 ? round((int) $period->within_limits / $assessed * 100, 1) : null,
                'range' => [
                    'temperature' => [$period->temperature_low ?? null, $period->temperature_high ?? null],
                    'pressure' => [$period->pressure_low ?? null, $period->pressure_high ?? null],
                    'co2' => [$period->co2_low ?? null, $period->co2_high ?? null],
                    'humidity' => [$period->humidity_low ?? null, $period->humidity_high ?? null],
                ],
                'trend' => ($trends->get($reading->series) ?? collect())->map(fn (object $point): array => [
                    'at' => str_replace(' ', 'T', substr($point->recorded_at, 0, 19)),
                    'temperature' => $point->temperature_c === null ? null : (float) $point->temperature_c,
                    'humidity' => $point->humidity_percent === null ? null : (float) $point->humidity_percent,
                    'pressure' => $point->pressure_kpa === null ? null : (float) $point->pressure_kpa,
                    'co2' => $point->co2_ppm === null ? null : (float) $point->co2_ppm,
                    'limits' => EnvironmentalLimits::limits((array) $point),
                    'version' => $point->plan_version,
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

    public function currentPlan(EnvironmentalCondition $source, bool $lock = false): ?EnvironmentalPlan
    {
        $query = EnvironmentalPlan::where('lab_id', $source->lab_id);
        if ($source->plan_id) {
            $query->whereKey($source->plan_id);
        } else {
            $key = $lock ? EnvironmentalControl::lockPoint($source->lab_id, $source->area, $source->location)
                : EnvironmentalPlan::pointKey($source->area, $source->location);
            $query->where('point_key', $key);
        }

        return $query->when($lock, fn (Builder $q) => $q->lockForUpdate())->first();
    }

    /**
     * Only the latest observation at this point can demonstrate recovery.
     * A wider range in a new plan cannot make the original excursion pass.
     *
     * @return array{reading:?EnvironmentalCondition,issue:?string}
     */
    public function recovery(EnvironmentalCondition $source, ?EnvironmentalPlan $plan, bool $lock = false): array
    {
        $after = $source->deviation?->corrected_at;
        if (! $after) {
            return ['reading' => null, 'issue' => 'Registe a correcção antes de confirmar a recuperação.'];
        }
        $query = EnvironmentalCondition::where('lab_id', $source->lab_id)
            ->where('recorded_at', '>', $source->recorded_at)->where('recorded_at', '>', $after)
            ->where('recorded_at', '<=', now());
        if ($source->plan_id) {
            $query->where('plan_id', $source->plan_id);
        } else {
            $query->whereRaw("lower(trim(regexp_replace(area, '[[:space:]]+', ' ', 'g'))) = ?", [Str::lower(Str::squish($source->area))])
                ->whereRaw("lower(trim(regexp_replace(coalesce(location, ''), '[[:space:]]+', ' ', 'g'))) = ?", [Str::lower(Str::squish((string) $source->location))]);
        }
        $reading = $query->latest('recorded_at')->latest('id')->when($lock, fn (Builder $q) => $q->lockForUpdate())->first();
        $issue = match (true) {
            ($source->plan_id && ! $plan) || ($plan && ! $plan->active) => 'Retome a monitorização do ponto antes de verificar a recuperação.',
            ! $reading => 'Registe uma leitura no mesmo ponto após a correcção.',
            $plan && ($reading->plan_id !== $plan->id || $reading->plan_version !== $plan->version) => 'O plano mudou. Registe uma nova leitura com a versão actual.',
            $reading->status !== 'within_limits' => 'A última leitura ainda não demonstra a recuperação do ponto.',
            EnvironmentalLimits::assess($reading->only(array_keys(EnvironmentalLimits::CHANNELS)), $source->only(EnvironmentalLimits::FIELDS), true) !== 'within_limits' => 'A nova leitura deve cumprir também os limites originais do desvio.',
            default => EnvironmentalControl::instrumentIssue($reading, $lock),
        };

        return ['reading' => $reading, 'issue' => $issue];
    }
}
