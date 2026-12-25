<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ManagementReview extends Model implements QualityRecord
{
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'quality_management_reviews';

    public const STATUSES = ['planned', 'in_progress', 'completed'];

    protected $fillable = [
        'lab_id', 'reference', 'review_date', 'period_from', 'period_to', 'status', 'scope',
        'agenda', 'participant_ids', 'summary', 'decisions', 'risks_and_opportunities', 'improvements',
        'conducted_by_id', 'approved_by_id', 'approved_at',
    ];

    protected $hidden = ['minutes', 'input_notes'];

    protected $attributes = ['workflow_revision' => 0, 'issue' => 0];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'review_date' => 'date', 'period_from' => 'date', 'period_to' => 'date',
            'conducted_by_id' => 'integer', 'approved_by_id' => 'integer', 'submitted_by_id' => 'integer',
            'participant_ids' => 'array', 'input_notes' => 'array', 'minutes' => 'array',
            'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'issue' => 'integer', 'workflow_revision' => 'integer',
        ];
    }

    public function pendingApproval(): bool
    {
        return $this->submitted_at !== null && $this->status !== 'completed';
    }

    public function canReturn(User $actor): bool
    {
        return $this->pendingApproval() && ($actor->hasRole('admin')
            || in_array($actor->id, [$this->approved_by_id, $this->submitted_by_id], true));
    }

    public function editable(): bool
    {
        return $this->status !== 'completed' && ! $this->pendingApproval();
    }

    public function commitments(): HasMany
    {
        return $this->hasMany(ManagementReviewDecision::class, 'review_id')->orderBy('id');
    }

    public function conductedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conducted_by_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }
}
