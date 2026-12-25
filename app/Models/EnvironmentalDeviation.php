<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\EnvironmentalDeviationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class EnvironmentalDeviation extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<EnvironmentalDeviationFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'environmental_deviations';

    public const STATES = [
        'open' => 'Por conter', 'investigating' => 'Em investigação', 'verification' => 'Por verificar', 'verified' => 'Verificado',
    ];

    public const EVENTS = [
        'contain' => 'Registou a contenção', 'investigate' => 'Registou a investigação e a correcção',
        'impact' => 'Sinalizou lotes de CQ', 'exclude' => 'Reavaliou o impacto num lote',
        'link' => 'Associou a não conformidade', 'verify' => 'Confirmou a recuperação',
        'reopen' => 'Reabriu a investigação', 'return' => 'Pediu nova correcção', 'assign' => 'Actualizou o seguimento',
    ];

    protected $fillable = ['lab_id', 'condition_id', 'state'];

    protected static function booted(): void
    {
        static::updating(function (self $deviation): void {
            if ($deviation->isDirty('condition_id')) {
                throw new LogicException('The source reading cannot be changed.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'condition_id' => 'integer', 'non_conformity_id' => 'integer', 'owner_id' => 'integer',
            'verified_by_id' => 'integer', 'recovery_id' => 'integer', 'events' => 'array',
            'due_on' => 'date:Y-m-d', 'affected_from' => 'datetime', 'corrected_at' => 'datetime', 'verified_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function condition(): BelongsTo
    {
        return $this->belongsTo(EnvironmentalCondition::class, 'condition_id');
    }

    public function recovery(): BelongsTo
    {
        return $this->belongsTo(EnvironmentalCondition::class, 'recovery_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function nonConformity(): BelongsTo
    {
        return $this->belongsTo(VAPNonConformity::class, 'non_conformity_id')->withTrashed();
    }

    /**
     * A re-opened investigation retains its earlier confirmation readings as evidence.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function recoveryIds(int $lab, array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $records = self::where('lab_id', $lab);
        $pastId = DB::raw("(event->'details'->>'recovery_id')::bigint");
        $historical = (clone $records)->whereJsonContains('events', [['operation' => 'reopen']])
            ->crossJoin(DB::raw('lateral jsonb_array_elements(events) as event'))
            ->whereIn($pastId, $ids)->select($pastId);

        return $records->whereIn('recovery_id', $ids)->select('recovery_id')->union($historical)
            ->toBase()->pluck('recovery_id')->all();
    }

    public function reference(): string
    {
        return 'AMB-'.$this->condition_id;
    }
}
