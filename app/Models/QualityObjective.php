<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use App\Support\QualityIndicators;
use Carbon\CarbonImmutable;
use Database\Factories\QualityObjectiveFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/** Something the laboratory set out to reach, and how far it got in each period (ISO/IEC 17025:2017, 8.2). */
class QualityObjective extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<QualityObjectiveFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'quality_objectives';

    public const MANAGE = 'manage_quality_objectives';

    public const READ = ['view_occurrences', self::MANAGE];

    public const MANUAL = 'manual';

    public const DIRECTIONS = ['at_least' => 'Pelo menos', 'at_most' => 'No máximo'];

    /** Months in each period. */
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];

    protected $fillable = ['lab_id', 'previous_id', 'title', 'definition', 'baseline', 'plan', 'source', 'unit', 'direction', 'target', 'frequency', 'owner_id', 'starts_on', 'ends_on', 'status', 'conclusion', 'created_by_id'];

    protected $attributes = ['source' => self::MANUAL, 'direction' => 'at_least', 'frequency' => 'monthly', 'status' => 'active'];

    protected function casts(): array
    {
        return ['lab_id' => 'integer', 'previous_id' => 'integer', 'baseline' => 'float', 'events' => 'array', 'closed_results' => 'array', 'closed_at' => 'datetime', 'workflow_revision' => 'integer', 'target' => 'float', 'owner_id' => 'integer', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function reference(): string
    {
        return 'OQ-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function url(?string $period = null): string
    {
        return route('quality-objectives.show', [$this->id, 'period' => $period]);
    }

    public function meets(?float $value): ?bool
    {
        return $value === null ? null : ($this->direction === 'at_least' ? $value >= $this->target : $value <= $this->target);
    }

    /**
     * Keep calendar keys for the register, but only count days when the objective applies.
     *
     * @return list<array{start:CarbonImmutable,from:CarbonImmutable,end:CarbonImmutable,closed:bool}>
     */
    public function periods(?int $limit = null): array
    {
        $months = self::FREQUENCIES[$this->frequency];
        $first = $this->starts_on->toImmutable();
        $start = $first->startOfMonth()->subMonths(($first->month - 1) % $months);
        $today = CarbonImmutable::today();
        $until = $this->ends_on?->toImmutable();
        $last = $until ? $until->min($today) : $today;
        if ($first->gt($last)) {
            return [];
        }
        $periods = [];
        for ($key = $start; $key->lte($last); $key = $key->addMonths($months)) {
            $end = $key->addMonths($months)->subDay();
            if ($until) {
                $end = $end->min($until);
            }
            $periods[] = ['start' => $key, 'from' => $key->max($first), 'end' => $end, 'closed' => $end->lt($today) || $this->status === 'closed'];
        }

        return $limit ? array_slice($periods, -$limit) : $periods;
    }

    /** @return list<array<string,mixed>> */
    public function track(QualityIndicators $indicators, ?int $limit = null): array
    {
        $periods = $this->periods($limit);
        $readings = $this->source === self::MANUAL ? [] : $indicators->series($this->source, $this->lab_id, $periods);
        $recorded = $this->measurements->where('lab_id', $this->lab_id)->keyBy(fn (QualityObjectiveMeasurement $entry): string => $entry->period_start->toDateString());
        $corrections = collect($this->events)->where('operation', 'correct')->pluck('revision', 'period_start');
        $results = [];
        foreach ($periods as $period) {
            $start = $period['start']->toDateString();
            $entry = $recorded->get($start);
            $reading = $readings[$start] ?? null;
            $value = $reading === null ? $entry?->value : $reading['value'];
            $results[] = [
                'start' => $start, 'from' => $period['from']->toDateString(), 'end' => $period['end']->toDateString(), 'closed' => $period['closed'],
                'value' => $value, 'met' => $this->meets($value), 'note' => $entry?->note, 'id' => $entry?->id, 'detail' => $reading['detail'] ?? null,
                'correction_revision' => $corrections->get($start),
                'distance' => $value === null ? null : round(($value - $this->target) * ($this->direction === 'at_least' ? 1 : -1), 4),
            ];
        }

        return $results;
    }

    /** @return HasMany<QualityObjectiveMeasurement, $this> */
    public function measurements(): HasMany
    {
        return $this->hasMany(QualityObjectiveMeasurement::class, 'objective_id')->orderBy('period_start');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
