<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\ManagementReviewDecisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ManagementReviewDecision extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<ManagementReviewDecisionFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'quality_management_decisions';

    public const CATEGORIES = [
        'improvement' => 'Melhoria do serviço', 'system' => 'Eficácia do sistema',
        'resources' => 'Recursos', 'change' => 'Alteração de processos',
    ];

    public const STAGES = [
        'proposed' => 'Por aprovar', 'open' => 'Por executar', 'implemented' => 'Verificar eficácia',
        'rework' => 'Rever execução', 'verified' => 'Eficácia confirmada', 'withdrawn' => 'Revogada',
    ];

    protected $attributes = ['status' => 'proposed', 'events' => '[]', 'await_resolution' => false];

    protected $fillable = [
        'category', 'decision', 'criterion', 'input_key', 'source_type', 'source_id',
        'owner_id', 'due_on', 'verify_on', 'await_resolution',
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'review_id' => 'integer', 'owner_id' => 'integer',
            'source_id' => 'integer', 'await_resolution' => 'boolean',
            'due_on' => 'date:Y-m-d', 'verify_on' => 'date:Y-m-d', 'events' => 'array',
            'activated_at' => 'datetime', 'implemented_at' => 'datetime', 'verified_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(ManagementReview::class, 'review_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function reference(): string
    {
        return 'DG-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function url(): string
    {
        return route('management-reviews.show', [$this->review_id, 'decision' => $this->id]);
    }
}
