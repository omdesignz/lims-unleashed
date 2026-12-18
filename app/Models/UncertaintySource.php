<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UncertaintySource extends Model
{
    use KeepsQualityHistory;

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
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'is_active' => 'boolean',
        ];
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
