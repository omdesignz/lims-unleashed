<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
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
    use HasFactory, KeepsQualityHistory;

    public const MANAGE = UncertaintySource::MANAGE;

    public const READ = UncertaintySource::READ;

    public const LOG = 'quality_uncertainty_budgets';

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const EXPRESSIONS = ['absolute' => 'Na unidade do resultado', 'relative' => 'Em percentagem do resultado'];

    protected $fillable = [
        'lab_id',
        'parameter_id',
        'title',
        'method',
        'matrix',
        'unit',
        'level',
        'range_min',
        'range_max',
        'expression',
        'target_uncertainty',
        'status',
        'approved_by_id',
        'approved_at',
        'approved_result',
        'review_due_at',
        'notes',
        'created_by_id',
    ];

    protected $attributes = ['status' => self::DRAFT, 'expression' => 'absolute'];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'parameter_id' => 'integer',
            'level' => 'float',
            'range_min' => 'float',
            'range_max' => 'float',
            'target_uncertainty' => 'float',
            'approved_at' => 'datetime',
            'approved_result' => 'array',
            'review_due_at' => 'date:Y-m-d',
        ];
    }

    public function reference(): string
    {
        return 'OI-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    public function evaluate(): array
    {
        return UncertaintyBudgetCalculation::evaluate($this->only(['level', 'expression', 'target_uncertainty']), $this->sources->where('is_active', true)->map->only(UncertaintySource::FIGURES)->values()->all());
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

    /** A figure behind an approval changed: it has to be approved again. */
    public function reopen(User $actor): void
    {
        if ($this->status !== self::APPROVED) {
            return;
        }
        $before = $this->getRawOriginal();
        $this->update(['status' => self::DRAFT]);
        ISOActivityLog::recordQualityChange($this->refresh(), $actor, 'reopened', 'Reabriu o orçamento depois de uma alteração', $before);
    }

    /** @return 'due'|'soon'|'ok'|null */
    public function reviewState(): ?string
    {
        return match (true) {
            $this->review_due_at === null => null,
            $this->review_due_at->isBefore(today()) => 'due',
            $this->review_due_at->lte(today()->addDays(30)) => 'soon',
            default => 'ok',
        };
    }

    /** @return array<string, mixed> The budget on a list: what it reached and which sources weigh in it. */
    public function card(): array
    {
        $result = $this->evaluate();
        $sources = $this->sources->keyBy('id');

        return [
            ...$this->only(['id', 'title', 'method', 'matrix', 'unit', 'level', 'expression', 'target_uncertainty', 'status', 'approved_result']),
            'reference' => $this->reference(),
            'parameter' => $this->parameter?->only(['id', 'name', 'code']),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by' => $this->approvedBy?->name,
            'review_due_at' => $this->review_due_at?->toDateString(),
            'review_state' => $this->reviewState(),
            'result' => array_diff_key($result, ['components' => true]),
            'shares' => array_values(array_map(fn (array $component): array => [
                'id' => $component['id'], 'title' => $sources[$component['id']]?->title, 'type' => $sources[$component['id']]?->source_type, 'share' => $component['share'],
            ], array_filter($result['components'], fn (array $component): bool => $component['share'] !== null))),
        ];
    }
}
