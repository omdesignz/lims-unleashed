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
    use HasFactory, KeepsQualityHistory {
        revision as private recordRevision;
    }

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

    /** Prompts for the author. Selection records an unquantified source without assuming a value or distribution. */
    public const PROMPTS = [
        'repeatability' => ['type' => 'method', 'title' => 'Repetibilidade', 'hint' => 'A variação entre leituras já está representada no estudo ou no controlo interno?'],
        'calibration' => ['type' => 'equipment', 'title' => 'Calibração do equipamento', 'hint' => 'Que incerteza e factor de expansão constam do certificado?'],
        'resolution' => ['type' => 'equipment', 'title' => 'Resolução do instrumento', 'hint' => 'Qual é o menor incremento indicado pelo instrumento?'],
        'reference' => ['type' => 'reference_material', 'title' => 'Valor de referência', 'hint' => 'Que valor certificado e que incerteza se aplicam a este nível?'],
        'environment' => ['type' => 'environment', 'title' => 'Condições ambientais', 'hint' => 'Como afectam as condições registadas a grandeza medida?'],
        'sampling' => ['type' => 'sampling', 'title' => 'Amostragem', 'hint' => 'O âmbito inclui a colheita ou a heterogeneidade da amostra?'],
        'operators' => ['type' => 'personnel', 'title' => 'Variação entre operadores', 'hint' => 'O estudo de precisão já inclui diferentes operadores?'],
    ];

    /** What the combined uncertainty is worked out from. */
    public const FIGURES = ['id', 'value', 'is_relative', 'distribution', 'coverage_factor', 'sensitivity', 'degrees_of_freedom', 'input_unit', 'output_unit'];

    protected $hidden = ['method_snapshot', 'control_snapshot', 'methodStudy', 'method_study'];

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
        'input_unit',
        'value',
        'is_relative',
        'distribution',
        'coverage_factor',
        'sensitivity',
        'degrees_of_freedom',
        'replicates',
        'readings_per_result',
        'evidence',
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'is_active' => 'boolean',
            'budget_id' => 'integer',
            'method_study_id' => 'integer',
            'method_snapshot' => 'array',
            'value' => 'float',
            'is_relative' => 'boolean',
            'coverage_factor' => 'float',
            'sensitivity' => 'float',
            'degrees_of_freedom' => 'float',
            'parameter_id' => 'integer',
            'replicates' => 'array',
            'readings_per_result' => 'integer',
            'control_snapshot' => 'array',
        ];
    }

    /** Older signed estimates have no explicit unit columns. */
    public function revision(): string
    {
        $raw = $this->getRawOriginal();
        if (! isset($raw['input_unit']) && ! isset($raw['output_unit'])) {
            unset($raw['input_unit'], $raw['output_unit']);

            return hash('sha256', json_encode($raw, JSON_THROW_ON_ERROR));
        }

        return $this->recordRevision();
    }

    /** @return BelongsTo<UncertaintyBudget, $this> */
    public function budget(): BelongsTo
    {
        return $this->belongsTo(UncertaintyBudget::class, 'budget_id');
    }

    /** @return BelongsTo<MethodValidationStudy, $this> */
    public function methodStudy(): BelongsTo
    {
        return $this->belongsTo(MethodValidationStudy::class);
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
