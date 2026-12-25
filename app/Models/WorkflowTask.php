<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowTask extends Model
{
    use HasUuids;

    public const MENU_NAME = 'workflow_tasks';

    protected $table = 'workflow_tasks';

    protected $fillable = [
        'file_id',
        'version_id',
        'review_round',
        'cancelled_at',
        'cancellation_reason',
        'type',
        'assigned_to',
        'status',
        'due_date',
        'completed_at',
    ];

    protected $casts = [
        'cancelled_at' => 'datetime',
        'review_round' => 'integer',
        'assigned_to' => 'integer',
        'due_date' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function version(): BelongsTo
    {
        return $this->belongsTo(VAPFileVersion::class, 'version_id');
    }

    public function isOpen(): bool
    {
        return $this->cancelled_at === null && in_array($this->status, ['pending', 'in_progress'], true);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(VAPFile::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(WorkflowTaskComment::class, 'task_id');
    }
}
