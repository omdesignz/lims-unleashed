<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
        order by version.effective_at desc, version.revision_code desc limit 1)
        SQL;

    protected $casts = [
        'size' => 'integer',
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
            ->orWhere(fn (Builder $shared) => $shared->where('lab_access', true)->where(fn (Builder $ready) => $ready
                ->where('type', 'folder')->orWhereRaw(self::IN_FORCE.' is not null', [now()]))));
    }

    /** Documents whose revision in force this person has yet to confirm reading. */
    #[Scope]
    protected function unreadBy(Builder $query, User $user): void
    {
        $query->where('type', 'file')->where('requires_acknowledgement', true)->whereExists(fn ($version) => $version->from('v_file_versions as current')
            ->whereRaw('current.id = '.self::IN_FORCE, [now()])
            ->whereNot('current.created_by', $user->id)->whereRaw('current.approved_by is distinct from ?', [$user->id])
            ->whereNotExists(fn ($read) => $read->from('v_file_acknowledgements')->whereColumn('version_id', 'current.id')->where('user_id', $user->id)));
    }

    /** The revision that may be used today: the last one approved and already effective. */
    public function versionInForce(): ?VAPFileVersion
    {
        return $this->archived || $this->obsolete_at !== null ? null : $this->versions
            ->filter(fn (VAPFileVersion $version): bool => $version->approved_at !== null && $version->effective_at?->isPast() === true)
            ->sortBy([['effective_at', 'desc'], ['revision_code', 'desc']])->first();
    }

    /** An approved revision comes into force on its date without anyone having to say so again. */
    public function state(): string
    {
        return $this->status === 'approved' && $this->effective_at?->isPast() ? 'effective' : (string) $this->status;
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
            ->where('users.is_active', true)->distinct()->pluck('users.id')->map(intval(...));
        $named = $this->permissions->pluck('user_id')->push($this->created_by)->map(intval(...));

        return ($this->lab_access ? $members : $members->intersect($named))
            ->reject(fn (int $id): bool => in_array($id, [(int) $version->created_by, (int) $version->approved_by], true))->values()->all();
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
        return $this->canBeReadBy($user) || ($user !== null && $this->lab_access
            && ($this->type === 'folder' || $this->versionInForce() !== null)
            && DB::table('lab_user')->where('lab_id', $this->lab_id)->where('user_id', $user->id)->exists());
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
