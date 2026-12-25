<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\MethodValidationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The proof that a method does what it is used for here (ISO/IEC 17025:2017, 7.2). */
class MethodValidation extends Model implements QualityRecord
{
    /** @use HasFactory<MethodValidationFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'method_validations';

    public const MANAGE = 'manage_method_validations';

    public const READ = ['view_parameters', self::MANAGE];

    public const DRAFT = 'draft';

    public const RUNNING = 'running';

    public const SUBMITTED = 'submitted';

    public const RETURNED = 'returned';

    public const SCOPE = [
        'title', 'kind', 'method', 'matrix', 'unit', 'parameter_id', 'responsible_id', 'requirements',
        'range_min', 'range_max', 'plan_due_at', 'uncertainty_max', 'uncertainty_expression',
    ];

    public const STARTERS = [
        'verification' => ['repeatability', 'trueness', 'detection_limit'],
        'validation' => ['selectivity', 'linearity', 'detection_limit', 'repeatability', 'intermediate_precision', 'trueness', 'robustness'],
    ];

    public const APPROVED = 'approved';

    public const KINDS = ['verification' => 'Verificação', 'validation' => 'Validação'];

    protected $fillable = [
        'lab_id', ...self::SCOPE, 'status', 'conclusion', 'approved_by_id', 'approved_at', 'review_due_at', 'created_by_id',
    ];

    protected $attributes = ['kind' => 'verification', 'status' => self::DRAFT, 'plan_version' => 0, 'study_version' => 0];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'parameter_id' => 'integer', 'responsible_id' => 'integer', 'range_min' => 'float', 'range_max' => 'float',
            'plan_due_at' => 'date:Y-m-d', 'plan_version' => 'integer', 'study_version' => 'integer',
            'plan' => 'array', 'submission' => 'array', 'approval' => 'array', 'budget_snapshot' => 'array',
            'budget_id' => 'integer', 'uncertainty_max' => 'float',
            'approved_at' => 'datetime', 'review_due_at' => 'date:Y-m-d',
        ];
    }

    public function reference(): string
    {
        return 'VM-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function takingResults(): bool
    {
        return in_array($this->status, [self::RUNNING, self::RETURNED], true);
    }

    public function approvedBySubmitter(): bool
    {
        $decision = $this->approval;

        return $this->status === self::APPROVED && isset($decision['id']) && $decision['id'] === ($decision['submission']['id'] ?? null);
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(UncertaintyBudget::class, 'budget_id');
    }

    /** @return HasMany<MethodValidationStudy, $this> */
    public function studies(): HasMany
    {
        return $this->hasMany(MethodValidationStudy::class, 'validation_id')->orderBy('id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(Parameter::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }
}
