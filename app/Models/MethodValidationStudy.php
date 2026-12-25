<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use App\Support\MethodValidationCalculation;
use Database\Factories\MethodValidationStudyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One characteristic studied: the readings, the limit set for it and what they show. */
class MethodValidationStudy extends Model implements QualityRecord
{
    /** @use HasFactory<MethodValidationStudyFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'method_validation_studies';

    public const CRITERIA = ['characteristic', 'title', 'criterion', 'minimum_count', 'limit_min', 'limit_max'];

    public const OBSERVATIONS = [
        'readings', 'reference_value', 'reference_uncertainty', 'judged', 'notes', 'performed_at', 'performed_by_id',
        'control_evidence', 'from_controls', 'material_use_id', 'material_evidence', 'confirmed_version',
    ];

    /** Changing one of these changes what the study shows. */
    public const FIGURES = ['characteristic', 'readings', 'reference_value', 'reference_uncertainty', 'limit_min', 'limit_max', 'judged', 'minimum_count'];

    protected $fillable = [
        'lab_id', 'validation_id', ...self::CRITERIA, 'readings', 'reference_value', 'reference_uncertainty',
        'judged', 'notes', 'performed_at', 'performed_by_id',
    ];

    protected $attributes = ['from_controls' => false];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'validation_id' => 'integer', 'minimum_count' => 'integer', 'confirmed_version' => 'integer',
            'material_use_id' => 'integer', 'material_evidence' => 'array', 'control_evidence' => 'array', 'from_controls' => 'boolean',
            'readings' => 'array', 'reference_value' => 'float', 'reference_uncertainty' => 'float',
            'limit_min' => 'float', 'limit_max' => 'float', 'performed_at' => 'date:Y-m-d', 'performed_by_id' => 'integer',
        ];
    }

    /** @return array{figures: array<string, float|int|null>, value: ?float, meets: ?bool, issue: ?string} */
    public function result(): array
    {
        return MethodValidationCalculation::evaluate($this->only(self::FIGURES));
    }

    public function label(): string
    {
        return $this->title ?: MethodValidationCalculation::CHARACTERISTICS[$this->characteristic];
    }

    public function qualitative(): bool
    {
        return in_array($this->characteristic, MethodValidationCalculation::JUDGED, true);
    }

    public function notesAreEvidence(): bool
    {
        return $this->qualitative() || ($this->characteristic === 'trueness' && ! $this->material_use_id);
    }

    public function materialUse(): BelongsTo
    {
        return $this->belongsTo(ReagentConsumption::class, 'material_use_id');
    }

    public function validation(): BelongsTo
    {
        return $this->belongsTo(MethodValidation::class, 'validation_id');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_id');
    }
}
