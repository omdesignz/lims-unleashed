<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use App\Models\VAPLab;
use App\Models\WorkflowTask;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\RelatedNonConformities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The pages of the document library. What changes a document is in VAPFileController. */
final class DocumentLibraryController extends Controller
{
    private const PER_PAGE = 50;

    public const STATES = ['effective', 'draft', 'in_review', 'approved', 'review_due', 'unread', 'mine'];

    public function __construct(private readonly SampleLaboratoryAccess $laboratory, private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['folders', 'register', 'archived'])],
            'folder' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(self::STATES)],
            'type' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->user();
        $view = $filters['view'] ?? 'folders';
        $folders = $this->folders($user);
        $folder = $view === 'folders' ? $folders->firstWhere('id', $filters['folder'] ?? null) : null;
        // Searching or asking for a state looks through the whole library, not one folder.
        $everywhere = $view !== 'folders' || filled($filters['q'] ?? null) || isset($filters['state']) || isset($filters['type']);

        $documents = $this->files($user)
            ->with(['owner:id,name', 'permissions:id,file_id,user_id,access_level', 'versions' => fn ($versions) => $versions->select(['id', 'file_id', 'revision_code', 'mime_type', 'approved_at', 'approved_by', 'effective_at', 'created_by', 'created_at'])])
            ->when($view === 'archived', $this->outOfUse(...), fn (Builder $query) => $query->where('archived', false)->whereNull('obsolete_at'))
            ->when(! $everywhere, fn (Builder $query) => $folder
                ? $query->where('parent_id', $folder['id'])
                : $query->where(fn (Builder $root) => $root->whereNull('parent_id')->orWhereNotIn('parent_id', $folders->pluck('id'))))
            ->when(filled($filters['q'] ?? null), fn (Builder $query) => $this->search($query, $filters['q']))
            ->when($filters['state'] ?? null, fn (Builder $query, string $state) => $this->inState($query, $state, $user))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('document_type', $type))
            ->when($view === 'register', fn (Builder $query) => $query->orderByRaw('document_number is null')->orderBy('document_number'))
            ->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE)->withQueryString();
        $unread = $this->files($user)->whereKey($documents->modelKeys())->unreadBy($user)->pluck('id');

        return Inertia::render('VAPFileManager/Index', [
            'filters' => ['view' => $view, ...$filters],
            'folder' => $folder,
            'folders' => $folders,
            'documents' => $documents->through(fn (VAPFile $file): array => [...$this->row($file, $user), 'unread' => $unread->contains($file->id)]),
            'counts' => $this->counts($user),
            'types' => $this->files($user)->whereNotNull('document_type')->distinct()->orderBy('document_type')->pluck('document_type'),
            'categories' => $this->files($user)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function show(Request $request, VAPFile $file, RelatedNonConformities $related): Response
    {
        $user = $request->user();
        $this->authorizeConsult($request, $file);
        abort_if($file->type === 'folder', 404);
        $file->load(['versions.creator:id,name', 'versions.approver:id,name', 'permissions.user:id,name,is_active', 'owner:id,name', 'creator:id,name', 'lastReviewer:id,name', 'tags:id,name', 'supersededBy:id,name,document_number']);
        $full = $file->canBeReadBy($user);
        $write = $file->canBeWrittenBy($user);
        $inForce = $file->versionInForce();
        $folders = $this->folders($user);

        return Inertia::render('VAPFileManager/Show', [
            'document' => [
                ...$this->row($file, $user),
                ...$file->only(['confidentiality_level', 'is_controlled', 'requires_periodic_review', 'review_interval_months', 'retention_period_days', 'lab_access', 'requires_acknowledgement', 'owner_id', 'parent_id']),
                'creator' => $file->creator?->name,
                'change_reason' => $file->change_reason,
                'retained_until' => $file->retainedUntil()?->toDateString(),
                'last_reviewed_at' => $file->last_reviewed_at?->toDateString(),
                'last_reviewer' => $file->lastReviewer?->name,
                'obsolete_at' => $file->obsolete_at?->toDateString(),
                'superseded_by' => $file->supersededBy?->canBeConsultedBy($user) ? $file->supersededBy->only(['id', 'name', 'document_number']) : null,
                'tags' => $file->tags->pluck('name'),
            ],
            'trail' => $this->trail($folders, $file->parent_id),
            'versions' => ($full ? $file->versions->sortByDesc(fn (VAPFileVersion $version): array => [$version->created_at, $version->revision_code]) : collect([$inForce]))
                ->map(fn (VAPFileVersion $version): array => [
                    ...$version->only(['id', 'revision_code', 'change_reason', 'size', 'mime_type', 'checksum']),
                    'preview' => $version->preview(),
                    'created_at' => $version->created_at, 'creator' => $version->creator?->name,
                    'approved_at' => $version->approved_at, 'approver' => $version->approver?->name,
                    'effective_at' => $version->effective_at?->toDateString(),
                    'in_force' => $version->is($inForce), 'working' => $version->revision_code === $file->revision_code,
                ])->values(),
            'reading' => $this->reading($file, $inForce, $user, $write),
            'can' => ['read' => $full, 'write' => $write, 'approve' => $file->canBeApprovedBy($user)],
            ...($full ? [
                'tasks' => $file->tasks()->with(['assignee:id,name', 'comments' => fn ($comments) => $comments->oldest()->with('creator:id,name')])->latest()->limit(20)->get()
                    ->map(fn (WorkflowTask $task): array => [
                        ...$task->only(['id', 'status']), 'due_date' => $task->due_date?->toDateString(), 'created_at' => $task->created_at, 'completed_at' => $task->completed_at,
                        'assignee' => $task->assignee?->name, 'mine' => (int) $task->assigned_to === $user->id,
                        'comments' => $task->comments->map(fn ($comment): array => ['id' => $comment->id, 'comment' => $comment->comment, 'by' => $comment->creator?->name, 'at' => $comment->created_at]),
                    ]),
                'access' => $file->permissions->filter(fn ($permission): bool => $permission->user !== null)->sortBy('user.name')->unique('user_id')
                    ->map(fn ($permission): array => ['id' => $permission->user_id, 'name' => $permission->user->name, 'level' => (int) $permission->user_id === (int) $file->created_by ? 'admin' : $permission->access_level, 'owner' => (int) $permission->user_id === (int) $file->created_by])->values(),
                'history' => $this->history($file),
                'nonConformities' => $related->mentioning((int) $file->lab_id, $file->document_number),
            ] : []),
            ...($write ? [
                'people' => $this->ownership->eligibleUsers((int) $file->lab_id)->orderBy('name')->get(['id', 'name']),
                'folders' => $folders,
                'types' => $this->files($user)->whereNotNull('document_type')->distinct()->orderBy('document_type')->pluck('document_type'),
                'categories' => $this->files($user)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
                'others' => $this->files($user)->where('archived', false)->whereKeyNot($file->id)->whereNull('obsolete_at')->orderBy('name')->limit(500)->get(['id', 'name', 'document_number'])
                    ->map(fn (VAPFile $other): array => ['id' => $other->id, 'name' => $other->name, 'code' => $other->document_number]),
            ] : []),
        ]);
    }

    /** One revision shown in the browser. Only kinds that cannot run anything are shown in place. */
    public function content(Request $request, VAPFile $file, ?string $version = null): StreamedResponse
    {
        $this->authorizeConsult($request, $file);
        $inForce = $file->versionInForce();
        $revision = $version === null ? ($inForce ?? $file->versions()->latest()->firstOrFail()) : $file->versions()->findOrFail($version);
        abort_unless($file->canBeReadBy($request->user()) || $revision->is($inForce), 403);
        $preview = $revision->preview();
        abort_unless($preview !== null, 415);
        abort_unless($revision->content && Storage::exists($revision->content), 404);

        return Storage::response($revision->content, $file->name, [
            'Content-Type' => $preview === 'text' ? 'text/plain; charset=utf-8' : $revision->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; object-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The master list: which revision of each controlled document may be used. */
    public function exportPdf(Request $request, GeneralSettings $settings): HttpResponse
    {
        $user = $request->user();
        $documents = $this->files($user)->where('archived', false)->where('is_controlled', true)->whereNull('obsolete_at')
            ->with(['versions.approver:id,name', 'owner:id,name'])->orderByRaw('document_number is null')->orderBy('document_number')->orderBy('name')->get()
            ->map(fn (VAPFile $file): array => ['file' => $file, 'version' => $file->versionInForce()])
            ->filter(fn (array $line): bool => $line['version'] !== null);

        $pdf = PDF::loadView('PDFs.document-master-list', [
            'lines' => $documents->groupBy(fn (array $line): string => $line['file']->document_type ?: 'Outros documentos')->sortKeys(),
            'lab' => VAPLab::query()->find($this->laboratory->activeLabId()),
            'settings' => $settings,
            'issued_by' => $user->name,
        ], [], ['format' => 'A4-L']);

        return PdfResponse::download($pdf, 'lista-mestra-'.today()->toDateString().'.pdf');
    }

    /** @return Builder<VAPFile> */
    private function files(User $user, string $type = 'file'): Builder
    {
        return VAPFile::query()->where('lab_id', $this->laboratory->activeLabId())->where('type', $type)->visibleTo($user);
    }

    /** @param Builder<VAPFile> $query */
    private function search(Builder $query, string $term): void
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $query->where(fn (Builder $found) => $found->whereLike('name', $like)->orWhereLike('document_number', $like)
            ->orWhereLike('category', $like)->orWhereLike('document_type', $like)
            ->orWhereHas('owner', fn (Builder $owner) => $owner->whereLike('name', $like))
            ->orWhereHas('tags', fn (Builder $tag) => $tag->whereLike('name', $like)));
    }

    /** @param Builder<VAPFile> $query */
    private function inState(Builder $query, string $state, User $user): void
    {
        match ($state) {
            'effective' => $query->where(fn (Builder $now) => $now->where('status', 'effective')->orWhere(fn (Builder $due) => $due->where('status', 'approved')->where('effective_at', '<=', now()))),
            'approved' => $query->where('status', 'approved')->where('effective_at', '>', now()),
            'review_due' => $query->whereNull('obsolete_at')->where('requires_periodic_review', true)->where('review_due_at', '<', today()->addDays(31)),
            'unread' => $query->unreadBy($user),
            'mine' => $query->whereHas('tasks', fn (Builder $task) => $task->where('assigned_to', $user->id)->whereIn('status', ['pending', 'in_progress'])),
            default => $query->where('status', $state),
        };
    }

    /** Kept for the record, never offered for use. @param Builder<VAPFile> $query */
    private function outOfUse(Builder $query): void
    {
        $query->where(fn (Builder $kept) => $kept->where('archived', true)->orWhereNotNull('obsolete_at'));
    }

    /** @return array<string, int> */
    private function counts(User $user): array
    {
        return collect([...self::STATES, 'archived'])->mapWithKeys(fn (string $state): array => [
            $state => $this->files($user)->when($state === 'archived', $this->outOfUse(...), fn (Builder $query) => $this->inState($query->where('archived', false), $state, $user))->count(),
        ])->all();
    }

    /** @return Collection<int, array<string, mixed>> Folders in use, each under the nearest folder this person can open. */
    private function folders(User $user): Collection
    {
        $folders = $this->files($user, 'folder')->where('archived', false)->with('permissions')->orderBy('name')->get();
        $inside = $this->files($user)->where('archived', false)->whereIn('parent_id', $folders->modelKeys())->groupBy('parent_id')->selectRaw('parent_id, count(*) as total')->pluck('total', 'parent_id');

        return $folders->map(fn (VAPFile $folder): array => [
            ...$folder->only(['id', 'name', 'lab_access']),
            'parent_id' => $folders->contains('id', $folder->parent_id) ? $folder->parent_id : null,
            'documents' => (int) ($inside[$folder->id] ?? 0),
            'level' => $folder->accessLevelFor($user) ?? 'consult',
        ])->values()->toBase();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $folders
     * @return list<array{id: string, name: string}>
     */
    private function trail(Collection $folders, ?string $id): array
    {
        for ($trail = [], $folder = $folders->firstWhere('id', $id); $folder && count($trail) < 50; $folder = $folders->firstWhere('id', $folder['parent_id'])) {
            array_unshift($trail, ['id' => $folder['id'], 'name' => $folder['name']]);
        }

        return $trail;
    }

    /** @return array<string, mixed> */
    private function row(VAPFile $file, User $user): array
    {
        $inForce = $file->versionInForce();
        $full = $file->canBeReadBy($user);

        return [
            ...$file->only(['id', 'name', 'parent_id', 'document_number', 'document_type', 'category', 'confidentiality_level', 'lab_access', 'archived']),
            // Someone who only consults is not told about a revision still being written.
            'state' => $full || $file->archived ? $file->state() : 'effective',
            'revision' => $full ? $file->revision_code : $inForce?->revision_code,
            'in_force' => $inForce ? ['id' => $inForce->id, 'revision_code' => $inForce->revision_code, 'effective_at' => $inForce->effective_at?->toDateString()] : null,
            'effective_at' => $file->effective_at?->toDateString(),
            'review_due_at' => $file->requires_periodic_review && $file->obsolete_at === null ? $file->review_due_at?->toDateString() : null,
            'modified_at' => $file->modified_at,
            'size' => $file->size,
            'owner' => $file->owner?->name,
            'level' => $file->accessLevelFor($user) ?? 'consult',
        ];
    }

    /** @return array<string, mixed>|null */
    private function reading(VAPFile $file, ?VAPFileVersion $version, User $user, bool $names): ?array
    {
        if (! $file->requires_acknowledgement || $version === null) {
            return null;
        }
        $readers = $file->readers($version);
        $read = $file->acknowledgements()->where('version_id', $version->id)->with('user:id,name')->oldest()->get();
        $people = User::query()->whereKey($readers)->orderBy('name')->pluck('name', 'id');

        return [
            'version_id' => $version->id,
            'expected' => count($readers),
            'confirmed' => $read->whereIn('user_id', $readers)->count(),
            'mine' => $read->firstWhere('user_id', $user->id)?->created_at,
            'asked' => in_array($user->id, $readers, true),
            'people' => $names ? $people->map(fn (string $name, int $id): array => ['name' => $name, 'at' => $read->firstWhere('user_id', $id)?->created_at])->values() : null,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function history(VAPFile $file): Collection
    {
        return Activity::query()->where('log_name', 'document_control')->where('properties->file_id', $file->id)
            ->whereNotIn('event', ['downloaded', 'acknowledged'])->with('causer:id,name')->latest('id')->limit(30)->get()
            ->map(fn (Activity $event): array => [
                'id' => $event->id, 'description' => rtrim((string) $event->description, '.'), 'by' => $event->causer?->name, 'at' => $event->created_at,
                'reason' => $event->getProperty('change_reason'), 'revision' => $event->getProperty('revision_code'),
            ])->toBase();
    }

    private function authorizeConsult(Request $request, VAPFile $file): void
    {
        abort_unless((int) $file->lab_id === $this->laboratory->activeLabId(), 404);
        abort_unless($file->canBeConsultedBy($request->user()), 403);
    }
}
