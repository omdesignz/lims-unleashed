<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\ResponsibilityMatrixEntryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResponsibilityMatrixEntry extends Model implements QualityRecord
{
    /** @use HasFactory<ResponsibilityMatrixEntryFactory> */
    use HasFactory, KeepsQualityHistory;

    public const MANAGE = 'manage_responsibilities';

    public const READ = ['view_users', self::MANAGE];

    public const LOG = 'quality_responsibilities';

    protected $fillable = [
        'department_id',
        'lab_id',
        'process_area',
        'activity',
        'responsible_user_id',
        'accountable_user_id',
        'consulted_roles',
        'informed_roles',
        'evidence_requirement',
        'is_active',
        'effective_from',
        'effective_until',
        'clause',
        'deputy_user_id',
        'consulted_user_ids',
        'informed_user_ids',
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'is_active' => 'boolean',
            'effective_from' => 'date:Y-m-d',
            'effective_until' => 'date:Y-m-d',
            'responsible_user_id' => 'integer',
            'accountable_user_id' => 'integer',
            'deputy_user_id' => 'integer',
            'consulted_user_ids' => 'array',
            'informed_user_ids' => 'array',
        ];
    }

    public function scopeInForce(Builder $query): Builder
    {
        $day = today()->toDateString();

        return $query->where('is_active', true)
            ->where(fn (Builder $dates) => $dates->whereNull('effective_from')->orWhere('effective_from', '<=', $day))
            ->where(fn (Builder $dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>=', $day));
    }

    /** Scheduled, in force, expired or switched off, as of today. */
    public function state(): string
    {
        return match (true) {
            ! $this->is_active => 'inactive',
            $this->effective_from?->isAfter(today()) ?? false => 'scheduled',
            $this->effective_until?->isBefore(today()) ?? false => 'expired',
            default => 'live',
        };
    }

    /** @return list<int> Everyone the entry names, whatever the role. */
    public function peopleIds(): array
    {
        return array_values(array_unique(array_filter([
            $this->responsible_user_id, $this->accountable_user_id, $this->deputy_user_id,
            ...($this->consulted_user_ids ?? []), ...($this->informed_user_ids ?? []),
        ])));
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function accountableUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accountable_user_id');
    }

    public function deputyUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deputy_user_id');
    }
}
