<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class VAPFile extends Model
{
    use HasUuids;

    public const MENU_NAME = 'v_files';

    protected $table = 'v_files';

    protected $fillable = [
        'lab_id',
        'name',
        'type',
        'size',
        'modified_at',
        'parent_id',
        'mime_type',
        'content',
        'created_by',
        'archived',
        'archived_at',
        'document_number',
        'document_type',
        'category',
        'revision_code',
        'status',
        'confidentiality_level',
        'is_controlled',
        'requires_review',
        'requires_periodic_review',
        'retention_period_days',
        'effective_at',
        'review_due_at',
        'approved_at',
        'obsolete_at',
        'owner_id',
        'approved_by',
        'superseded_by',
        'change_reason',
        'meta',
        'lab_access',
        'requires_acknowledgement',
        'review_interval_months',
        'last_reviewed_at',
        'last_reviewed_by',
    ];

    /** The revision of a document that may be used today, as SQL for the row of v_files it sits in. */
    private const IN_FORCE = <<<'SQL'
        (select version.id from v_file_versions version
        where version.file_id = v_files.id and version.approved_at is not null and version.effective_at <= ?
            and v_files.obsolete_at is null and not v_files.archived
        order by version.effective_at desc, length(version.revision_code) desc, version.revision_code desc limit 1)
        SQL;

    protected $casts = [
        'size' => 'integer',
        'lab_id' => 'integer',
        'created_by' => 'integer',
        'control_revision' => 'integer',
        'requires_review' => 'boolean',
        'modified_at' => 'datetime',
        'archived' => 'boolean',
        'archived_at' => 'datetime',
        'is_controlled' => 'boolean',
        'requires_periodic_review' => 'boolean',
        'retention_period_days' => 'integer',
        'effective_at' => 'datetime',
        'review_due_at' => 'datetime',
        'approved_at' => 'datetime',
        'obsolete_at' => 'datetime',
        'meta' => 'array',
        'lab_access' => 'boolean',
        'requires_acknowledgement' => 'boolean',
        'review_interval_months' => 'integer',
        'last_reviewed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (VAPFile $file): void {
            if ($file->isDirty()) {
                $file->control_revision = $file->getOriginal('control_revision') + 1;
            }
        });
    }

    /** @param array<string,mixed> $properties */
    public function recordControl(string $event, string $description, array $properties = []): void
    {
        activity('document_control')->event($event)->withProperties([
            'file_id' => $this->id, 'file_name' => $this->name, 'document_number' => $this->document_number,
            'revision_code' => $this->revision_code, 'status' => $this->status, ...$properties,
        ])->log($description);
    }

    public function workingVersion(): VAPFileVersion
    {
        return $this->versions->firstWhere('revision_code', $this->revision_code) ?? abort(404);
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(VAPFile::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(VAPFile::class, 'parent_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(VAPFileVersion::class, 'file_id');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(VAPFilePermission::class, 'file_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(VAPFileShare::class, 'file_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(VAPFile::class, 'superseded_by');
    }

    public function lastReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_reviewed_by');
    }

    public function acknowledgements(): HasMany
    {
        return $this->hasMany(VAPFileAcknowledgement::class, 'file_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(WorkflowTask::class, 'file_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'file_tags', 'file_id', 'tag_id');
    }

    /** Files and folders a person of the laboratory finds in the library. */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->hasRole('admin')) {
            return;
        }

        $query->where(fn (Builder $visible) => $visible
            ->where('created_by', $user->id)
            ->orWhereHas('permissions', fn (Builder $permission) => $permission->where('user_id', $user->id))
            ->orWhere(fn (Builder $reviews) => $reviews->assignedReview($user))
            ->orWhere(fn (Builder $copies) => $copies->distributedTo($user))
            ->orWhere(fn (Builder $shared) => $shared->where('lab_access', true)->where(fn (Builder $ready) => $ready
                ->where('type', 'folder')->orWhereRaw(self::IN_FORCE.' is not null', [now()]))));
    }

    /** @return array<string,mixed> */
    public function issueMetadata(): array
    {
        return [
            ...$this->only(['name', 'document_number', 'document_type', 'category', 'confidentiality_level', 'owner_id',
                'requires_periodic_review', 'review_interval_months', 'retention_period_days', 'is_controlled']),
            'owner' => $this->owner?->name,
        ];
    }

    /**
     * Search, order and group by the same fields a reader may see.
     * Without a workspace reader, always use the issued catalogue.
     */
    #[Scope]
    protected function catalogue(Builder $query, ?User $reader = null): void
    {
        $rows = DB::table('v_files')->select('v_files.*')
            ->leftJoin('v_file_versions as publication', function (JoinClause $join) use ($reader): void {
                $join->whereRaw('publication.id = '.self::IN_FORCE, [now()]);
                if ($reader) {
                    $join->whereNotIn('v_files.id', self::query()->workspace($reader)->select('id'));
                }
            })
            ->leftJoin('users as responsible', 'responsible.id', '=', 'v_files.owner_id');

        foreach (['name', 'document_number', 'document_type', 'category', 'owner'] as $field) {
            $draft = $field === 'owner' ? 'responsible.name' : 'v_files.'.$field;
            $rows->selectRaw("case when publication.issue is null then {$draft} else publication.issue->>'{$field}' end as catalogue_{$field}");
        }

        $rows->selectRaw("coalesce((publication.issue->>'is_controlled')::boolean, v_files.is_controlled) as catalogue_is_controlled");
        $query->fromSub($rows, 'v_files');
    }

    #[Scope]
    protected function issued(Builder $query): void
    {
        $query->whereRaw(self::IN_FORCE.' is not null', [now()]);
    }

    #[Scope]
    protected function assignedReview(Builder $query, User $user): void
    {
        $query->where('status', 'in_review')->where('archived', false)->whereNull('obsolete_at')
            ->whereExists(fn ($tasks) => $tasks->from('workflow_tasks as wt')->join('v_file_versions as v', 'wt.version_id', '=', 'v.id')
                ->whereColumn('wt.file_id', 'v_files.id')->whereColumn('v.file_id', 'v_files.id')
                ->whereColumn('v.revision_code', 'v_files.revision_code')->whereColumn('wt.review_round', 'v.review_round')
                ->where('wt.type', 'review')->where('wt.assigned_to', $user->id)->whereNull('wt.cancelled_at')
                ->whereIn('wt.status', ['pending', 'in_progress']));
    }

    #[Scope]
    protected function awaitingApproval(Builder $query, User $user): void
    {
        $query->where('status', 'in_review')->where('archived', false)->whereNull('obsolete_at')
            ->whereHas('versions', fn (Builder $version) => $version
                ->whereColumn('revision_code', 'v_files.revision_code')->where('designated_approver_id', $user->id))
            ->whereDoesntHave('tasks', fn (Builder $task) => $task->where('type', 'review')->whereNull('cancelled_at')->whereIn('status', ['pending', 'in_progress']));
        if (! $user->hasRole('admin')) {
            $query->where(fn (Builder $access) => $access->where('created_by', $user->id)
                ->orWhereHas('permissions', fn (Builder $level) => $level->where('user_id', $user->id)->where('access_level', 'admin')));
        }
    }

    #[Scope]
    protected function distributedTo(Builder $query, User $user): void
    {
        $query->whereExists(fn ($copies) => $copies->from('v_file_distributions as copy')
            ->whereColumn('copy.file_id', 'v_files.id')->whereRaw('copy.version_id = '.self::IN_FORCE, [now()])
            ->where('copy.user_id', $user->id)->whereNull('copy.withdrawn_at'));
    }

    #[Scope]
    protected function unreadBy(Builder $query, User $user): void
    {
        $query->where('type', 'file')->whereExists(fn ($version) => $version->from('v_file_versions as current')
            ->whereRaw('current.id = '.self::IN_FORCE, [now()])
            ->where(fn ($reason) => $reason->where(fn ($all) => $all->where('v_files.requires_acknowledgement', true)
                ->whereNot('current.created_by', $user->id)->whereRaw('current.approved_by is distinct from ?', [$user->id])
                ->where(fn ($eligible) => $eligible->where('v_files.lab_access', true)->orWhere('v_files.created_by', $user->id)
                    ->orWhereExists(fn ($access) => $access->from('v_file_permissions')->whereColumn('file_id', 'v_files.id')->where('user_id', $user->id))))
                ->orWhereExists(fn ($copies) => $copies->from('v_file_distributions')->whereColumn('version_id', 'current.id')
                    ->where('user_id', $user->id)->whereNull('withdrawn_at')))
            ->whereNotExists(fn ($read) => $read->from('v_file_acknowledgements')->whereColumn('version_id', 'current.id')->where('user_id', $user->id)));
    }

    #[Scope]
    protected function workspace(Builder $query, User $user): void
    {
        if (! $user->hasRole('admin')) {
            $query->where(fn (Builder $allowed) => $allowed->where('created_by', $user->id)
                ->orWhereHas('permissions', fn (Builder $level) => $level->where('user_id', $user->id))
                ->orWhere(fn (Builder $assigned) => $assigned->assignedReview($user)));
        }
    }

    #[Scope]
    protected function pendingCopies(Builder $query): void
    {
        $query->whereExists(fn ($copies) => $copies->from('v_file_distributions as c')
            ->whereColumn('c.file_id', 'v_files.id')->whereRaw('c.version_id = '.self::IN_FORCE, [now()])
            ->whereNull('c.withdrawn_at')
            ->whereNotExists(fn ($read) => $read->from('v_file_acknowledgements as r')
                ->whereColumn('r.version_id', 'c.version_id')->whereColumn('r.user_id', 'c.user_id')));
    }

    #[Scope]
    protected function dueForReview(Builder $query, Carbon $before): void
    {
        $query->whereExists(fn ($versions) => $versions->from('v_file_versions as due')
            ->whereRaw('due.id = '.self::IN_FORCE, [now()])
            ->whereRaw("coalesce((due.issue->>'requires_periodic_review')::boolean, v_files.requires_periodic_review)")
            ->whereRaw('coalesce(due.review_due_at, v_files.review_due_at) < ?', [$before]));
    }

    #[Scope]
    protected function orderByReviewDeadline(Builder $query): void
    {
        $query->orderByRaw('coalesce((select due.review_due_at from v_file_versions as due where due.id = '.self::IN_FORCE.'), v_files.review_due_at)', [now()]);
    }

    public function allowsRevision(User $user, VAPFileVersion $version): bool
    {
        return $version->file_id === $this->id && ($this->canBeReadBy($user) || $version->is($this->versionInForce())
            || ($version->revision_code === $this->revision_code && $this->reviewing($user)));
    }

    public function reviewing(User $user): bool
    {
        if ($this->status !== 'in_review' || $this->archived || $this->obsolete_at) {
            return false;
        }
        if (array_key_exists('reviewing', $this->getAttributes())) {
            return (bool) $this->getAttribute('reviewing');
        }

        return self::query()->whereKey($this->id)->assignedReview($user)->exists();
    }

    /** The revision that may be used today: the last one approved and already effective. */
    public function versionInForce(): ?VAPFileVersion
    {
        return $this->archived || $this->obsolete_at !== null ? null : $this->versions
            ->filter(fn (VAPFileVersion $version): bool => $version->approved_at !== null && $version->effective_at?->lte(now()) === true)
            ->sortByDesc(fn (VAPFileVersion $version): array => [$version->effective_at, strlen((string) $version->revision_code), $version->revision_code])->first();
    }

    /** An approved revision comes into force on its date without anyone having to say so again. */
    public function state(): string
    {
        return $this->status === 'approved' && $this->effective_at?->lte(now()) ? 'effective' : (string) $this->status;
    }

    #[Scope]
    protected function preservingEvidence(Builder $query): void
    {
        $query->where(fn (Builder $protected) => $protected->where('status', 'in_review')
            ->orWhereExists(fn ($training) => $training->from('competence_documents')->whereColumn('file_id', 'v_files.id'))
            ->orWhereExists(fn ($links) => $links->from('v_file_quality_links')->whereColumn('file_id', 'v_files.id'))
            ->orWhereExists(fn ($copies) => $copies->from('v_file_distributions')->whereColumn('file_id', 'v_files.id'))
            ->orWhereHas('acknowledgements')
            ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->whereNotNull('version_id'))
            ->orWhere(fn (Builder $reviewed) => $reviewed->where('requires_review', true)
                ->whereHas('versions', fn (Builder $versions) => $versions->whereNotNull('approved_at'))));
    }

    /** The day until which the laboratory has to keep it, counted from when it stopped being used. */
    public function retainedUntil(): ?Carbon
    {
        return $this->retention_period_days === null ? null
            : ($this->obsolete_at ?? $this->archived_at ?? $this->modified_at)?->copy()->addDays($this->retention_period_days);
    }

    /** @return array<int, int> People who must confirm that they read the revision in force. */
    public function readers(VAPFileVersion $version): array
    {
        $members = DB::table('lab_user')->join('users', 'users.id', 'lab_user.user_id')->where('lab_id', $this->lab_id)
            ->where('users.is_active', true)->whereNotNull('users.email_verified_at')->distinct()->pluck('users.id')->map(intval(...));
        $named = $this->permissions->pluck('user_id')->push($this->created_by)->map(intval(...));

        $automatic = $this->requires_acknowledgement ? ($this->lab_access ? $members : $members->intersect($named)) : collect();
        $distributed = DB::table('v_file_distributions')->where('file_id', $this->id)
            ->where('version_id', $version->id)->whereNull('withdrawn_at')->pluck('user_id');

        return $automatic->reject(fn (int $id): bool => in_array($id, [(int) $version->created_by, (int) $version->approved_by], true))
            ->merge($members->intersect($distributed))->unique()->values()->all();
    }

    public function accessLevelFor(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        if ((method_exists($user, 'hasRole') && $user->hasRole('admin')) || $this->created_by === $user->id) {
            return 'admin';
        }

        return $this->relationLoaded('permissions')
            ? optional($this->permissions->firstWhere('user_id', $user->id))->access_level
            : $this->permissions()->where('user_id', $user->id)->value('access_level');
    }

    public function canBeReadBy(?User $user): bool
    {
        return ! is_null($this->accessLevelFor($user));
    }

    /** Anyone of the laboratory may consult the revision in force of a document opened to it. */
    public function canBeConsultedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->canBeReadBy($user)) {
            return true;
        }

        return DB::table('lab_user')->where('lab_id', $this->lab_id)->where('user_id', $user->id)->exists()
            && ($this->reviewing($user) || ($this->lab_access && ($this->type === 'folder' || $this->versionInForce()))
                || self::query()->whereKey($this->id)->distributedTo($user)->exists());
    }

    public function canBeWrittenBy(?User $user): bool
    {
        return in_array($this->accessLevelFor($user), ['write', 'admin'], true);
    }

    public function canBeApprovedBy(?User $user): bool
    {
        return $this->accessLevelFor($user) === 'admin';
    }
}
