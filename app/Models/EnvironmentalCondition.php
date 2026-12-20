<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'temperature_min_c',
        'temperature_max_c',
        'humidity_min_percent',
        'humidity_max_percent',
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
            'temperature_min_c' => 'decimal:2',
            'temperature_max_c' => 'decimal:2',
            'humidity_min_percent' => 'decimal:2',
            'humidity_max_percent' => 'decimal:2',
        ];
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }

    public function evaluateStatus(): string
    {
        $assessed = false;
        $missing = false;
        foreach ([
            [$this->temperature_c, $this->temperature_min_c, $this->temperature_max_c],
            [$this->humidity_percent, $this->humidity_min_percent, $this->humidity_max_percent],
        ] as [$value, $minimum, $maximum]) {
            if ($value === null && $minimum === null && $maximum === null) {
                continue;
            }
            if ($value === null || ($minimum === null && $maximum === null)) {
                $missing = true;

                continue;
            }
            if (($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)) {
                return 'critical';
            }

            $assessed = true;
        }

        return $assessed && ! $missing ? 'within_limits' : 'pending';
    }
}
