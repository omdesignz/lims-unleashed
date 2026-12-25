<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\QualityImprovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class QualityImprovement extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<QualityImprovementFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'quality_improvements';

    public const MANAGE = 'manage_improvements';

    public const READ = ['view_occurrences', self::MANAGE];

    public const PRIORITIES = ['high' => 'Alta', 'normal' => 'Normal', 'low' => 'Baixa'];

    public const STAGES = [
        'proposed' => 'Por avaliar', 'implementing' => 'Em execução', 'verifying' => 'Verificar eficácia',
        'rework' => 'Rever plano', 'recheck' => 'Rever eficácia', 'effective' => 'Eficácia confirmada', 'dismissed' => 'Não prosseguida',
    ];

    protected $fillable = [
        'lab_id', 'created_by_id', 'title', 'opportunity', 'benefit', 'area', 'priority', 'owner_id', 'decide_by',
    ];

    protected $attributes = ['priority' => 'normal', 'status' => 'proposed', 'cycle' => 0, 'workflow_revision' => 0];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'owner_id' => 'integer', 'reviewer_id' => 'integer', 'created_by_id' => 'integer',
            'events' => 'array', 'workflow_revision' => 'integer', 'cycle' => 'integer', 'objective_id' => 'integer',
            'baseline' => 'float', 'target' => 'float', 'result' => 'float', 'decide_by' => 'date:Y-m-d',
            'verify_on' => 'date:Y-m-d', 'implemented_at' => 'datetime', 'verified_at' => 'datetime',
            'baseline_start' => 'date:Y-m-d', 'confirmation_start' => 'date:Y-m-d',
        ];
    }

    /** Unlinking a source leaves its history and all supporting files in this record.
     * @param  list<array<string,mixed>>  $links
     * @return list<string>
     */
    public function accessTypes(array $links): array
    {
        return array_values(array_unique([...array_column($links, 'type'), ...array_column($this->events ?? [], 'source_type')]));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function reference(): string
    {
        return 'MC-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function url(): string
    {
        return route('improvements.show', $this);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @return HasMany<ImprovementAction, $this> */
    public function actions(): HasMany
    {
        return $this->hasMany(ImprovementAction::class, 'improvement_id')->orderBy('cycle')->orderBy('due_on')->orderBy('id');
    }

    /** @return list<int> */
    public function requiredLinks(): array
    {
        return collect($this->events)->where('operation', 'plan')->last()['required_links'] ?? [];
    }

    /** @return list<int> */
    public function coordinators(): array
    {
        return collect($this->events)->where('cycle', $this->cycle)->whereIn('operation', ['plan', 'reschedule'])
            ->pluck('owner_id')->push($this->owner_id)->filter()->unique()->values()->all();
    }

    public function meets(float $value): bool
    {
        return $this->direction === 'at_least' ? $value >= $this->target : $value <= $this->target;
    }
}
