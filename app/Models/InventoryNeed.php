<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class InventoryNeed extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'reference',
        'department_id',
        'lab_id',
        'requested_by_id',
        'approved_by_id',
        'reviewed_by_id',
        'inventory_order_id',
        'status',
        'needed_by_date',
        'justification',
        'approval_notes',
        'submitted_at',
        'approved_at',
        'reviewed_at',
        'review_notes',
        'rejected_at',
    ];

    protected function casts(): array
    {
        return [
            'needed_by_date' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function scopeForLaboratory(Builder $query, int $labId): Builder
    {
        return $query->where('lab_id', $labId);
    }

    protected static function booted(): void
    {
        static::updating(function (InventoryNeed $need): void {
            if ($need->isDirty('lab_id')) {
                throw new LogicException('A procurement need cannot change its owning laboratory.');
            }
        });
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function inventoryOrder(): BelongsTo
    {
        return $this->belongsTo(InventoryOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryNeedItem::class);
    }
}
