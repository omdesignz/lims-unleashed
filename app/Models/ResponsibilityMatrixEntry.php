<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResponsibilityMatrixEntry extends Model
{
    use KeepsQualityHistory;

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
    ];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer',
            'is_active' => 'boolean',
            'effective_from' => 'date:Y-m-d',
            'effective_until' => 'date:Y-m-d',
        ];
    }

    public function scopeInForce(Builder $query): Builder
    {
        $day = today()->toDateString();

        return $query->where('is_active', true)
            ->where(fn (Builder $dates) => $dates->whereNull('effective_from')->orWhere('effective_from', '<=', $day))
            ->where(fn (Builder $dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>=', $day));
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
}
