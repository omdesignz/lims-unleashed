<?php

namespace App\Models;

use Database\Factories\CalibrationStandardFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** A reference standard: what the laboratory compares instruments with. */
class CalibrationStandard extends Model
{
    /** @use HasFactory<CalibrationStandardFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    /** Separate pieces that may be added up (weights, gauge blocks). */
    public const SET = 'set';

    /** An instrument read along a scale, corrected between its certified points. */
    public const SCALE = 'scale';

    public const KINDS = [self::SET => 'Peças com valor certificado', self::SCALE => 'Instrumento com escala'];

    public const STATUSES = ['active' => 'Em uso', 'suspended' => 'Suspenso', 'retired' => 'Retirado'];

    protected $fillable = [
        'lab_id', 'inventory_item_id', 'code', 'name', 'discipline', 'kind', 'unit', 'manufacturer', 'model',
        'serial_number', 'status', 'status_reason', 'notes', 'created_by_id',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges()->useLogName('calibration_standards');
    }

    public function revision(): string
    {
        $attributes = $this->getRawOriginal();
        unset($attributes['jobs_count'], $attributes['issues_count']);
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(CalibrationStandardCertificate::class)->orderByDesc('calibrated_at')->orderByDesc('id');
    }

    public function currentCertificate(): HasOne
    {
        return $this->hasOne(CalibrationStandardCertificate::class)->ofMany(
            ['calibrated_at' => 'max', 'id' => 'max'],
            fn (Builder $query) => $query->where('decision', '!=', 'cancelled')->where('calibrated_at', '<=', today()->toDateString()),
        );
    }
}
