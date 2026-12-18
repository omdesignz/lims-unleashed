<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class QualityCertificateRevision extends Model
{
    use SoftDeletes;

    public const LOG = 'iso-revision';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'quality_certificate_revisions';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'quality_certificate_id',
        'revision_number',
        'version',
        'change_reason',
        'change_type',
        'change_description',
        'created_by_id',
        'approved_by_id',
        'is_current',
        'effective_date',
        'superseded_date',
        'snapshot_data',
        'activity_log_ids',
        'compliance_metadata',
        'revisable_type',
        'revisable_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_current' => 'boolean',
        'effective_date' => 'datetime',
        'superseded_date' => 'datetime',
        'snapshot_data' => 'array',
        'activity_log_ids' => 'array',
        'compliance_metadata' => 'array',
    ];

    public function qualityCertificate(): BelongsTo
    {
        return $this->belongsTo(QualityCertificate::class);
    }

    /**
     * Relationship: User who created this revision
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    /**
     * Relationship: User who approved this revision
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id')->withTrashed();
    }

    /**
     * Relationship: Polymorphic relation for revisable entities
     * (allows the revision system to work with other models if needed)
     */
    public function revisable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function calculateVersion(int $revisionNumber, ?string $previous = null): string
    {
        $index = $revisionNumber - 1;
        if ($previous && preg_match('/^(\d{1,8})\.(\d{1,8})$/', $previous, $parts)) {
            $index = max($index, ((int) $parts[1] - 1) * 10 + (int) $parts[2] + 1);
        }

        return sprintf('%d.%d', intdiv($index, 10) + 1, $index % 10);
    }

    public function hasMatchingEvidence(): bool
    {
        $event = ISOActivityLog::query()->whereKey($this->activity_log_ids ?? [])
            ->where('log_name', self::LOG)->where('subject_id', $this->id)
            ->whereIn('subject_type', [$this->getMorphClass(), self::class])
            ->where('event', 'revised')->first();

        return $event && $this->snapshot_data && $this->approved_by_id && filled($this->change_reason)
            && (int) $event->causer_id === (int) $this->approved_by_id
            && (int) $event->properties->get('certificate_id') === (int) $this->quality_certificate_id
            && $event->properties->get('change_reason') === $this->change_reason
            && $event->properties->get('change_type') === $this->change_type
            && $event->properties->get('version') === $this->version
            && $event->properties->get('snapshot_sha256') === hash('sha256', json_encode($this->snapshot_data, JSON_THROW_ON_ERROR));
    }

    /**
     * Get all change types with their descriptions
     */
    public static function getChangeTypes(): array
    {
        return [
            'CREATED' => 'Criação inicial do certificado',
            'UPDATED' => 'Actualização ou modificação regular',
            'CORRECTED' => 'Correcção de erros ou incorrecções',
            'REISSUED' => 'Reemissão do certificado',
            'WITHDRAWN' => 'Retirada ou cancelamento',
        ];
    }

    /**
     * Get change type description
     */
    public function getChangeTypeDescriptionAttribute(): string
    {
        $descriptions = self::getChangeTypes();

        return $descriptions[$this->change_type] ?? 'Tipo de alteração desconhecido';
    }
}
