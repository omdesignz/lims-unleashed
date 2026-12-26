<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use App\Support\ProficiencyPerformance;
use App\Support\ProficiencyScore;
use Database\Factories\ProficiencyTestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ProficiencyTest extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<ProficiencyTestFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const MENU_NAME = 'proficiency_tests';

    public const LOG = 'proficiency_round';

    public const REMINDER_DAYS = 14;

    /** @var array<string, string> Stages of a round, in order. */
    public const STAGES = [
        'planned' => 'Planeado',
        'in_progress' => 'Em curso',
        'completed' => 'Concluído',
        'reviewed' => 'Revisto',
        'closed' => 'Fechado',
    ];

    /** @var array<string, string> */
    public const OUTCOMES = [
        'pending' => 'Pendente',
        'satisfactory' => 'Satisfatório',
        'questionable' => 'Questionável',
        'unsatisfactory' => 'Insatisfatório',
    ];

    public const ACTION_NEEDED = 'Escreva o que foi feito sobre o resultado antes de fechar a ronda.';

    public const DEADLINE_SQL = 'COALESCE(submission_deadline_at, scheduled_at, date)';

    public static function rowKey(?string $code, ?string $name): string
    {
        return mb_strtolower(trim(filled($code) ? $code : (string) $name));
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'lab_id',
        'owner_id',
        'name',
        'date',
        'scheme_type',
        'role',
        'scoring_method',
        'provider_name',
        'organizer_name',
        'participants',
        'parameters',
        'round_reference',
        'status',
        'scheduled_at',
        'enrollment_deadline_at',
        'submission_deadline_at',
        'closed_at',
        'scope',
        'outcome',
        'z_score',
        'corrective_actions',
        'notes',
        'results',
        'participant_results',
        'assigned_values',
        'performance_summary',
    ];

    protected $table = 'proficiency_tests';

    protected $casts = [
        'date' => 'date',
        'scheduled_at' => 'datetime',
        'enrollment_deadline_at' => 'datetime',
        'submission_deadline_at' => 'datetime',
        'closed_at' => 'datetime',
        'participants' => 'array',
        'parameters' => 'array',
        'results' => 'array',
        'participant_results' => 'array',
        'assigned_values' => 'array',
        'performance_summary' => 'array',
        'z_score' => 'decimal:2',
        'owner_id' => 'integer',
        'sample_entry_id' => 'integer',
        'milestones' => 'array',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** The sample of the round, as the laboratory received it. */
    public function sampleEntry(): BelongsTo
    {
        return $this->belongsTo(VAPSampleEntry::class, 'sample_entry_id')->withTrashed();
    }

    public function findings(): HasMany
    {
        return $this->hasMany(ProficiencyFinding::class)->orderBy('id');
    }

    /** The version of the round together with its follow-up. */
    public function workRevision(): string
    {
        return hash('sha256', $this->revision().'|'.$this->findings->map(fn (ProficiencyFinding $finding): string => $finding->id.':'.$finding->revision())->implode('|'));
    }

    public function reference(): string
    {
        return 'EAP-'.$this->id;
    }

    public function deadlineDate(): ?Carbon
    {
        return $this->submission_deadline_at ?? $this->scheduled_at ?? $this->date;
    }

    public function isOrganizer(): bool
    {
        return $this->role === 'organizer';
    }

    public function participantCount(): int
    {
        return count($this->participants ?? []);
    }

    public function parameterCount(): int
    {
        return count($this->parameters ?? []);
    }

    public function resultCount(): int
    {
        return collect($this->participant_results ?? [])
            ->sum(fn (array $participant) => count($participant['results'] ?? []));
    }

    /**
     * @return array<string, int>
     */
    public function participantStatusCounts(): array
    {
        return collect($this->participants ?? [])
            ->map(fn (array $participant) => $participant['status'] ?? 'pending')
            ->countBy()
            ->union([
                'pending' => 0,
                'enrolled' => 0,
                'submitted' => 0,
                'reviewed' => 0,
                'requires_action' => 0,
            ])
            ->all();
    }

    public static function scoreOutcome(float $score, string $method = 'z'): string
    {
        return ProficiencyScore::outcome($score, $method);
    }

    /**
     * The row of this laboratory in the round: the one marked as its own or,
     * when it takes part and only one is listed, that one.
     *
     * @return array<string, mixed>|null
     */
    public function ownParticipant(): ?array
    {
        $participants = collect($this->participants ?? []);

        return $participants->firstWhere('own', true)
            ?? (! $this->isOrganizer() && $participants->count() === 1 ? $participants->first() : null);
    }

    /**
     * This laboratory's results in the round, with the parameter each belongs to.
     *
     * @return list<array{name: string, name_key: string, unit: ?string, value: ?float, assigned_value: ?float, assigned_uncertainty: ?float, score: ?float, outcome: string, reported: ?string, uncertainty: ?float}>
     */
    public function ownResults(): array
    {
        $own = $this->ownParticipant();
        if ($own === null) {
            return [];
        }

        $person = self::rowKey($own['code'] ?? null, $own['name'] ?? null);
        $parameters = collect($this->parameters ?? [])->keyBy(fn (array $row): string => self::rowKey($row['code'] ?? null, $row['name'] ?? null));
        $group = collect($this->participant_results ?? [])->first(fn (array $row): bool => self::rowKey($row['code'] ?? null, $row['name'] ?? null) === $person);

        return collect($group['results'] ?? [])->map(function (array $cell) use ($parameters): array {
            $parameter = $parameters->get(self::rowKey($cell['parameter_code'] ?? null, $cell['parameter'] ?? null), []);
            $name = ($parameter['name'] ?? null) ?: ($cell['parameter'] ?? null) ?: ($cell['parameter_code'] ?? '');

            return [
                'name' => (string) $name,
                'name_key' => ProficiencyPerformance::nameKey($name),
                'unit' => $cell['unit'] ?? $parameter['unit'] ?? null,
                'value' => ProficiencyScore::number($cell['value'] ?? null),
                'assigned_value' => ProficiencyScore::number($cell['assigned_value'] ?? null) ?? ProficiencyScore::number($parameter['assigned_value'] ?? null),
                'assigned_uncertainty' => ProficiencyScore::number($parameter['assigned_uncertainty'] ?? null),
                'score' => ProficiencyScore::number($cell['z_score'] ?? null),
                'outcome' => $cell['outcome'] ?? 'pending',
                'reported' => filled($cell['value'] ?? null) ? trim((string) $cell['value']) : null,
                'uncertainty' => ProficiencyScore::number($cell['uncertainty'] ?? null),
            ];
        })->all();
    }

    /** Works out the scores that were not given. */
    public function fillScores(): void
    {
        $parameters = collect($this->parameters ?? [])->keyBy(fn (array $row): string => self::rowKey($row['code'] ?? null, $row['name'] ?? null))->all();
        $this->participant_results = ProficiencyScore::fill($this->participant_results ?? [], $parameters, $this->scoring_method ?? 'z', self::rowKey(...));
    }

    /** @return array<string, mixed> */
    public function calculatePerformanceSummary(): array
    {
        $allResults = collect($this->participant_results ?? [])->pluck('results')->collapse();
        $zScores = $allResults->pluck('z_score')->filter(fn ($score) => is_numeric($score))->map(fn ($score) => (float) $score);
        $counts = $zScores->countBy(fn (float $score): string => self::scoreOutcome($score, $this->scoring_method ?? 'z'));

        return [
            'participants' => $this->participantCount(),
            'parameters' => $this->parameterCount(),
            'results' => $allResults->count(),
            'average_z_score' => $zScores->isEmpty() ? null : round($zScores->avg(), 2),
            'max_abs_z_score' => $zScores->isEmpty() ? null : round($zScores->map(fn (float $score) => abs($score))->max(), 2),
            'participant_statuses' => $this->participantStatusCounts(),
            'satisfactory' => $counts['satisfactory'] ?? 0,
            'questionable' => $counts['questionable'] ?? 0,
            'unsatisfactory' => $counts['unsatisfactory'] ?? 0,
        ];
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public function deadlineState(): string
    {
        if ($this->isClosed()) {
            return 'closed';
        }

        // The deadline is for handing the results in; after that the round waits for its report.
        if (in_array($this->status, ['completed', 'reviewed'], true)) {
            return 'sent';
        }

        $deadline = $this->deadlineDate();

        if (! $deadline) {
            return 'unscheduled';
        }

        if ($deadline->isBefore(today())) {
            return 'overdue';
        }

        if ($deadline->isBefore(today()->addDays(self::REMINDER_DAYS + 1))) {
            return 'due_soon';
        }

        return 'on_track';
    }
}
