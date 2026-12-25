<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a laboratory analyses before a received lot of this material may be used. */
class RawMaterialPlan extends Model
{
    public const CATEGORIES = ['raw_material', 'ingredient', 'packaging_material', 'intermediate', 'finished_product', 'culture_medium', 'reagent', 'other'];

    protected $fillable = [
        'lab_id', 'inventory_item_id', 'product_id', 'customer_id', 'warehouse_id', 'profile_ids',
        'material_category', 'sampling_notes', 'active', 'updated_by_id',
    ];

    protected function casts(): array
    {
        return ['profile_ids' => 'array', 'active' => 'boolean'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }
}
