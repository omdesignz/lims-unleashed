<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\AuditCheckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One question of an audit and what the auditor found. */
class AuditCheck extends Model implements QualityRecord
{
    /** @use HasFactory<AuditCheckFactory> */
    use HasFactory, KeepsQualityHistory;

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
        return ['lab_id' => 'integer', 'audit_id' => 'integer', 'position' => 'integer', 'non_conformity_id' => 'integer', 'answered_at' => 'datetime'];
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

    public function nonConformity(): BelongsTo
    {
        return $this->belongsTo(VAPNonConformity::class, 'non_conformity_id');
    }
}
