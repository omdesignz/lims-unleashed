<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use App\Models\VAPLab;
use App\Models\WorkflowTask;
use App\Services\CompetenceDocuments;
use App\Services\DocumentDistribution;
use App\Services\DocumentQualityLinks;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\RelatedNonConformities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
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

    public const STATES = ['effective', 'draft', 'in_review', 'approved', 'review_due', 'unread', 'mine', 'approval', 'distribution'];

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

        $documents = $this->files($user)->catalogue($user)
            ->with(['owner:id,name', 'permissions:id,file_id,user_id,access_level', 'versions' => fn ($versions) => $versions->select(['id', 'file_id', 'revision_code', 'mime_type', 'approved_at', 'approved_by', 'effective_at', 'created_by', 'created_at', 'size', 'review_due_at', 'issue'])])
            ->when($view === 'archived', $this->outOfUse(...), fn (Builder $query) => $query->where('archived', false)->whereNull('obsolete_at'))
            ->when(! $everywhere, fn (Builder $query) => $folder
                ? $query->where('parent_id', $folder['id'])
                : $query->where(fn (Builder $root) => $root->whereNull('parent_id')->orWhereNotIn('parent_id', $folders->pluck('id'))))
            ->when(filled($filters['q'] ?? null), fn (Builder $query) => $this->search($query, $filters['q']))
            ->when($filters['state'] ?? null, fn (Builder $query, string $state) => $this->inState($query, $state, $user))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('catalogue_document_type', $type))
            ->when($view === 'register', fn (Builder $query) => $query->orderByRaw('catalogue_document_number is null')->orderBy('catalogue_document_number'))
            ->orderBy('catalogue_name')->orderBy('id')->paginate(self::PER_PAGE)->withQueryString();
        $reviewing = $this->files($user)->whereKey($documents->modelKeys())->assignedReview($user)->pluck('id');
        $protected = $view === 'archived' ? $this->files($user)->whereKey($documents->modelKeys())->preservingEvidence()->pluck('id') : collect();
        $documents->each(fn (VAPFile $file) => $file->setAttribute('reviewing', $reviewing->contains($file->id))
            ->setAttribute('preserve_evidence', $protected->contains($file->id)));
        $unread = $this->files($user)->whereKey($documents->modelKeys())->unreadBy($user)->pluck('id');

        return Inertia::render('VAPFileManager/Index', [
            'labId' => $this->laboratory->activeLabId(),
            'readOnly' => $request->session()->has('impersonate'),
            'filters' => ['view' => $view, ...$filters],
            'folder' => $folder,
            'folders' => $folders,
            'documents' => $documents->through(fn (VAPFile $file): array => [...$this->row($file, $user), 'unread' => $unread->contains($file->id)]),
            'counts' => $this->counts($user),
            'types' => $this->classification($user, 'document_type'),
            'categories' => $this->classification($user, 'category'),
        ]);
    }

    public function show(Request $request, VAPFile $file, RelatedNonConformities $related, DocumentDistribution $distribution): Response
    {
        $user = $request->user();
        $this->authorizeConsult($request, $file);
        abort_if($file->type === 'folder', 404);
        $file->load(['versions.creator:id,name', 'versions.approver:id,name', 'versions.designatedApprover:id,name',
            'permissions.user:id,name,is_active', 'owner:id,name', 'creator:id,name', 'lastReviewer:id,name', 'tags:id,name',
            'supersededBy' => fn ($replacement) => $replacement->catalogue($user)->where('lab_id', $file->lab_id)->visibleTo($user)]);
        $full = $file->canBeReadBy($user);
        $reviewing = $file->reviewing($user);
        $write = ! $request->session()->has('impersonate') && $file->canBeWrittenBy($user);
        $manage = $write && $file->canBeApprovedBy($user);
        $inForce = $file->versionInForce();
        $working = $file->workingVersion();
        $selected = $request->query('version');
        if ($selected !== null) {
            abort_unless(is_string($selected), 404);
            $requested = $file->versions->firstWhere('id', $selected) ?? abort(404);
            abort_unless($file->allowsRevision($user, $requested), 403);
        }
        $folders = $this->folders($user);
        $people = fn (): Collection => once(fn (): Collection => $this->ownership->eligibleUsers($file->lab_id)->with('roles')->orderBy('name')->get(['id', 'name']));

        return Inertia::render('VAPFileManager/Show', [
            'document' => [
                ...$this->row($file, $user),
                ...$file->only(['is_controlled', 'requires_periodic_review', 'review_interval_months', 'retention_period_days', 'lab_access', 'requires_acknowledgement', 'parent_id']),
                ...(! $full && ! $reviewing && $inForce ? Arr::only($inForce->issue ?? [], ['is_controlled', 'requires_periodic_review', 'review_interval_months', 'retention_period_days']) : []),
                'creator' => $file->creator?->name,
                'change_reason' => $full || $reviewing ? $file->change_reason : $inForce?->change_reason,
                'retained_until' => $full ? $file->retainedUntil()?->toDateString() : null,
                'last_reviewed_at' => $inForce?->last_reviewed_at?->toDateString(),
                'last_reviewer' => $inForce?->last_reviewed_by ? User::query()->whereKey($inForce->last_reviewed_by)->value('name') : null,
                'obsolete_at' => $file->obsolete_at?->toDateString(),
                'superseded_by' => $file->supersededBy ? [
                    'id' => $file->supersededBy->id, 'name' => $file->supersededBy->catalogue_name, 'document_number' => $file->supersededBy->catalogue_document_number,
                ] : null,
                'tags' => $file->tags->pluck('name'),
                ...($full || $reviewing ? [
                    'lab_id' => $file->lab_id, 'owner_id' => $file->owner_id, 'created_by' => $file->created_by,
                    'operator_id' => $user->id, 'control_revision' => $file->control_revision, 'version_id' => $working->id,
                    'author_id' => $working->created_by, 'requires_review' => $file->requires_review,
                    'review_round' => $working->review_round, 'approver_id' => $working->designated_approver_id,
                    'designated_approver' => $working->designatedApprover?->name,
                    'can_decide' => $manage && (! $working->designated_approver_id || $working->designated_approver_id === $user->id),
                ] : []),
            ],
            'trail' => $this->trail($folders, $file->parent_id),
            'versions' => ($full ? $file->versions->sortByDesc(fn (VAPFileVersion $version): array => [$version->created_at, strlen((string) $version->revision_code), $version->revision_code])
                : collect([$reviewing ? $working : null, $inForce])->filter()->unique('id'))
                ->map(fn (VAPFileVersion $version): array => [
                    ...$version->only(['id', 'revision_code', 'change_reason', 'size', 'mime_type', 'checksum']),
                    'preview' => $version->preview(),
                    'created_at' => $version->created_at, 'creator' => $version->creator?->name,
                    'approved_at' => $version->approved_at, 'approver' => $version->approver?->name,
                    'effective_at' => $version->effective_at?->toDateString(),
                    'in_force' => $version->is($inForce), 'working' => $full || $reviewing ? $version->is($working) : true,
                    'approval_reason' => $full ? $version->approval_reason : null,
                    'name' => $version->issue['name'] ?? $file->name,
                ])->values(),
            'selectedVersion' => $selected,
            'today' => today()->toDateString(),
            'competence' => fn () => app(CompetenceDocuments::class)->panel($file, $user),
            'qualityDocuments' => fn () => $full || $inForce ? app(DocumentQualityLinks::class)->forFile($user, $file) : null,
            'reading' => fn () => $distribution->reading($file, $inForce, $user, $write),
            'can' => ['read' => $full || $reviewing, 'write' => $write, 'approve' => $manage],
            'readOnly' => $request->session()->has('impersonate'),
            ...($full || $reviewing ? [
                'tasks' => fn () => $this->opinions($file, $user, $full),
            ] : []),
            ...($full ? [
                'access' => $file->permissions->filter(fn ($permission): bool => $permission->user !== null)->sortBy('user.name')->unique('user_id')
                    ->map(fn ($permission): array => ['id' => $permission->user_id, 'name' => $permission->user->name, 'level' => (int) $permission->user_id === (int) $file->created_by ? 'admin' : $permission->access_level, 'owner' => (int) $permission->user_id === (int) $file->created_by])->values(),
                'history' => fn () => $this->history($file),
                'nonConformities' => fn () => $user->can('view_occurrences') ? $related->mentioning($file->lab_id, $file->document_number) : [],
            ] : []),
            ...($write ? [
                'people' => fn () => $people()->map(fn (User $person): array => [...$person->only(['id', 'name']), 'approver' => $file->canBeApprovedBy($person)]),
                'distributions' => fn () => $distribution->register($file),
                'folders' => $folders,
                'types' => fn () => $this->classification($user, 'document_type'),
                'categories' => fn () => $this->classification($user, 'category'),
                'others' => fn () => $this->files($user)->issued()->catalogue()->whereKeyNot($file->id)->orderBy('catalogue_name')->limit(500)->get(['id', 'catalogue_name', 'catalogue_document_number'])
                    ->map(fn (VAPFile $other): array => ['id' => $other->id, 'name' => $other->catalogue_name, 'code' => $other->catalogue_document_number]),
            ] : []),
        ]);
    }

    /** @return Collection<int,array<string,mixed>> */
    private function opinions(VAPFile $file, User $user, bool $full): Collection
    {
        $current = $file->workingVersion();

        return $file->tasks()->whereIn('type', ['review', 'approve'])
            ->with(['assignee:id,name', 'comments' => fn ($comments) => $comments->oldest()->with('creator:id,name')])
            ->latest()->get()
            ->filter(fn (WorkflowTask $task): bool => $full || ($task->assigned_to === $user->id
                && $task->version_id === $current->id && $task->review_round === $current->review_round))
            ->map(fn (WorkflowTask $task): array => [
                'id' => $task->id, 'type' => $task->type, 'version_id' => $task->version_id,
                'revision' => $file->versions->firstWhere('id', $task->version_id)?->revision_code, 'round' => $task->review_round,
                'current' => $task->version_id === $current->id && $task->review_round === $current->review_round && ! $task->cancelled_at,
                'status' => $task->cancelled_at ? 'cancelled' : $task->status, 'due_date' => $task->due_date?->toDateString(),
                'created_at' => $task->created_at, 'completed_at' => $task->completed_at ?? $task->cancelled_at,
                'assignee' => $task->assignee?->name, 'assigned_to' => $task->assigned_to, 'mine' => $task->assigned_to === $user->id,
                'comments' => $task->comments->map(fn ($comment): array => ['id' => $comment->id, 'comment' => $comment->comment, 'by' => $comment->creator?->name, 'at' => $comment->created_at]),
            ])->values();
    }

    /** One revision shown in the browser. Only kinds that cannot run anything are shown in place. */
    public function content(Request $request, VAPFile $file, ?string $version = null): StreamedResponse
    {
        $this->authorizeConsult($request, $file);
        $inForce = $file->versionInForce();
        $revision = $version === null ? ($inForce ?? $file->versions()->latest()->firstOrFail()) : $file->versions()->findOrFail($version);
        abort_unless($file->allowsRevision($request->user(), $revision), 403);
        $preview = $revision->preview();
        abort_unless($preview !== null, 415);
        abort_unless($revision->content && Storage::exists($revision->content), 404);

        abort_unless($revision->intact(), 409);

        return Storage::response($revision->content, $revision->issue['name'] ?? $file->name, [
            'Content-Type' => $preview === 'text' ? 'text/plain; charset=utf-8' : $revision->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; object-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** A dated record for the document manager, restricted to one edition and sources the reader can open. */
    public function report(Request $request, VAPFile $file, string $version, GeneralSettings $settings, DocumentDistribution $distribution, DocumentQualityLinks $quality): HttpResponse
    {
        $user = $request->user();
        $this->authorizeConsult($request, $file);
        abort_unless(! $request->session()->has('impersonate') && $file->canBeApprovedBy($user), 403);
        $edition = $file->versions->firstWhere('id', $version);
        abort_unless($edition, 404);
        $edition->load(['creator:id,name', 'approver:id,name', 'designatedApprover:id,name']);
        $inForce = $file->versionInForce();
        $state = match (true) {
            $file->archived => 'No arquivo',
            (bool) $file->obsolete_at => 'Obsoleto',
            $edition->is($inForce) => 'Em vigor',
            $edition->effective_at?->isFuture() === true => 'Aprovada para entrada em vigor',
            (bool) $edition->approved_at => 'Substituída',
            $edition->revision_code !== $file->revision_code => 'Não emitida',
            $file->status === 'in_review' => 'Em revisão',
            default => 'Rascunho',
        };
        $pdf = PDF::loadView('PDFs.document-revision', [
            'file' => $file, 'edition' => $edition, 'state' => $state, 'intact' => $edition->intact(),
            'opinions' => $this->opinions($file, $user, true)->where('version_id', $version)->reverse(),
            'deliveries' => $distribution->register($file)->where('version_id', $version)->reverse(),
            'receipts' => $file->acknowledgements()->where('version_id', $version)->with('user:id,name')->oldest()->get(),
            'reviews' => Activity::query()->where('log_name', 'document_control')->where('properties->file_id', $file->id)
                ->where('properties->revision_code', $edition->revision_code)->whereIn('event', ['reviewed', 'sent_back', 'approved', 'obsolete'])
                ->with('causer:id,name')->oldest('id')->get(),
            'connections' => $quality->forFile($user, $file)['entries']->filter(fn (array $row): bool => $row['version_id'] === $version || $row['response'] === $edition->revision_code),
            'laboratory' => VAPLab::query()->findOrFail($file->lab_id)->name,
            'settings' => $settings, 'issued_by' => $user->name,
        ]);

        return PdfResponse::download($pdf, 'controlo-documental-'.$edition->revision_code.'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** The master list: which revision of each controlled document may be used. */
    public function exportPdf(Request $request, GeneralSettings $settings): HttpResponse
    {
        $user = $request->user();
        $documents = $this->files($user)->where('archived', false)->where('catalogue_is_controlled', true)->whereNull('obsolete_at')
            ->catalogue()->with('versions.approver:id,name')->orderByRaw('catalogue_document_number is null')->orderBy('catalogue_document_number')->orderBy('catalogue_name')->get()
            ->map(fn (VAPFile $file): array => ['file' => $file, 'version' => $file->versionInForce()])
            ->filter(fn (array $line): bool => $line['version'] !== null);

        $pdf = PDF::loadView('PDFs.document-master-list', [
            'lines' => $documents->groupBy(fn (array $line): string => $line['file']->catalogue_document_type ?: 'Outros documentos')->sortKeys(),
            'lab' => VAPLab::query()->find($this->laboratory->activeLabId()),
            'settings' => $settings,
            'issued_by' => $user->name,
        ], [], ['format' => 'A4-L']);

        return PdfResponse::download($pdf, 'lista-mestra-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** @return Builder<VAPFile> */
    private function files(User $user, string $type = 'file'): Builder
    {
        return VAPFile::query()->where('lab_id', $this->laboratory->activeLabId())->where('type', $type)->visibleTo($user);
    }

    /** @return Collection<int,string> */
    private function classification(User $user, string $field): Collection
    {
        $column = 'catalogue_'.$field;

        return $this->files($user)->catalogue($user)->whereNotNull($column)->distinct()->orderBy($column)->pluck($column);
    }

    /** @param Builder<VAPFile> $query */
    private function search(Builder $query, string $term): void
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $query->where(fn (Builder $found) => $found->whereLike('catalogue_name', $like)->orWhereLike('catalogue_document_number', $like)
            ->orWhereLike('catalogue_category', $like)->orWhereLike('catalogue_document_type', $like)
            ->orWhereLike('catalogue_owner', $like)
            ->orWhereHas('tags', fn (Builder $tag) => $tag->whereLike('name', $like)));
    }

    /** @param Builder<VAPFile> $query */
    private function inState(Builder $query, string $state, User $user): void
    {
        match ($state) {
            'effective' => $query->issued(),
            'approved' => $query->workspace($user)->where('status', 'approved')->where('effective_at', '>', now()),
            'review_due' => $query->dueForReview(today()->addDays(31)),
            'unread' => $query->unreadBy($user),
            'mine' => $query->assignedReview($user),
            'distribution' => $query->pendingCopies()->when(! $user->hasRole('admin'), fn (Builder $query) => $query->where(fn (Builder $access) => $access
                ->where('created_by', $user->id)->orWhereHas('permissions', fn (Builder $level) => $level->where('user_id', $user->id)->whereIn('access_level', ['admin', 'write'])))),
            'approval' => $query->awaitingApproval($user),
            default => $query->workspace($user)->where('status', $state),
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

    private function deletionHold(VAPFile $file): ?string
    {
        if ($file->preserve_evidence ?? VAPFile::query()->whereKey($file->id)->preservingEvidence()->exists()) {
            return 'Conservado como evidência de revisão, distribuição ou acompanhamento da qualidade.';
        }
        $until = $file->retainedUntil();

        return $until?->isFuture() ? 'Conservar até '.$until->format('d/m/Y').'.' : null;
    }

    /** @return array<string,mixed> */
    private function row(VAPFile $file, User $user): array
    {
        $inForce = $file->versionInForce();
        $full = $file->canBeReadBy($user) || $file->reviewing($user);

        return [
            ...$file->only(['id', 'name', 'parent_id', 'document_number', 'document_type', 'category', 'confidentiality_level', 'lab_access', 'archived']),
            ...(! $full && $inForce ? Arr::only($inForce->issue ?? [], ['name', 'document_number', 'document_type', 'category', 'confidentiality_level']) : []),
            ...($file->archived && $file->canBeApprovedBy($user) ? [
                'deletion_hold' => $this->deletionHold($file),
            ] : []),
            ...($file->canBeWrittenBy($user) ? ['can_restore' => ! $file->archived || ! $file->requires_review || $file->canBeApprovedBy($user) || ! $file->versions->whereNotNull('approved_at')->count(), 'control_revision' => $file->control_revision, 'lab_id' => $file->lab_id,
                'requires_review' => $file->requires_review, 'version_id' => $file->versions->firstWhere('revision_code', $file->revision_code)?->id] : []),
            'state' => $full || $file->archived ? $file->state() : 'effective',
            'revision' => $full ? $file->revision_code : $inForce?->revision_code,
            'in_force' => $inForce ? ['id' => $inForce->id, 'name' => $inForce->issue['name'] ?? $file->name, 'revision_code' => $inForce->revision_code, 'effective_at' => $inForce->effective_at?->toDateString()] : null,
            'effective_at' => ($full ? $file->effective_at : $inForce?->effective_at)?->toDateString(),
            'review_due_at' => ($inForce?->issue['requires_periodic_review'] ?? $file->requires_periodic_review) && $file->obsolete_at === null ? ($inForce?->review_due_at ?? $file->review_due_at)?->toDateString() : null,
            'modified_at' => $full ? $file->modified_at : $inForce?->effective_at,
            'size' => $full ? $file->size : $inForce?->size,
            'owner' => ! $full && $inForce ? data_get($inForce->issue, 'owner', $file->owner?->name) : $file->owner?->name,
            'level' => $file->accessLevelFor($user) ?? ($file->reviewing($user) ? 'review' : 'consult'),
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
