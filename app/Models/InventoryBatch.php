<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class InventoryBatch extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'i_inventory_batches';

    protected $hidden = ['quality_log', 'order_detail_id', 'preparation', 'prepared_by_id', 'preparation_request_id', 'material_certificate_id'];

    protected $attributes = ['release_state' => 'released'];

    protected $fillable = [
        'lab_id',
        'inventory_id',
        'batch_number',
        'order_detail_id',
        'root_batch_id',
        'release_state',
        'quality_log',
        'qty_received',
        'qty_remaining',
        'expiry_date',
        'received_date',
        'opened_on',
        'sealed_expiry_date',
        'is_reference_material',
        'material_released_on',
        'material_certificate_id',
        'control_required',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $batch): void {
            if ($batch->lab_id === null) {
                $batch->lab_id = Inventory::query()->findOrFail($batch->inventory_id)->lab_id;
            }
        });

        static::updating(function (self $batch): void {
            if ($batch->getOriginal('is_reference_material') && ! $batch->is_reference_material) {
                throw new LogicException('Reference material identification cannot be removed.');
            }
            if ($batch->getOriginal('control_required') && ! $batch->control_required) {
                throw new LogicException('Raw material control cannot be waived.');
            }
            if ($batch->isDirty(['lab_id', 'inventory_id', 'order_detail_id', 'root_batch_id', 'batch_number', 'qty_received', 'received_date', 'preparation', 'preparation_request_id', 'prepared_by_id'])) {
                throw new LogicException('Inventory batch ownership cannot be reassigned.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_reference_material' => 'boolean',
            'control_required' => 'boolean',
            'material_released_on' => 'date:Y-m-d',
            'qty_received' => 'decimal:4',
            'qty_remaining' => 'decimal:4',
            'quality_log' => 'array',
            'preparation' => 'array',
            'opened_on' => 'date:Y-m-d',
            'sealed_expiry_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'received_date' => 'date:Y-m-d',
        ];
    }

    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class, 'inventory_id');
    }

    public function originId(): int
    {
        return $this->root_batch_id ?? $this->id;
    }

    /** @param Builder<InventoryBatch> $query */
    public function scopeFromReceipt(Builder $query, int $lab, int $root): Builder
    {
        return $query->where('lab_id', $lab)->where(fn (Builder $batches): Builder => $batches->whereKey($root)->orWhere('root_batch_id', $root));
    }

    /** @param Builder<InventoryBatch> $query */
    public function scopeWithPreparationOrigin(Builder $query): Builder
    {
        return $query->select('i_inventory_batches.*')->selectRaw('(
            SELECT parent.received_date FROM i_inventory_batches parent
            WHERE parent.id = COALESCE(i_inventory_batches.root_batch_id, i_inventory_batches.id)
                AND parent.lab_id = i_inventory_batches.lab_id AND parent.preparation_request_id IS NOT NULL
        ) AS prepared_on');
    }

    public function materialCertificate(): BelongsTo
    {
        return $this->belongsTo(ReferenceMaterialCertificate::class);
    }

    public function orderDetail(): BelongsTo
    {
        return $this->belongsTo(InventoryOrderDetail::class)->withTrashed();
    }

    public function cases(): BelongsToMany
    {
        return $this->belongsToMany(VAPNonConformity::class, 'inventory_batch_cases', 'batch_id', 'non_conformity_id')->withPivot('lab_id');
    }

    /** @param array<string,mixed> $context */
    public function recordDecision(?User $operator, string $action, string $reason, array $context = []): void
    {
        $this->quality_log = [...($this->quality_log ?? []), [
            'action' => $action, 'state' => $this->release_state, 'reason' => $reason,
            'user_id' => $operator?->id, 'actor' => $operator?->name ?? 'Sistema', 'at' => now()->toIso8601String(),
            'balance' => $this->qty_remaining, 'expiry_date' => $this->expiry_date?->toDateString(),
            ...$context,
        ]];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class, 'batch_id');
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(ReagentConsumption::class, 'preparation_batch_id');
    }

    public function consumptions(): HasMany
    {
        return $this->hasMany(ReagentConsumption::class, 'batch_id');
    }
}
