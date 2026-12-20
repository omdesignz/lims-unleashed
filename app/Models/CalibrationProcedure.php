<?php

namespace App\Models;

use App\Support\CalibrationEngine;
use Database\Factories\CalibrationProcedureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * How one kind of instrument is calibrated and how its uncertainty is built. The whole
 * method lives in `configuration`, so a laboratory adds a new kind of instrument without code.
 */
class CalibrationProcedure extends Model
{
    /** @use HasFactory<CalibrationProcedureFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    public const STATUSES = ['draft' => 'Rascunho', 'active' => 'Em vigor', 'retired' => 'Retirado'];

    public const DISCIPLINES = [
        'mass' => 'Massa',
        'temperature' => 'Temperatura',
        'humidity' => 'Humidade',
        'pressure' => 'Pressão',
        'force' => 'Força',
        'length' => 'Comprimento',
        'volume' => 'Volume',
        'electrical' => 'Electricidade',
        'time' => 'Tempo e frequência',
        'chemical' => 'Química e físico-química',
        'optical' => 'Óptica',
        'other' => 'Outra grandeza',
    ];

    public const MODELS = [
        CalibrationEngine::INDICATION => 'Valor de referência conhecido',
        CalibrationEngine::COMPARISON => 'Leitura lado a lado com o padrão',
        CalibrationEngine::MEASURE => 'Medida medida pelo padrão',
        CalibrationEngine::SUBSTITUTION => 'Comparação com o padrão num comparador',
    ];

    protected $fillable = [
        'lab_id', 'code', 'title', 'revision', 'discipline', 'model', 'unit', 'method_reference', 'description',
        'configuration', 'status', 'approved_by_id', 'approved_at', 'created_by_id',
    ];

    protected function casts(): array
    {
        return ['configuration' => 'array', 'revision' => 'integer', 'approved_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges()->useLogName('calibration_procedures');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(CalibrationJob::class);
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(CalibrationInstrument::class);
    }

    /** What a job keeps of the procedure it was done with. @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            ...$this->only(['id', 'code', 'title', 'revision', 'discipline', 'model', 'unit', 'method_reference']),
            'configuration' => $this->configuration,
        ];
    }
}
