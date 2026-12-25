<?php

namespace App\Http\Controllers;

use App\Actions\RecordManagementReview;
use App\Http\Requests\ReviewMinutesRequest;
use App\Http\Requests\StoreManagementReviewRequest;
use App\Http\Requests\UpdateManagementReviewRequest;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ManagementReviewBriefing;
use App\Services\ManagementReviewDecisions;
use App\Services\ReviewDecisionSources;
use App\Services\RiskRegister;
use App\Services\SampleLaboratoryAccess;
use App\Support\PdfResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

class ManagementReviewController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly ManagementReviewBriefing $briefing,
        private readonly ManagementReviewDecisions $decisions,
    ) {}

    public function index(Request $request): Response
    {
        $reader = $request->user();
        abort_unless($reader->can('view_occurrences'), 403);
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([...ManagementReview::STATUSES, 'approval'])],
            'queue' => ['nullable', 'in:all,mine,late,review,rework,blocked,unassigned'],
            'q' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $reviews = fn () => ManagementReview::query()->where('lab_id', $labId);
        $queue = $filters['queue'] ?? null;
        $status = $filters['status'] ?? null;
        $next = $reviews()->where('status', '!=', 'completed')->with(['conductedBy:id,name', 'approvedBy:id,name'])
            ->orderByRaw('(submitted_at is not null and approved_by_id = ?) desc nulls last', [$reader->id])
            ->orderBy('review_date')->orderBy('id')->first();
        $pending = $this->decisions->pending($reader, $labId);
        $matches = [
            'all' => $pending,
            'mine' => $pending->where('mine', true), 'late' => $pending->where('late', true),
            'review' => $pending->where('state', 'implemented'), 'rework' => $pending->where('state', 'rework'),
            'blocked' => $pending->where('blocked', true), 'unassigned' => $pending->where('needs_owner', true),
        ];
        $results = $matches[$queue ?? 'all'];
        $term = Str::lower(Str::ascii((string) ($filters['q'] ?? '')));
        if ($queue && $term !== '') {
            $results = $results->filter(fn (array $row): bool => str_contains(Str::lower(Str::ascii(implode(' ', [
                $row['reference'], $row['review']['reference'], $row['review']['scope'], $row['decision'], $row['owner'],
                $row['source']['reference'] ?? '', $row['source']['title'] ?? '',
            ]))), $term));
        }
        $pages = max(1, (int) ceil($results->count() / 20));
        $page = $queue ? min($pages, (int) ($filters['page'] ?? 1)) : 1;
        $counts = $pending->countBy('review.id');
        $register = $reviews();
        if (! $queue && filled($filters['q'] ?? null)) {
            $this->search($register, $filters['q']);
        }
        $stats = (clone $register)->toBase()->selectRaw("count(*) as total, count(*) filter (where status = 'planned') as planned,
            count(*) filter (where status = 'in_progress' and submitted_at is null) as in_progress,
            count(*) filter (where status = 'in_progress' and submitted_at is not null) as approval,
            count(*) filter (where status = 'completed') as completed")->first();

        return Inertia::render('ManagementReviews/Index', [
            'reviews' => fn () => $register->with(['conductedBy:id,name', 'approvedBy:id,name'])->withCount('commitments')
                ->when($status === 'approval', fn ($query) => $query->where('status', 'in_progress')->whereNotNull('submitted_at'))
                ->when($status && $status !== 'approval', fn ($query) => $query->where('status', $status))
                ->when($status === 'in_progress', fn ($query) => $query->whereNull('submitted_at'))
                ->latest('review_date')->latest('id')->paginate(15, page: $queue ? 1 : null)->withQueryString()
                ->through(fn (ManagementReview $review): array => [...$this->row($review), 'pending' => $counts->get($review->id, 0)]),
            'filters' => $filters, 'stats' => (array) $stats, 'labId' => $labId,
            'canSchedule' => ! $request->session()->has('impersonate') && $reader->can('add_occurrences'),
            'next' => $next ? [...$this->row($next), 'mine' => $next->pendingApproval() && $next->approved_by_id === $reader->id] : null,
            'lastReviewDate' => $reviews()->where('status', 'completed')->max('review_date'),
            'team' => fn () => $this->team($labId),
            'followUp' => [
                'queue' => $queue, 'counts' => array_map(fn ($rows): int => $rows->count(), $matches),
                'q' => $filters['q'] ?? '', 'page' => $page, 'pages' => $pages, 'total' => $results->count(),
                'items' => $queue ? $results->forPage($page, 20)->values() : [],
            ],
        ]);
    }

    /** @param Builder<ManagementReview> $reviews */
    private function search(Builder $reviews, string $query): void
    {
        $term = '%'.addcslashes(trim($query), '%_\\').'%';
        $reviews->where(function (Builder $records) use ($query, $term): void {
            $records->whereAny(['reference', 'scope', 'agenda', 'summary', 'decisions', 'improvements', 'risks_and_opportunities'], 'ilike', $term)
                ->orWhereHas('conductedBy', fn (Builder $person) => $person->whereLike('name', $term))
                ->orWhereHas('approvedBy', fn (Builder $person) => $person->whereLike('name', $term))
                ->orWhereHas('commitments', function (Builder $items) use ($query, $term): void {
                    $items->whereLike('decision', $term);
                    if (preg_match('/^DG-0*(\d{1,15})$/i', $query, $match)) {
                        $items->orWhere('id', (int) $match[1]);
                    }
                });
            if (preg_match('/^\d{4}$/D', $query)) {
                $records->orWhereYear('review_date', (int) $query);
            }
        });
    }

    public function prepare(Request $request): Response
    {
        $lab = $this->laboratoryAccess->activeLabId();
        $reader = $request->user();
        $source = $this->source($request, $lab);

        return Inertia::render('ManagementReviews/SelectReview', [
            'labId' => $lab, 'source' => $source, 'team' => fn () => $this->team($lab),
            'canSchedule' => $reader->can('add_occurrences'),
            'linked' => fn (): array => [
                ...$this->decisions->linkedProposals($lab, $source['type'], $source['id']),
                ...$this->decisions->forSource($reader, $lab, $source['type'], [$source['id']]),
            ],
            'reviews' => fn () => ManagementReview::query()->where('lab_id', $lab)
                ->whereIn('status', ['planned', 'in_progress'])->whereNull('submitted_at')
                ->with('conductedBy:id,name')->orderBy('status')->orderBy('review_date')->orderBy('id')
                ->paginate(12, ['id', 'reference', 'scope', 'review_date', 'conducted_by_id', 'status'])->withQueryString()
                ->through(fn (ManagementReview $meeting): array => [
                    ...$meeting->only(['id', 'reference', 'scope', 'status']), 'review_date' => $meeting->review_date->toDateString(),
                    'leader' => $meeting->conductedBy?->name,
                ]),
        ]);
    }

    /** @return array<string,mixed> */
    private function source(Request $request, int $lab): array
    {
        abort_unless(! $request->session()->has('impersonate') && $request->user()->can('view_occurrences') && $request->user()->can('edit_occurrences'), 403);
        $type = $request->query('source_type');
        $id = $request->query('source_id');
        abort_unless(is_string($type) && isset(ReviewDecisionSources::TOPICS[$type])
            && is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id), 404);
        $source = app(ReviewDecisionSources::class)->one($request->user(), $lab, $type, (int) $id);
        abort_unless($source, 404);

        return $source;
    }

    public function store(StoreManagementReviewRequest $request, RecordManagementReview $workflow): RedirectResponse
    {
        $lab = $this->laboratoryAccess->activeLabId();
        $source = $request->query('source_type') ? $this->source($request, $lab) : null;
        $review = $workflow->schedule($request, $lab);

        return to_route('management-reviews.show', $source
            ? [$review, 'source_type' => $source['type'], 'source_id' => $source['id']] : $review)->with('success', 'Revisão pela gestão agendada.');
    }

    public function update(UpdateManagementReviewRequest $request, ManagementReview $managementReview, RecordManagementReview $workflow): RedirectResponse
    {
        $event = $workflow->save($request, $managementReview);

        return $event === 'started' ? back() : back()->with('success', 'Revisão pela gestão guardada.');
    }

    public function minutes(ReviewMinutesRequest $request, int $managementReview, RecordManagementReview $workflow): RedirectResponse
    {
        $workflow->minutes($request, $managementReview);

        return $request->validated('operation') === 'assess' ? back() : back()->with('success', 'Revisão pela gestão actualizada.');
    }

    public function show(Request $request, ManagementReview $managementReview): Response
    {
        $review = $managementReview;
        $this->authorise($request, $review);
        $viewer = $request->user();
        $canEdit = ! $request->session()->has('impersonate') && $viewer->can('edit_occurrences');
        $selection = $request->validate(['decision' => ['sometimes', 'integer', 'min:1'], 'tab' => ['sometimes', 'in:inputs,minutes,decisions']]);
        $items = fn (): array => once(fn (): array => $this->decisions->review($viewer, $review));
        $packet = fn (): array => once(fn (): array => $this->packet($review, $viewer, $items()));
        $topics = fn () => collect($packet()['topics']);

        return Inertia::render('ManagementReviews/Show', [
            'review' => fn (): array => [
                ...$this->row($review->load(['conductedBy:id,name', 'approvedBy:id,name'])),
                'inputs_frozen' => (bool) $review->minutes, 'inputs_captured_at' => $review->minutes['captured_at'] ?? null,
                ...$review->only(['lab_id', 'summary', 'decisions', 'risks_and_opportunities', 'improvements', 'conducted_by_id', 'approved_by_id', 'agenda', 'participant_ids', 'submitted_by_id', 'issue']),
                'period_from' => $review->period_from?->toDateString(), 'period_to' => $review->period_to?->toDateString(),
            ],
            'revision' => $review->revision(), 'period' => fn () => $packet()['period'], 'previous' => fn () => $this->previous($review, $packet()),
            'inputs' => fn () => $topics()->whereNotIn('key', ['corrective_actions', 'previous'])->values(),
            'correctiveActions' => fn () => $topics()->firstWhere('key', 'corrective_actions'),
            'previousDecisions' => fn () => $topics()->firstWhere('key', 'previous'),
            'briefing' => fn () => Arr::except($packet(), ['topics', 'period', 'previous_id', 'previous']),
            'team' => fn () => $this->team($review->lab_id, $canEdit && $review->editable() ? $topics()->pluck('key')->all() : []),
            'canEdit' => $canEdit, 'canApprove' => $canEdit && $viewer->id === $review->approved_by_id,
            'canReturn' => $canEdit && $review->canReturn($viewer), 'canWork' => ! $request->session()->has('impersonate'),
            'today' => today()->toDateString(),
            'linkedRisks' => fn () => app(RiskRegister::class)->related($viewer, $review->lab_id, 'management_review', [$review->id], 'review_decision', array_column($items(), 'id')),
            'commitments' => $items, 'categories' => ManagementReviewDecision::CATEGORIES, 'assessments' => ManagementReviewBriefing::ASSESSMENTS,
            'selectedDecision' => fn () => collect($items())->firstWhere('id', $selection['decision'] ?? null)['id'] ?? null, 'tab' => $selection['tab'] ?? null,
            'history' => fn () => $this->history($review),
            'proposedSource' => fn () => $review->editable() && $request->query('source_type') ? $this->source($request, $review->lab_id) : null,
            'sourceChoices' => Inertia::optional(function () use ($request, $viewer, $review, $canEdit): array {
                abort_unless($canEdit && $review->editable(), 403);
                $data = $request->validate(['origin' => ['required', Rule::in(array_values(ReviewDecisionSources::TOPICS))], 'term' => ['nullable', 'string', 'max:150']]);

                return app(ReviewDecisionSources::class)->search($viewer, $review->lab_id, $data['origin'], $data['term'] ?? null);
            }),
        ]);
    }

    public function export(Request $request, ManagementReview $managementReview): HttpResponse
    {
        $review = $managementReview;
        $this->authorise($request, $review);
        $archived = $request->has('issue');
        if ($archived) {
            $issue = $request->query('issue');
            abort_unless(is_string($issue) && preg_match('/^[1-9][0-9]{0,8}$/D', $issue), 404);
            $review = $this->approvedIssue($review, (int) $issue);
        }
        $review->load(['conductedBy:id,name', 'approvedBy:id,name']);
        $packet = $this->packet($review, $request->user());

        return PdfResponse::download(PDF::loadView('PDFs.management-review', [
            'review' => $review, 'packet' => $packet,
            'participants' => app(LaboratoryWorkflowOwnership::class)->eligibleUsers($review->lab_id)->whereKey($review->participant_ids ?? [])->pluck('name')->all(),
            'archived' => $archived,
            'commitments' => $archived ? [] : $this->decisions->review($request->user(), $review),
            'history' => $archived ? [] : $this->history($review),
        ]), 'revisao-'.$review->id.($archived ? '-rev-'.($review->issue - 1) : '').'-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
    }

    private function approvedIssue(ManagementReview $review, int $issue): ManagementReview
    {
        $entry = $review->history()->where('properties->lab_id', $review->lab_id)
            ->where('event', 'approve')->where('attribute_changes->attributes->issue', $issue)->firstOrFail();
        $snapshot = $review->newFromBuilder(data_get($entry->attribute_changes, 'attributes', []));
        abort_unless($snapshot->id === $review->id && $snapshot->lab_id === $review->lab_id && $snapshot->issue === $issue
            && $snapshot->status === 'completed' && $snapshot->approved_at && $snapshot->minutes, 404);

        return $snapshot;
    }

    private function authorise(Request $request, ManagementReview $review): void
    {
        abort_unless($review->lab_id === $this->laboratoryAccess->activeLabId(), 404);
        abort_unless($request->user()->can('view_occurrences'), 403);
    }

    /**
     * @param  list<array<string,mixed>>  $items
     * @return array<string,mixed>
     */
    private function packet(ManagementReview $review, User $reader, array $items = []): array
    {
        if ($review->minutes) {
            return [...$this->briefing->visible($reader, $review->minutes), 'frozen' => true];
        }

        return [...$this->briefing->live($reader, $review, $items), 'frozen' => false];
    }

    /** @return array<string,mixed>|null */
    private function previous(ManagementReview $review, array $packet): ?array
    {
        if (array_key_exists('previous', $packet)) {
            return $packet['previous'];
        }
        $previous = ManagementReview::query()->where('lab_id', $review->lab_id)
            ->with(['conductedBy:id,name', 'approvedBy:id,name'])->withCount('commitments')->find($packet['previous_id'] ?? null);

        return $previous ? [...$this->row($previous), 'decisions' => $previous->decisions] : null;
    }

    /** @return list<array<string,mixed>> */
    private function history(ManagementReview $review): array
    {
        return $review->history()->with('causer:id,name')->where('properties->lab_id', $review->lab_id)
            ->select(['id', 'event', 'description', 'created_at', 'properties', 'causer_type', 'causer_id'])
            ->selectRaw("case when event = 'reopen' then attribute_changes end as attribute_changes")
            ->get()->map(fn (ISOActivityLog $entry): array => [
                'event' => $entry->event, 'description' => $entry->description, 'by' => $entry->causer?->name,
                'at' => $entry->created_at?->toIso8601String(), 'reason' => data_get($entry->properties, 'reason'),
                'prior' => $entry->event === 'reopen' ? Arr::only(data_get($entry->attribute_changes, 'old', []),
                    ['issue', 'summary', 'decisions', 'approved_at', 'improvements', 'risks_and_opportunities']) : null,
            ])->all();
    }

    /** @return array<string, mixed> */
    private function row(ManagementReview $review): array
    {
        return [
            ...$review->only(['id', 'reference', 'status', 'scope']),
            'stage' => $review->pendingApproval() ? 'approval' : $review->status,
            'review_date' => $review->review_date?->toDateString(),
            'is_late' => $review->editable() && $review->review_date->lt(today()),
            'conducted_by' => $review->minutes['leader'] ?? $review->conductedBy?->name,
            'approved_by' => $review->minutes['approver'] ?? $review->approvedBy?->name,
            'approved_at' => $review->approved_at?->toIso8601String(),
            'submitted_at' => $review->submitted_at?->toIso8601String(),
            'decisions_count' => $review->commitments_count ?: collect(preg_split('/\R/', (string) $review->decisions))->filter(fn (string $line): bool => trim($line) !== '')->count(),
        ];
    }

    /**
     * @param  list<string>  $topics
     * @return list<array{id:int,name:string,view:bool,approve:bool}>
     */
    private function team(int $labId, array $topics = []): array
    {
        return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->orderBy('name')
            ->with(['permissions', 'roles.permissions'])->get(['users.id', 'name'])->map(fn (User $user): array => [
                'id' => $user->id, 'name' => $user->name, 'view' => $user->can('view_occurrences'),
                'approve' => $user->can('view_occurrences') && $user->can('edit_occurrences')
                    && ! array_any($topics, fn (string $key): bool => ! ReviewDecisionSources::allowed($user, $key)),
            ])->all();
    }
}
