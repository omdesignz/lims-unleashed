<?php

namespace App\Models;

use Database\Factories\ImprovementActionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImprovementAction extends Model
{
    /** @use HasFactory<ImprovementActionFactory> */
    use HasFactory;

    protected $fillable = ['lab_id', 'cycle', 'description', 'owner_id', 'due_on'];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'improvement_id' => 'integer', 'cycle' => 'integer', 'owner_id' => 'integer',
            'completed_by_id' => 'integer', 'due_on' => 'date:Y-m-d', 'completed_at' => 'datetime',
        ];
    }

    public function improvement(): BelongsTo
    {
        return $this->belongsTo(QualityImprovement::class, 'improvement_id');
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
