<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\AuditCheckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/** One question of an audit and what the auditor found. */
class AuditCheck extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<AuditCheckFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public const LOG = 'quality_audit_checks';

    public const VERDICTS = [
        'conform' => 'Conforme',
        'nonconform' => 'Não conforme',
        'observation' => 'Observação',
        'opportunity' => 'Oportunidade de melhoria',
        'not_applicable' => 'Não aplicável',
    ];

    /** Verdicts that say something has to be looked at. */
    public const FINDINGS = ['nonconform', 'observation', 'opportunity'];

    protected $fillable = ['lab_id', 'audit_id', 'position', 'clause', 'question', 'verdict', 'evidence', 'non_conformity_id', 'answered_by_id', 'answered_at'];

    protected function casts(): array
    {
        return ['lab_id' => 'integer', 'audit_id' => 'integer', 'position' => 'integer', 'non_conformity_id' => 'integer', 'answered_at' => 'datetime',
            'follow_up_owner_id' => 'integer', 'follow_up_due_on' => 'date:Y-m-d',
            'evidence_files' => 'array', 'follow_up_history' => 'array', 'followed_up_at' => 'datetime', 'reviewed_revision' => 'integer'];
    }

    /** What a non-conformity quotes to point back here: AI-0003.07. */
    public function reference(): string
    {
        return 'AI-'.str_pad((string) $this->audit_id, 4, '0', STR_PAD_LEFT).'.'.str_pad((string) $this->position, 2, '0', STR_PAD_LEFT);
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(InternalAudit::class, 'audit_id');
    }

    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by_id');
    }

    public function followUpOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_owner_id');
    }

    public function isFinding(): bool
    {
        return in_array($this->verdict, self::FINDINGS, true);
    }

    /** The new dossier also carries the audit title and department, which can change independently of the answer. */
    public function sourceRevision(): string
    {
        return hash('sha256', $this->revision().json_encode($this->audit->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    public function hasFollowUp(): bool
    {
        return $this->non_conformity_id !== null || filled($this->follow_up_history);
    }

    /**
     * @param  list<array{id:int,name:string,sha256:string,size:int}>  $files
     * @return list<array{id:int,name:string,size:int,url:string}>
     */
    public function fileLinks(array $files): array
    {
        return array_map(fn (array $file): array => [
            'id' => $file['id'], 'name' => $file['name'], 'size' => $file['size'],
            'url' => route('internal-audits.checks.files', [$this->audit_id, $this->id, $file['id']]),
        ], $files);
    }

    public function findingUrl(): string
    {
        return route('internal-audits.show', [$this->audit_id, 'finding' => $this->id]);
    }

    public function nonConformity(): BelongsTo
    {
        return $this->belongsTo(VAPNonConformity::class, 'non_conformity_id');
    }
}
