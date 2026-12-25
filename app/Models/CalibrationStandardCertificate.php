<?php

namespace App\Models;

use App\Models\Concerns\QualityRecord;
use Carbon\CarbonInterface;
use Database\Factories\CalibrationStandardCertificateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * One calibration of a standard by a higher laboratory: the link that makes a result
 * traceable. A certificate that a job relied on is never changed; a new one is added.
 */
class CalibrationStandardCertificate extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<CalibrationStandardCertificateFactory> */
    use HasFactory, InteractsWithMedia;

    public const LOG = 'calibration_reference_certificates';

    public const DECISIONS = [
        'legacy' => 'Registo anterior', 'pending' => 'Por rever', 'returned' => 'A corrigir',
        'approved' => 'Aprovado', 'withdrawn' => 'Retirado', 'cancelled' => 'Cancelado',
    ];

    public const ORIGINS = [
        'external' => 'Laboratório externo', 'comparison' => 'Comparação com outros padrões', 'internal' => 'Certificado emitido no laboratório',
    ];

    public const ACCEPTED = ['approved', 'legacy'];

    public const HISTORICAL = [...self::ACCEPTED, 'withdrawn'];

    protected $fillable = [
        'calibration_standard_id', 'number', 'issuer', 'accreditation', 'calibrated_at', 'due_at', 'coverage_factor',
        'drift', 'values', 'notes', 'created_by_id', 'origin', 'method', 'reference', 'source_certificate_id', 'evidence_reference',
    ];

    protected function casts(): array
    {
        return [
            'calibrated_at' => 'date:Y-m-d', 'due_at' => 'date:Y-m-d', 'coverage_factor' => 'float', 'drift' => 'float', 'values' => 'array',
            'events' => 'array', 'chain_snapshot' => 'array', 'reviewed_at' => 'datetime', 'source_certificate_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $certificate): void {
            $previous = $certificate->getOriginal('decision');
            if ($certificate->isDirty('calibration_standard_id')
                || in_array($previous, ['withdrawn', 'cancelled'], true)
                || (in_array($previous, self::ACCEPTED, true)
                    && (! in_array($certificate->decision, [$previous, 'withdrawn'], true)
                        || array_diff(array_keys($certificate->getDirty()), ['decision', 'events', 'updated_at'])))) {
                throw new LogicException('An accepted calibration reference cannot be rewritten.');
            }
        });
        static::deleting(fn () => throw new LogicException('Cancel the submission or withdraw the certificate.'));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function reference(): string
    {
        return 'PAD-'.$this->id;
    }

    public function getLabIdAttribute(): int
    {
        return (int) $this->standard->lab_id;
    }

    public function revision(): string
    {
        $attributes = array_intersect_key($this->getRawOriginal(), array_flip([
            ...$this->getFillable(), 'id', 'decision', 'reviewed_at', 'review_note', 'reviewed_by_id', 'chain_snapshot', 'events', 'updated_at',
        ]));
        if (in_array($this->decision, self::ACCEPTED, true)) {
            $latest = $this->relationLoaded('issues') ? $this->issues->first() : $this->issues()->first(['id', 'verified_at']);
            $attributes['investigation'] = [$latest?->id, $latest?->verified_at?->toIso8601String()];
        }
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }

    public function parents(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'calibration_reference_links', 'certificate_id', 'parent_id')->orderBy('id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(CalibrationTraceIssue::class, 'reference_id')->latest('id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CalibrationCertificate::class, 'source_certificate_id');
    }

    public function standard(): BelongsTo
    {
        return $this->belongsTo(CalibrationStandard::class, 'calibration_standard_id')->withTrashed();
    }

    public function jobs(): BelongsToMany
    {
        return $this->belongsToMany(CalibrationJob::class, 'calibration_job_standards');
    }

    public function covers(CarbonInterface $day): bool
    {
        return $this->calibrated_at->startOfDay()->lte($day) && $this->due_at->endOfDay()->gte($day);
    }
}
