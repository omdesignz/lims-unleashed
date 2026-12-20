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

/** Something the laboratory set out to reach, and how far it got in each period (ISO/IEC 17025:2017, 8.2). */
class QualityObjective extends Model implements QualityRecord
{
    /** @use HasFactory<QualityObjectiveFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'quality_objectives';

    public const MANAGE = 'manage_quality_objectives';

    public const READ = ['view_occurrences', self::MANAGE];

    public const MANUAL = 'manual';

    public const DIRECTIONS = ['at_least' => 'Pelo menos', 'at_most' => 'No máximo'];

    /** Months in each period. */
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];

    protected $fillable = ['lab_id', 'title', 'plan', 'source', 'unit', 'direction', 'target', 'frequency', 'owner_id', 'starts_on', 'ends_on', 'status', 'conclusion', 'created_by_id'];

    protected $attributes = ['source' => self::MANUAL, 'direction' => 'at_least', 'frequency' => 'monthly', 'status' => 'active'];

    protected function casts(): array
    {
        return ['lab_id' => 'integer', 'target' => 'float', 'owner_id' => 'integer', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function meets(?float $value): ?bool
    {
        return $value === null ? null : ($this->direction === 'at_least' ? $value >= $this->target : $value <= $this->target);
    }

    /**
     * Every period from the start to today or the end, calendar-aligned: a quarter starts in
     * January, April, July or October.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, closed: bool}>
     */
    public function periods(int $limit = 24): array
    {
        $months = self::FREQUENCIES[$this->frequency];
        $align = fn (CarbonImmutable $day): CarbonImmutable => $day->startOfMonth()->subMonths(($day->month - 1) % $months);
        $start = $align(CarbonImmutable::parse($this->starts_on));
        $last = CarbonImmutable::today();
        if ($this->ends_on?->isBefore($last)) {
            $last = CarbonImmutable::parse($this->ends_on);
        }
        $periods = [];
        for ($from = $start; $from->lte($last); $from = $from->addMonths($months)) {
            $end = $from->addMonths($months)->subDay();
            $periods[] = ['start' => $from, 'end' => $end, 'closed' => $end->isBefore(today())];
        }

        return array_slice($periods, -$limit);
    }

    /**
     * The value of each period, read from the laboratory's own records when the objective follows one of them.
     *
     * @return list<array{start: string, end: string, closed: bool, value: ?float, met: ?bool, note: ?string, id: ?int, detail: ?string}>
     */
    public function track(QualityIndicators $indicators, int $limit = 24): array
    {
        $recorded = $this->measurements->keyBy(fn (QualityObjectiveMeasurement $entry): string => $entry->period_start->toDateString());

        return array_map(function (array $period) use ($recorded, $indicators): array {
            $entry = $recorded->get($period['start']->toDateString());
            $read = $this->source === self::MANUAL ? null : $indicators->value($this->source, (int) $this->lab_id, $period['start'], $period['end']);
            $value = $read === null ? $entry?->value : $read['value'];

            return [
                'start' => $period['start']->toDateString(), 'end' => $period['end']->toDateString(), 'closed' => $period['closed'],
                'value' => $value, 'met' => $this->meets($value), 'note' => $entry?->note, 'id' => $entry?->id, 'detail' => $read['detail'] ?? null,
            ];
        }, $this->periods($limit));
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
