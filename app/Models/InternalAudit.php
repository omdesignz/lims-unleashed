<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\InternalAuditFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/** One audit of the programme (ISO/IEC 17025:2017, 8.8): who audits what, when, and what was found. */
class InternalAudit extends Model implements QualityRecord
{
    /** @use HasFactory<InternalAuditFactory> */
    use HasFactory, KeepsQualityHistory {
        revision as private planRevision;
    }

    public const LOG = 'quality_audits';

    public const MANAGE = 'manage_audits';

    public const READ = ['view_occurrences', self::MANAGE];

    public const PLANNED = 'planned';

    public const RUNNING = 'in_progress';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    public const OPEN = [self::PLANNED, self::RUNNING];

    public const KINDS = ['internal' => 'Interna', 'witness' => 'Observação de ensaio', 'external' => 'Externa'];

    protected $fillable = [
        'lab_id', 'title', 'kind', 'scope', 'criteria', 'objectives', 'agenda', 'department_id', 'lead_auditor_id', 'auditor_ids', 'external_auditor', 'auditee_id',
        'planned_from', 'planned_until', 'status', 'started_at', 'strengths', 'conclusion', 'closed_at', 'closed_by_id', 'created_by_id',
    ];

    protected $attributes = ['status' => self::PLANNED, 'kind' => 'internal'];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'department_id' => 'integer', 'lead_auditor_id' => 'integer', 'auditee_id' => 'integer', 'auditor_ids' => 'array',
            'planned_from' => 'date:Y-m-d', 'planned_until' => 'date:Y-m-d', 'started_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    /** A report cannot be signed from an older checklist, even if the plan has not changed. */
    public function revision(): string
    {
        $checks = $this->relationLoaded('checks') ? $this->checks : $this->checks()->where('lab_id', $this->lab_id)->get();

        return hash('sha256', $this->planRevision().$checks->map->revision()->implode(''));
    }

    /** @return list<int> */
    public function teamIds(): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter([$this->lead_auditor_id, ...($this->auditor_ids ?? [])]))));
    }

    /** The area representative can provide evidence but cannot assess their own work. */
    public function ensureIndependent(User $actor): void
    {
        if ($this->auditee_id === $actor->id) {
            throw ValidationException::withMessages(['audit' => 'Quem responde pela área não pode avaliar o seu próprio trabalho. Peça a outro auditor que faça a revisão.']);
        }
    }

    /**
     * A reopening retains the last issued conclusion, including for reports issued before revision numbering.
     * Returning a cancelled plan to the programme does not create a report revision.
     *
     * @return list<array{revision:int,conclusion:?string,strengths:?string,closed_at:?string,reopened_at:string,reopened_by:?string,decision:string}>
     */
    public function previousReports(): array
    {
        return $this->history()->where('event', 'reopened')->with('causer:id,name')->get()
            ->filter(fn (ISOActivityLog $entry): bool => data_get($entry->attribute_changes, 'old.status') === self::CLOSED
                && (int) data_get($entry->attribute_changes, 'old.lab_id') === $this->lab_id)
            ->reverse()->values()->map(fn (ISOActivityLog $entry, int $index): array => [
                'revision' => $index,
                'conclusion' => data_get($entry->attribute_changes, 'old.conclusion'),
                'strengths' => data_get($entry->attribute_changes, 'old.strengths'),
                'closed_at' => data_get($entry->attribute_changes, 'old.closed_at'),
                'reopened_at' => $entry->created_at->toIso8601String(),
                'reopened_by' => $entry->causer?->name, 'decision' => $entry->description,
            ])->all();
    }

    public function reference(): string
    {
        return 'AI-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /** Past its dates and still not done. */
    public function isLate(): bool
    {
        return ($this->status === self::PLANNED && $this->planned_from->isBefore(today()))
            || ($this->status === self::RUNNING && $this->planned_until->isBefore(today()));
    }

    /** @return HasMany<AuditCheck, $this> */
    public function checks(): HasMany
    {
        return $this->hasMany(AuditCheck::class, 'audit_id')->orderBy('position');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function leadAuditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_auditor_id');
    }

    public function auditee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditee_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_id');
    }
}
