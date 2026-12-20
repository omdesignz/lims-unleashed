<?php

namespace App\Models;

use Database\Factories\CalibrationInstrumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An instrument the laboratory calibrates: a customer's, or the laboratory's own equipment
 * when it is tied to an inventory item.
 */
class CalibrationInstrument extends Model
{
    /** @use HasFactory<CalibrationInstrumentFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'lab_id', 'customer_id', 'inventory_item_id', 'calibration_procedure_id', 'code', 'name', 'discipline',
        'manufacturer', 'model', 'serial_number', 'customer_tag', 'location', 'unit', 'range_min', 'range_max',
        'resolution', 'accuracy_class', 'tolerance', 'interval_months', 'status', 'notes', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'range_min' => 'float', 'range_max' => 'float', 'resolution' => 'float', 'tolerance' => 'array', 'interval_months' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges()->useLogName('calibration_instruments');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(CalibrationProcedure::class, 'calibration_procedure_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(CalibrationJob::class);
    }

    /** What a job and its certificate keep of the instrument. @return array<string, mixed> */
    public function snapshot(): array
    {
        return $this->only([
            'id', 'code', 'name', 'manufacturer', 'model', 'serial_number', 'customer_tag', 'location', 'unit',
            'range_min', 'range_max', 'resolution', 'accuracy_class', 'tolerance',
        ]);
    }
}
