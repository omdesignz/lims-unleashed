<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\ProficiencyFindingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * What the laboratory did about one result of a round that did not go well.
 * It exists from the first work on it; until then the result alone says it is due.
 */
class ProficiencyFinding extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<ProficiencyFindingFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'proficiency_finding';

    /** The round as a whole, when it has no result by parameter. */
    public const ROUND = '*';

    public const STATES = [
        'open' => 'Por avaliar', 'investigating' => 'Em investigação', 'verification' => 'Por verificar', 'verified' => 'Verificado',
    ];

    public const EVENTS = [
        'assess' => 'Avaliou o impacto', 'investigate' => 'Registou a causa e a correcção',
        'impact' => 'Sinalizou lotes de CQ', 'exclude' => 'Reavaliou o impacto num lote',
        'link' => 'Associou a não conformidade', 'verify' => 'Verificou a eficácia',
        'reopen' => 'Reabriu a investigação', 'return' => 'Pediu nova correcção', 'assign' => 'Actualizou o seguimento',
    ];

    public const EVIDENCE = ['round' => 'Ronda posterior satisfatória', 'chart' => 'Carta de controlo sob controlo', 'document' => 'Documento anexado'];

    protected $fillable = ['lab_id', 'proficiency_test_id', 'name', 'name_key', 'state'];

    protected static function booted(): void
    {
        static::updating(function (self $finding): void {
            if ($finding->isDirty(['proficiency_test_id', 'name_key'])) {
                throw new LogicException('The result under follow-up cannot be changed.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'proficiency_test_id' => 'integer', 'non_conformity_id' => 'integer', 'owner_id' => 'integer',
            'verified_by_id' => 'integer', 'events' => 'array', 'due_on' => 'date:Y-m-d', 'corrected_on' => 'date:Y-m-d', 'verified_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(ProficiencyTest::class, 'proficiency_test_id')->withTrashed();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function nonConformity(): BelongsTo
    {
        return $this->belongsTo(VAPNonConformity::class, 'non_conformity_id')->withTrashed();
    }

    /** Settled by its own verification or, once it is in a non-conformity, by the effectiveness confirmed there. */
    public function isSettled(): bool
    {
        return $this->non_conformity_id ? $this->nonConformity?->verified_at !== null : $this->verified_at !== null;
    }

    public function reference(): string
    {
        return 'EAP-'.$this->proficiency_test_id.'-'.$this->id;
    }
}
