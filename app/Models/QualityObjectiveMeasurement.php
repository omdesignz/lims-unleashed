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

    protected $fillable = ['lab_id', 'objective_id', 'period_start', 'value', 'note', 'recorded_by_id', 'recorded_at', 'absence_reason',
        'analysis', 'action_plan', 'criterion', 'owner_id', 'due_on', 'reviewer_id', 'verify_on',
        'implementation', 'implemented_by_id', 'implemented_at', 'verification', 'verified_by_id', 'verified_at', 'effective', 'confirmation_start', 'checked_revision'];

    protected function casts(): array
    {
        return ['lab_id' => 'integer', 'objective_id' => 'integer', 'period_start' => 'date:Y-m-d', 'value' => 'float',
            'recorded_by_id' => 'integer', 'recorded_at' => 'datetime', 'owner_id' => 'integer', 'due_on' => 'date:Y-m-d',
            'reviewer_id' => 'integer', 'verify_on' => 'date:Y-m-d', 'implemented_by_id' => 'integer', 'implemented_at' => 'datetime',
            'verified_by_id' => 'integer', 'verified_at' => 'datetime', 'effective' => 'boolean', 'confirmation_start' => 'date:Y-m-d'];
    }

    public function objective(): BelongsTo
    {
        return $this->belongsTo(QualityObjective::class, 'objective_id');
    }
}
