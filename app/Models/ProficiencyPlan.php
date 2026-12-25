<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use App\Support\ProficiencyPerformance;
use Database\Factories\ProficiencyPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the participation plan: how often the laboratory compares a
 * parameter with others, and why (ISO/IEC 17025:2017, 7.7.2). Whether it is
 * covered is worked out from the rounds, never stored.
 */
class ProficiencyPlan extends Model implements QualityRecord
{
    /** @use HasFactory<ProficiencyPlanFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'proficiency_plan';

    protected $fillable = ['lab_id', 'parameter', 'matrix', 'method', 'unit', 'interval_months', 'rationale', 'alternative', 'owner_id', 'active'];

    protected static function booted(): void
    {
        static::saving(function (self $plan): void {
            $plan->scope_key = self::scopeKey($plan->parameter, $plan->matrix, $plan->method);
        });
    }

    protected function casts(): array
    {
        return ['lab_id' => 'integer', 'owner_id' => 'integer', 'interval_months' => 'integer', 'active' => 'boolean'];
    }

    public static function scopeKey(string $parameter, ?string $matrix, ?string $method): string
    {
        return hash('sha256', json_encode(array_map(ProficiencyPerformance::nameKey(...), [$parameter, $matrix, $method]), JSON_THROW_ON_ERROR));
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function label(): string
    {
        return implode(' · ', array_filter([$this->parameter, $this->matrix, $this->method]));
    }
}
