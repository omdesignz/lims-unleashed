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

    public const APPROVED = 'approved';

    public const KINDS = ['verification' => 'Verificação', 'validation' => 'Validação'];

    protected $fillable = [
        'lab_id', 'parameter_id', 'title', 'kind', 'method', 'matrix', 'unit', 'range_min', 'range_max', 'requirements', 'responsible_id',
        'status', 'conclusion', 'approved_by_id', 'approved_at', 'review_due_at', 'created_by_id',
    ];

    protected $attributes = ['kind' => 'verification', 'status' => self::DRAFT];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'parameter_id' => 'integer', 'responsible_id' => 'integer', 'range_min' => 'float', 'range_max' => 'float',
            'approved_at' => 'datetime', 'review_due_at' => 'date:Y-m-d',
        ];
    }

    public function reference(): string
    {
        return 'VM-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /** The evidence behind an approval changed: it has to be approved again. */
    public function reopen(User $actor): void
    {
        if ($this->status !== self::APPROVED) {
            return;
        }
        $before = $this->getRawOriginal();
        $this->update(['status' => self::DRAFT, 'approved_at' => null, 'approved_by_id' => null]);
        ISOActivityLog::recordQualityChange($this->refresh(), $actor, 'reopened', 'Reabriu a validação depois de uma alteração', $before);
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
