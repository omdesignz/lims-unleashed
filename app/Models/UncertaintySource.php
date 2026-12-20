<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\UncertaintySourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UncertaintySource extends Model implements QualityRecord
{
    /** @use HasFactory<UncertaintySourceFactory> */
    use HasFactory, KeepsQualityHistory;

    public const MANAGE = 'manage_uncertainty_sources';

    public const READ = ['view_parameters', self::MANAGE];

    public const LOG = 'quality_uncertainty_sources';

    public const TYPES = [
        'equipment' => 'Equipamento',
        'method' => 'Método',
        'environment' => 'Ambiente',
        'sampling' => 'Amostragem',
        'personnel' => 'Pessoal',
        'reference_material' => 'Material de referência',
    ];

    /** What the combined uncertainty is worked out from. */
    public const FIGURES = ['id', 'value', 'is_relative', 'distribution', 'coverage_factor', 'sensitivity', 'degrees_of_freedom'];

    protected $fillable = [
        'lab_id',
        'title',
        'source_type',
        'department_id',
        'parameter_id',
        'inventory_item_id',
        'description',
        'estimation_method',
        'control_strategy',
        'is_active',
        'budget_id',
        'value',
        'is_relative',
        'distribution',
        'coverage_factor',
        'sensitivity',
        'degrees_of_freedom',
        'replicates',
        'evidence',
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'is_active' => 'boolean',
            'budget_id' => 'integer',
            'value' => 'float',
            'is_relative' => 'boolean',
            'coverage_factor' => 'float',
            'sensitivity' => 'float',
            'degrees_of_freedom' => 'float',
            'replicates' => 'array',
        ];
    }

    /** @return BelongsTo<UncertaintyBudget, $this> */
    public function budget(): BelongsTo
    {
        return $this->belongsTo(UncertaintyBudget::class, 'budget_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(Parameter::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
