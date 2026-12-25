<?php

namespace App\Models;

use App\Enums\Orders\InventoryItemStatus;
use App\Services\InventoryAvailability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class Inventory extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'inventory';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'lab_id',
        'item_id',
        'warehouse_id',
        'qty_available',
        'min_stock_level',
        'reorder_point',
        'status',
    ];

    protected $table = 'inventory';

    protected $dates = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => InventoryItemStatus::class,
        'qty_available' => 'decimal:4',
        'min_stock_level' => 'decimal:4',
        'reorder_point' => 'decimal:4',
        'deleted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $inventory): void {
            if ($inventory->lab_id === null) {
                $inventory->lab_id = InventoryItem::query()->findOrFail($inventory->item_id)->lab_id;
            }
        });

        static::updating(function (self $inventory): void {
            if ($inventory->isDirty(['lab_id', 'item_id', 'warehouse_id'])) {
                throw new LogicException('Inventory position identity cannot be reassigned.');
            }
        });
    }

    /**
     * Inventory Item
     *
     * @return Relationship
     */
    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    /**
     * Inventory Warehouse
     *
     * @return Relationship
     */
    public function warehouse()
    {
        return $this->belongsTo(InventoryItemWarehouse::class, 'warehouse_id');
    }

    /** @return HasMany<InventoryBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(InventoryBatch::class, 'inventory_id');
    }

    public function transactions()
    {
        return $this->hasMany(InventoryTransaction::class, 'inventory_id');
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereRaw(InventoryAvailability::usableSql().' <= inventory.reorder_point');
    }

    public function scopeForLaboratory(Builder $query, int $labId): Builder
    {
        return $query->where('inventory.lab_id', $labId);
    }

    public function scopeOutOfStock($query)
    {
        return $query->where('qty_available', '<=', 0);
    }

    public function scopeInStock($query)
    {
        return $query->where('qty_available', '>', 0);
    }

    public function getStockStatusAttribute(): string
    {
        $available = $this->usable_quantity ?? $this->qty_available;
        if ($available <= 0) {
            return 'out_of_stock';
        } elseif ($available <= $this->min_stock_level) {
            return 'critical_stock';
        } elseif ($available <= $this->reorder_point) {
            return 'low_stock';
        } else {
            return 'in_stock';
        }
    }

    public function getStockStatusColorAttribute()
    {
        return match ($this->stock_status) {
            'out_of_stock' => 'red',
            'critical_stock' => 'orange',
            'low_stock' => 'yellow',
            'in_stock' => 'green',
            default => 'gray',
        };
    }

    public function getStockStatusLabelAttribute(): string
    {
        return match ($this->stock_status) {
            'out_of_stock' => 'Sem saldo disponível',
            'critical_stock' => 'Crítico',
            'low_stock' => 'Existências baixas',
            'in_stock' => 'Disponível',
            default => 'Desconhecido',
        };
    }
}
