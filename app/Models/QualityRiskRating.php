<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How a risk was rated on one day. Never edited: the next rating is another row. */
class QualityRiskRating extends Model
{
    public $timestamps = false;

    protected $fillable = ['risk_id', 'likelihood', 'impact', 'note', 'rated_by_id', 'rated_at'];

    protected function casts(): array
    {
        return ['likelihood' => 'integer', 'impact' => 'integer', 'rated_at' => 'datetime'];
    }

    public function risk(): BelongsTo
    {
        return $this->belongsTo(QualityRisk::class, 'risk_id');
    }

    public function ratedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by_id');
    }
}
