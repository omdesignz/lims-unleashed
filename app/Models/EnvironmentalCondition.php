<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use App\Support\EnvironmentalLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class EnvironmentalCondition extends Model implements QualityRecord
{
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'environmental_readings';

    protected $fillable = [
        'lab_id',
        'area',
        'location',
        'recorded_at',
        'temperature_c',
        'humidity_percent',
        'pressure_kpa',
        'co2_ppm',
        ...EnvironmentalLimits::FIELDS,
        'status',
        'notes',
        'recorded_by_id',
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'recorded_at' => 'datetime',
            'temperature_c' => 'decimal:2',
            'humidity_percent' => 'decimal:2',
            'pressure_kpa' => 'decimal:2',
            'co2_ppm' => 'decimal:2',
            ...array_fill_keys(EnvironmentalLimits::FIELDS, 'decimal:2'),
            'follow_up_id' => 'integer', 'plan_id' => 'integer', 'plan_version' => 'integer', 'equipment_id' => 'integer', 'equipment_snapshot' => 'array',
        ];
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(EnvironmentalPlan::class, 'plan_id');
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(self::class, 'follow_up_id');
    }

    public function deviation(): HasOne
    {
        return $this->hasOne(EnvironmentalDeviation::class, 'condition_id');
    }

    /** @param Builder<EnvironmentalCondition> $query */
    public function scopeUnresolved(Builder $query): void
    {
        $query->where('status', 'critical')->whereDoesntHave('deviation', fn (Builder $q) => $q
            ->whereColumn('environmental_deviations.lab_id', 'environmental_conditions.lab_id')->where('state', 'verified'));
    }

    public function correctionNotBefore(): Carbon
    {
        $restart = collect($this->deviation?->events)->last(fn (array $event): bool => in_array($event['operation'], ['return', 'reopen'], true));

        return $restart ? $this->recorded_at->max(Carbon::parse($restart['at'])) : $this->recorded_at;
    }

    public function evaluateStatus(): string
    {
        return EnvironmentalLimits::assess($this->only(array_keys(EnvironmentalLimits::CHANNELS)), $this->only(EnvironmentalLimits::FIELDS));
    }

    public function workRevision(): string
    {
        return hash('sha256', $this->revision().'|'.$this->deviation?->revision());
    }
}
