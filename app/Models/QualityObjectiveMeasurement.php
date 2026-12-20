<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\QualityObjectiveMeasurementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was measured in one period, or why the target was missed in it. */
class QualityObjectiveMeasurement extends Model implements QualityRecord
{
    /** @use HasFactory<QualityObjectiveMeasurementFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'quality_objective_measurements';

    protected $fillable = ['lab_id', 'objective_id', 'period_start', 'value', 'note', 'recorded_by_id'];

    protected function casts(): array
    {
        return ['lab_id' => 'integer', 'objective_id' => 'integer', 'period_start' => 'date:Y-m-d', 'value' => 'float'];
    }

    public function objective(): BelongsTo
    {
        return $this->belongsTo(QualityObjective::class, 'objective_id');
    }
}
