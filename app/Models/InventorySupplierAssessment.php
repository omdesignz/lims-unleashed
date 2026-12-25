<?php

namespace App\Models;

use App\Models\Concerns\QualityRecord;
use Database\Factories\InventorySupplierAssessmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class InventorySupplierAssessment extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<InventorySupplierAssessmentFactory> */
    use HasFactory, InteractsWithMedia, SoftDeletes;

    public const LOG = 'supplier_qualifications';

    public const WORK = ['draft', 'pending', 'returned'];

    public const DECISIONS = ['approved' => 'Aprovado', 'conditional' => 'Condicional', 'suspended' => 'Suspenso', 'rejected' => 'Rejeitado'];

    public const SCOPES = ['supply' => 'Artigos e materiais', 'maintenance' => 'Manutenção', 'calibration' => 'Calibração externa'];

    public const SCORES = ['delivery_score' => 'Entrega', 'quality_score' => 'Qualidade', 'compliance_score' => 'Documentação', 'responsiveness_score' => 'Resposta'];

    public const PHASES = ['legacy' => 'Registo anterior', 'draft' => 'Em preparação', 'pending' => 'Por decidir', 'returned' => 'A corrigir', 'decided' => 'Decisão registada', 'cancelled' => 'Cancelada'];

    public const RISKS = ['low' => 'Baixo', 'medium' => 'Médio', 'high' => 'Elevado', 'critical' => 'Crítico'];

    public const ACTIONS = ['open' => 'Medidas por executar', 'verification' => 'Eficácia por verificar', 'verified' => 'Eficácia verificada'];

    protected $attributes = ['phase' => 'legacy', 'history' => '[]'];

    protected $hidden = ['history', 'evidence_snapshot'];

    protected $fillable = [
        'lab_id',
        'inventory_item_supplier_id',
        'supply_scopes', 'scope_notes', 'owner_id', 'follow_up_due_at',
        'department_id',
        'assessed_by_user_id',
        'assessment_date',
        'next_review_at',
        'status',
        'risk_level',
        'total_score',
        'delivery_score',
        'quality_score',
        'compliance_score',
        'responsiveness_score',
        'evidence_reference',
        'approved_supplier',
        'is_active',
        'strengths',
        'gaps',
        'corrective_actions',
        'follow_up_actions',
        'notes',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $assessment): void {
            if ($assessment->isDirty(['lab_id', 'inventory_item_supplier_id'])) {
                throw new LogicException('A supplier assessment cannot change its owning laboratory.');
            }
            if ($assessment->getOriginal('phase') === 'cancelled'
                || (in_array($assessment->getOriginal('phase'), ['decided', 'legacy'], true)
                    && array_diff(array_keys($assessment->getDirty()), ['history', 'action_state', 'followed_by_id', 'held_at', 'hold_reason', 'updated_at']))) {
                throw new LogicException('An effective supplier qualification must be superseded, never rewritten.');
            }
        });
        static::deleting(fn () => throw new LogicException('Cancel the draft or record a new qualification.'));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function reference(): string
    {
        return 'AF-'.$this->id;
    }

    public function revision(): string
    {
        $attributes = $this->getRawOriginal();
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }

    public function scopeDecisions(Builder $query): Builder
    {
        return $query->whereIn('phase', ['legacy', 'decided'])->where('is_active', true)
            ->where('assessment_date', '<=', today()->toDateString());
    }

    public function scopeCurrent(Builder $query, ?int $lab = null): Builder
    {
        $latest = self::query()->decisions()->when($lab, fn (Builder $q) => $q->where('lab_id', $lab))
            ->select('id')->distinct('lab_id', 'inventory_item_supplier_id')
            ->orderBy('lab_id')->orderBy('inventory_item_supplier_id')->latest('assessment_date')->latest('id');

        return $query->whereIn($this->qualifyColumn('id'), $latest);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    protected function casts(): array
    {
        return [
            'history' => 'array', 'supply_scopes' => 'array', 'evidence_snapshot' => 'array',
            'reviewed_at' => 'datetime', 'held_at' => 'datetime', 'follow_up_due_at' => 'date',
            'lab_id' => 'integer',
            'assessment_date' => 'date',
            'next_review_at' => 'date',
            'approved_supplier' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(InventoryItemSupplier::class, 'inventory_item_supplier_id');
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function assessedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by_user_id');
    }
}
