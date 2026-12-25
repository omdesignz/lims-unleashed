<?php

namespace App\Models;

use Database\Factories\QualityRiskMeasureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class QualityRiskMeasure extends Model
{
    /** @use HasFactory<QualityRiskMeasureFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = ['description', 'owner_id', 'due_on'];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'risk_id' => 'integer', 'owner_id' => 'integer', 'completed_by_id' => 'integer',
            'due_on' => 'date:Y-m-d', 'completed_at' => 'datetime',
        ];
    }

    public function risk(): BelongsTo
    {
        return $this->belongsTo(QualityRisk::class, 'risk_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_id');
    }
}
