<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\EnvironmentalPlanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;

class EnvironmentalPlan extends Model implements QualityRecord
{
    /** @use HasFactory<EnvironmentalPlanFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'environmental_plans';

    protected $fillable = ['lab_id', 'area', 'location', 'owner_id', 'equipment_id', 'interval_minutes', 'limits', 'instructions'];

    protected static function booted(): void
    {
        static::creating(function (self $plan): void {
            $plan->point_key = self::pointKey($plan->area, $plan->location);
        });
        static::updating(function (self $plan): void {
            if ($plan->isDirty(['area', 'location', 'point_key'])) {
                throw new LogicException('A monitoring point cannot change its location.');
            }
        });
    }

    public static function pointKey(string $area, ?string $location): string
    {
        return hash('sha256', json_encode([Str::lower(Str::squish($area)), Str::lower(Str::squish((string) $location))], JSON_THROW_ON_ERROR));
    }

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'owner_id' => 'integer', 'equipment_id' => 'integer', 'interval_minutes' => 'integer',
            'active' => 'boolean', 'version' => 'integer', 'limits' => 'array', 'effective_at' => 'datetime',
        ];
    }

    /** @return Builder<EnvironmentalPlan> */
    public static function schedule(int $lab): Builder
    {
        $latest = EnvironmentalCondition::select('recorded_at')->where('lab_id', $lab)
            ->whereColumn('plan_id', 'environmental_plans.id')->whereColumn('plan_version', 'environmental_plans.version')
            ->latest('recorded_at')->latest('id')->limit(1);

        return self::where('lab_id', $lab)->with('owner:id,name')
            ->select('environmental_plans.*')->selectRaw("coalesce(({$latest->toSql()}) + interval_minutes * interval '1 minute', effective_at) as due_at", $latest->getBindings());
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'equipment_id');
    }

    public function readings(): HasMany
    {
        return $this->hasMany(EnvironmentalCondition::class, 'plan_id');
    }
}
