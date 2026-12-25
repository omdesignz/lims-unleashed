<?php

namespace App\Models;

use App\Enums\InventoryCategoryType;
use App\Support\EquipmentStatus;
use App\Traits\HasScopedSequence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class InventoryItem extends Model implements HasMedia
{
    use HasFactory, HasScopedSequence, InteractsWithMedia, SoftDeletes;

    public const MENU_NAME = 'iitems';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'lab_id',
        'name',
        'description',
        'code',
        'seq',
        'brand',
        'location',
        'model',
        'software',
        'firmware',
        'internal_code',
        'range',
        'precision',
        'resolution',
        'metrological_uncertainty_value',
        'metrological_uncertainty_unit',
        'metrological_traceability_reference',
        'barcode',
        'serial_number',
        'last_calibration_date',
        'next_calibration_date',
        'metrology_review_due_at',
        'reorder_qty',
        'packed_weight',
        'packed_weight_unit',
        'packed_height',
        'packed_height_unit',
        'packed_width',
        'packed_width_unit',
        'packed_depth',
        'packed_depth_unit',
        'refrigerated',
        'status_id',
        'has_safety_documentation',
        'packaging_type_id',
        'category_id',
        'department_id',
        'unit_id',
        'eq_cat_id',
        'supplier_id',
        'type_id',
        'lot',
        'reagent_open_date',
        'reagent_expiry_date',
        'user_id',
        'obs',
        'acceptance_criteria',
        'metrology_notes',
        'is_reagent',
        'consumption_mode',
        'last_purchase_price',
        'standard_cost',
    ];

    protected $table = 'i_items';

    protected $hidden = ['equipmentControl'];

    protected $dates = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'refrigerated' => 'boolean',
        'is_reagent' => 'boolean',
        'has_safety_documentation' => 'boolean',
        'deleted_at' => 'datetime',
        'reagent_expiry_date' => 'date',
        'reagent_open_date' => 'date',
        'next_calibration_date' => 'date',
        'last_calibration_date' => 'date',
        'metrology_review_due_at' => 'date',
        'packed_depth' => 'decimal:2',
        'packed_width' => 'decimal:2',
        'packed_height' => 'decimal:2',
        'packed_weight' => 'decimal:2',
        'reorder_qty' => 'decimal:2',
        'metrological_uncertainty_value' => 'decimal:4',
    ];

    public function sequence(): array
    {
        return [
            'group' => ['lab_id', 'category_id'],
            'fieldName' => 'seq',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->isDirty('lab_id')) {
                throw new LogicException('Inventory item ownership cannot be reassigned.');
            }
            if ($item->isDirty('unit_id') && $item->getOriginal('unit_id') !== null && $item->inventory()->withTrashed()->exists()) {
                throw new LogicException('Inventory item unit cannot change after stock has been issued.');
            }
        });
    }

    public function scopeForLaboratory(Builder $query, int $labId): Builder
    {
        return $query->where('lab_id', $labId);
    }

    public function lab()
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    /**
     * Item Category
     *
     * @return Relationship
     */
    public function category()
    {
        return $this->belongsTo(ItemCategory::class, 'category_id');
    }

    /**
     * Item Unit
     *
     * @return Relationship
     */
    public function unit()
    {
        return $this->belongsTo(InventoryUnit::class, 'unit_id');
    }

    /**
     * Item Type
     *
     * @return Relationship
     */
    public function type()
    {
        return $this->belongsTo(InventoryItemType::class, 'type_id');
    }

    /**
     * Item Supplier
     *
     * @return Relationship
     */
    public function supplier()
    {
        return $this->belongsTo(InventoryItemSupplier::class, 'supplier_id');
    }

    /**
     * Item Status
     *
     * @return Relationship
     */
    public function status()
    {
        return $this->belongsTo(ItemStatus::class, 'status_id');
    }

    public function warehouses()
    {
        return $this->belongsToMany(InventoryItemWarehouse::class, 'inventory', 'item_id', 'warehouse_id')
            ->withPivot('qty_available', 'min_stock_level', 'reorder_point', 'status')
            ->withTimestamps();
    }

    public function inventory()
    {
        return $this->hasMany(Inventory::class, 'item_id');
    }

    public function orders()
    {
        return $this->belongsToMany(InventoryOrder::class, 'i_order_details', 'item_id', 'order_id')
            ->withPivot('qty', 'expected_date', 'actual_date', 'warehouse_id', 'status')
            ->withTimestamps();
    }

    public function transfers()
    {
        return $this->hasMany(InventoryItemTransfer::class, 'item_id');
    }

    public function scopeActive($query)
    {
        return $query->whereNull('deleted_at');
    }

    public function transactions()
    {
        return $this->hasMany(InventoryTransaction::class, 'item_id');
    }

    public function reagentConsumptions()
    {
        return $this->hasMany(ReagentConsumption::class, 'reagent_id');
    }

    public function equipmentControl(): HasOne
    {
        return $this->hasOne(EquipmentControl::class, 'inventory_item_id');
    }

    public function scopeEquipment(Builder $query): Builder
    {
        return $query->whereHas('category', fn (Builder $category): Builder => $category->withTrashed()
            ->where('inventory_type', InventoryCategoryType::EQUIPMENT->value));
    }

    public function scopeReagents(Builder $query): Builder
    {
        return $query->whereHas('category')->where(fn (Builder $items) => $items
            ->where('consumption_mode', 'reagent')
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('consumption_mode')
                ->whereHas('category', fn (Builder $category) => $category->whereLike('name', '%reagentes%'))));
    }

    public function scopeConsumables(Builder $query): Builder
    {
        return $query->whereHas('category', fn (Builder $category) => $category->where('inventory_type', InventoryCategoryType::MATERIAL->value))
            ->where(fn (Builder $items) => $items->whereIn('consumption_mode', ['consumable', 'reference'])
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('consumption_mode')
                    ->whereHas('category', fn (Builder $category) => $category->consumables())));
    }

    public function isConsumable(): bool
    {
        return $this->category && ! $this->category->trashed() && $this->category->inventory_type === InventoryCategoryType::MATERIAL
            && (in_array($this->consumption_mode, ['consumable', 'reference'], true) || ($this->consumption_mode === null && $this->category->isConsumablesCategory()));
    }

    public function canIdentifyReference(): bool
    {
        return $this->category?->inventory_type === InventoryCategoryType::MATERIAL
            && $this->unit_id && ($this->is_reagent || $this->isConsumable());
    }

    public function materialUse(): string
    {
        return $this->consumption_mode ?? ($this->is_reagent ? 'reagent' : ($this->isConsumable() ? 'consumable' : 'stock'));
    }

    public function materialUseLocked(): bool
    {
        return $this->reagentConsumptions()->exists() || ($this->materialUse() !== 'stock'
            && $this->inventory()->withTrashed()->whereHas('batches')->exists());
    }

    public function scopeForConsumption(Builder $query, User $operator): Builder
    {
        return $query->where(fn (Builder $eligible) => $eligible->reagents()
            ->when($operator->can('view_iitems'), fn (Builder $choices) => $choices->orWhere(fn (Builder $items) => $items->consumables())));
    }

    public function getTotalStockAttribute()
    {
        return $this->inventory()->sum('qty_available');
    }

    public function getIsReagentAttribute(): bool
    {
        return $this->category && $this->category->inventory_type !== InventoryCategoryType::EQUIPMENT && ($this->consumption_mode === 'reagent'
            || ($this->consumption_mode === null && stripos($this->category->name, 'reagentes') !== false));
    }

    public function getIsExpiredAttribute()
    {
        if (! $this->is_reagent || ! $this->reagent_expiry_date) {
            return false;
        }

        return $this->reagent_expiry_date->lt(today());
    }

    /** Whole calendar days until the reagent expires; negative once expired. */
    public function getDaysToExpiryAttribute(): ?int
    {
        if (! $this->is_reagent || ! $this->reagent_expiry_date) {
            return null;
        }

        return (int) today()->diffInDays($this->reagent_expiry_date->copy()->startOfDay(), false);
    }

    public function getNeedsCalibrationAttribute()
    {
        if (! $this->next_calibration_date) {
            return false;
        }

        return today()->gt($this->next_calibration_date);
    }

    public function getCalibrationStatusAttribute()
    {
        if (! $this->next_calibration_date) {
            return 'not_required';
        }

        $daysRemaining = today()->diffInDays($this->next_calibration_date, false);

        if ($daysRemaining < 0) {
            return 'overdue';
        } elseif ($daysRemaining <= 30) {
            return 'due_soon';
        } else {
            return 'up_to_date';
        }
    }

    public function getRequiresMetrologyControlAttribute(): bool
    {
        return $this->eq_cat_id !== null
            || $this->next_calibration_date !== null
            || $this->last_calibration_date !== null
            || $this->metrological_uncertainty_value !== null
            || filled($this->metrological_traceability_reference);
    }

    public function getMetrologyStatusAttribute(): string
    {
        if ($this->last_calibration_date && $this->next_calibration_date?->lte($this->last_calibration_date)) {
            return 'hold';
        }

        if (! $this->requires_metrology_control) {
            return 'not_required';
        }

        if (
            $this->metrological_uncertainty_value === null
            || blank($this->metrological_uncertainty_unit)
            || blank($this->metrological_traceability_reference)
        ) {
            return 'incomplete';
        }

        if (
            ($this->next_calibration_date && today()->gt($this->next_calibration_date))
            || ($this->metrology_review_due_at && today()->gt($this->metrology_review_due_at))
        ) {
            return 'hold';
        }

        if (
            ($this->next_calibration_date && today()->diffInDays($this->next_calibration_date, false) <= 30)
            || ($this->metrology_review_due_at && today()->diffInDays($this->metrology_review_due_at, false) <= 30)
        ) {
            return 'review_due';
        }

        return 'validated';
    }

    public function getIsMetrologicallyReadyAttribute(): bool
    {
        return EquipmentStatus::summary($this)['ready'];
    }

    public function eq_cat()
    {
        return $this->belongsTo(EquipmentCategory::class, 'eq_cat_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /**
     * Packaging Type
     *
     * @return Relationship
     */
    public function packagingType()
    {
        return $this->belongsTo(PackagingCategory::class, 'packaging_type_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function maintenance_tasks()
    {
        return $this->hasMany(MaintenanceTask::class, 'equipment_id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('documents')
            // ->acceptsMimeTypes(
            //     [
            //         'image/jpeg',
            //         'text/plain',
            //         'application/xml',
            //         'image/png',
            //         'application/pdf',
            //         'text/csv',
            //         'text/xml',
            //         'application/vnd.ms-excel',
            //         'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            //     ])
            ->useDisk('local');
    }

    public function getInventoryItemDocuments(bool $withArchived = false)
    {
        return $withArchived
            ? InventoryItemDocumentMedia::withTrashed()->where('model_type', $this->getMorphClass())->where('model_id', $this->id)->where('collection_name', 'documents')->orderBy('order_column')->get()
            : $this->getMedia('documents');
    }

    public function getMediaModel(): string
    {
        return InventoryItemDocumentMedia::class;
    }

    public function generatedInternalCode(int $sequence): string
    {
        $prefix = $this->category?->code
            ?: (self::mapInventoryItemCategory()[$this->category_id] ?? 'ITEM-C'.$this->category_id);

        return strtoupper($prefix).'-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
    }

    public static function boot()
    {
        parent::boot();

        static::creating(function ($item) {
            if (filled($item->internal_code)) {
                return;
            }

            $item->internal_code = $item->generatedInternalCode((int) $item->seq);

        });

    }

    protected static function mapInventoryItemCategory()
    {
        return [
            '1' => 'LCLD',
            '2' => 'LCLDR',
            '3' => 'LCLDC',
            '4' => 'LCLDV',
        ];
    }
}
