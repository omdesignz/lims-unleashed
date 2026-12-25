<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use App\Services\UncertaintyBudgetWorkflow;
use App\Support\UncertaintyBudgetCalculation;
use Database\Factories\UncertaintyBudgetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The uncertainty of one measurand at one level (ISO/IEC 17025:2017, 7.6). What was approved
 * is kept in `approved_result`, so a budget under revision goes on answering for the results
 * issued with it until the next approval.
 */
class UncertaintyBudget extends Model implements QualityRecord
{
    /** @use HasFactory<UncertaintyBudgetFactory> */
    use HasFactory, KeepsQualityHistory {
        revision as private recordRevision;
    }

    public const MANAGE = UncertaintySource::MANAGE;

    public const READ = UncertaintySource::READ;

    public const LOG = 'quality_uncertainty_budgets';

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const RETURNED = 'returned';

    public const SCOPE = [
        'parameter_id', 'title', 'method', 'matrix', 'unit', 'level', 'range_min', 'range_max', 'expression',
        'target_uncertainty', 'fixed_factor', 'factor_reason',
    ];

    public const APPROVED = 'approved';

    public const EXPRESSIONS = ['absolute' => 'Na unidade do resultado', 'relative' => 'Em percentagem do resultado'];

    protected $fillable = [
        'lab_id',
        ...self::SCOPE,
        'status',
        'approved_by_id',
        'approved_at',
        'approved_result',
        'review_due_at',
        'notes',
        'created_by_id',
    ];

    protected $attributes = ['status' => self::DRAFT, 'expression' => 'absolute', 'approval_version' => 0, 'sources_version' => 0];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'parameter_id' => 'integer',
            'level' => 'float',
            'range_min' => 'float',
            'range_max' => 'float',
            'target_uncertainty' => 'float',
            'fixed_factor' => 'float',
            'sources_version' => 'integer',
            'approval_version' => 'integer',
            'submission' => 'array',
            'feedback' => 'array',
            'approval' => 'array',
            'withdrawal' => 'array',
            'approved_at' => 'datetime',
            'approved_result' => 'array',
            'approved_studies' => 'array',
            'review_due_at' => 'date:Y-m-d',
        ];
    }

    /** Existing method approvals retain the original revision until the first material change. */
    public function revision(): string
    {
        $raw = $this->getRawOriginal();
        $new = ['sources_version', 'approval_version', 'fixed_factor', 'factor_reason', 'submission', 'feedback', 'approval', 'withdrawal'];
        if (! array_filter(array_intersect_key($raw, array_flip($new)))) {
            return hash('sha256', json_encode(array_diff_key($raw, array_flip($new)), JSON_THROW_ON_ERROR));
        }

        return $this->recordRevision();
    }

    public function reference(): string
    {
        return 'OI-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    public function evaluate(): array
    {
        return UncertaintyBudgetCalculation::evaluate($this->only(['level', 'expression', 'target_uncertainty', 'fixed_factor', 'unit']), $this->sources->where('is_active', true)->map->only(UncertaintySource::FIGURES)->values()->all());
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(Parameter::class);
    }

    /** @return HasMany<UncertaintySource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(UncertaintySource::class, 'budget_id')->orderBy('id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    /** Every source write invalidates open review forms, including concurrent edits to a draft. */
    public function sourcesChanged(User $actor): void
    {
        $before = $this->getRawOriginal();
        $reopen = $this->status === self::APPROVED;
        if ($reopen) {
            $this->status = self::DRAFT;
        }
        $this->sources_version++;
        abort_unless($this->save(), 409);
        ISOActivityLog::recordQualityChange($this->refresh(), $actor, $reopen ? 'reopened' : 'sources',
            $reopen ? 'Reabriu o orçamento depois de uma alteração' : 'Actualizou as fontes do orçamento', $before);
    }

    /** @return 'due'|'soon'|'ok'|null */
    public function reviewState(): ?string
    {
        $due = $this->approval['due'] ?? $this->review_due_at?->toDateString();

        return match (true) {
            $due === null => null,
            $due < today()->toDateString() => 'due',
            $due <= today()->addDays(30)->toDateString() => 'soon',
            default => 'ok',
        };
    }

    /** @return array<string, mixed> The budget on a list: what it reached and which sources weigh in it. */
    public function card(): array
    {
        $workflow = app(UncertaintyBudgetWorkflow::class);
        $assessment = $workflow->assess($this);
        $result = $assessment['result'];
        $sources = $this->sources->keyBy('id');
        $release = $workflow->release($this);

        return [
            ...$this->only(['id', 'title', 'method', 'matrix', 'unit', 'level', 'expression', 'target_uncertainty', 'status', 'approved_result']),
            'reference' => $this->reference(),
            'parameter' => $this->parameter?->only(['id', 'name', 'code']),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by' => $this->approvedBy?->name,
            'review_due_at' => $this->review_due_at?->toDateString(),
            'review_state' => $this->reviewState(),
            'revision' => $this->revision(),
            'approval_version' => $this->approval_version,
            'submitted_by' => $this->submission['by'] ?? null,
            'method_review' => $release['method_review'],
            'control_review' => $release['control_review'],
            'release_issue' => $release['issue'],
            'released' => $release['issue'] === null,
            'released_until' => $release['due'],
            'released_scope' => $this->approved_result ? UncertaintyBudgetWorkflow::approvedScope($this) : null,
            'withdrawn' => (bool) $this->withdrawal,
            'method_issues' => $assessment['method_issues'],
            'control_issues' => $assessment['control_issues'],
            'problems' => $assessment['problems'],
            'undocumented' => $assessment['undocumented'],
            'result' => array_diff_key($result, ['components' => true]),
            'shares' => array_values(array_map(fn (array $component): array => [
                'id' => $component['id'], 'title' => $sources[$component['id']]?->title, 'type' => $sources[$component['id']]?->source_type, 'share' => $component['share'],
            ], array_filter($result['components'], fn (array $component): bool => $component['share'] !== null))),
        ];
    }
}
