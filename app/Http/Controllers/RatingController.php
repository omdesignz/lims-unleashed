<?php

namespace App\Http\Controllers;

use App\Actions\IssuePortalRatingInvitation;
use App\Actions\SubmitRating;
use App\Http\Requests\IssuePortalRatingInvitationRequest;
use App\Http\Requests\RatingFilterRequest;
use App\Http\Requests\SubmitRatingRequest;
use App\Http\Resources\RatingResource;
use App\Models\CustomerRequest;
use App\Models\QualityObjective;
use App\Models\Rating;
use App\Models\RatingRequest;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPProposal;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\RatingLaboratoryAccess;
use App\Services\SampleLaboratoryAccess;
use App\Services\SatisfactionRegister;
use App\Support\PdfResponse;
use App\Support\SatisfactionMetrics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

class RatingController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly RatingLaboratoryAccess $access,
        private readonly LaboratoryWorkflowMutationAccess $mutationAccess,
    ) {}

    public function index(RatingFilterRequest $request, SatisfactionRegister $register, SatisfactionMetrics $metrics): Response
    {
        $lab = $this->laboratoryAccess->activeLabId();
        $reader = $this->access->member($lab, $request->user()->id);
        $filters = $request->validated();
        $canInvite = $reader->can('add_ratings') && ! $request->session()->has('impersonate');
        $tab = $filters['tab'] ?? 'responses';
        $overview = ! $filters;
        $waitingList = $tab === 'eligible';
        abort_if($waitingList && (! $canInvite || ! $reader->can('view_customer_requests')), 403);
        $summary = $overview ? $this->scoreSummary($lab) : null;
        $recheck = $register->recheck($lab);
        $internal = Rating::query()->where('lab_id', $lab)->where('channel', 'internal')->count();
        if ($overview && $internal && ! Rating::query()->customers($lab)->exists()) {
            $filters['scope'] = 'internal';
        }
        $query = $register->filtered($lab, $filters);
        $queue = $register->queue($query, $filters['scope'] ?? 'all', $reader->id, $recheck);
        $invitations = $tab === 'invitations' || $overview ? $this->invitations($lab, $reader, $filters) : null;
        $pending = Rating::query()->customers($lab);
        $counts = $pending->selectRaw("count(*) as total, count(*) filter (where lowest_score <= 2) as low,
            count(*) filter (where follow_up_status not in ('logged','closed')) as pending,
            count(*) filter (where follow_up_status not in ('logged','closed') and owner_id is null) as unassigned,
            count(*) filter (where due_on < ?) as overdue", [today()->toDateString()])->toBase()->first();

        return Inertia::render('Ratings/Index', [
            'ratings' => fn () => $tab === 'responses' ? $queue->with(['owner:id,name', 'invitation' => fn ($relation) => $relation->withReferences($reader)
                ->with('rater:id,name,customer_id,email_verified_at')])->orderByRaw("case when follow_up_status not in ('logged', 'closed') then 0 else 1 end")
                ->orderBy('due_on')->latest()->latest('id')->paginate(15)->withQueryString()
                ->through(fn (Rating $row): array => [...(new RatingResource($row))->resolve(), 'outdated' => in_array($row->id, $recheck, true)]) : null,
            'eligible' => fn () => $waitingList ? $register->uninvitedRequests($lab, $filters['search'] ?? null)
                ->paginate(12, ['*'], 'requests')->withQueryString()->through(fn (CustomerRequest $item): array => [
                    'id' => $item->id, 'reference' => $item->reference ?: 'REQ-'.$item->id, 'title' => $item->title,
                    'site' => $item->warehouse->name, 'customer' => $item->customer->name, 'completed' => $item->resolved_at,
                    'url' => route('customerrequests.conversation', $item),
                ]) : null,
            'filters' => $filters, 'today' => today()->toDateString(),
            'stats' => [
                'total' => $counts->total + $internal, 'portal' => $counts->total, 'internal' => $internal,
                ...($overview ? ['average' => $summary['count'] ? round($summary['sum'] / $summary['count'], 2) : 0] : []),
            ],
            'charts' => fn () => $overview ? $this->ratingCharts($summary['distribution']) : null,
            'satisfaction' => fn () => $tab === 'trends' ? $metrics->dashboard($lab, $filters, $recheck) : null,
            'queues' => [
                'pending' => $counts->pending + count($recheck), 'open' => $counts->unassigned,
                'overdue' => $counts->overdue, 'low' => $counts->low, 'recheck' => count($recheck),
            ],
            'objectives' => fn () => $tab === 'trends' ? $register->objectives($reader, $lab) : [],
            'canSetTarget' => $reader->can(QualityObjective::MANAGE) && ! $request->session()->has('impersonate'),
            'canInvite' => $canInvite, 'invitations' => $invitations?->items() ?? [],
            'invitePages' => $invitations ? ['total' => $invitations->total(), 'previous' => $invitations->previousPageUrl(), 'next' => $invitations->nextPageUrl()] : null,
            'subjectTypes' => array_keys(array_filter(RatingLaboratoryAccess::SUBJECT_ACCESS, fn (string $ability): bool => $reader->can($ability))),
        ]);
    }

    /** @param array<string,mixed> $filters */
    private function invitations(int $lab, User $reader, array $filters): LengthAwarePaginator
    {
        $invitations = RatingRequest::query()->where('lab_id', $lab)->where('channel', 'portal')
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('rateable_type', $type))
            ->when($filters['start_date'] ?? null, fn (Builder $q, string $date) => $q->whereBetween('created_at', [$date, $filters['end_date'].' 23:59:59']))
            ->when($filters['invitation_status'] ?? null, fn (Builder $q, string $status) => match ($status) {
                'pending' => $q->where('status', 'pending')->where('expires_at', '>', now()),
                'expired' => $q->where(fn (Builder $q) => $q->where('status', 'expired')->orWhere(fn (Builder $q) => $q->where('status', 'pending')->where('expires_at', '<=', now()))),
                default => $q->where('status', $status),
            })
            ->withReferences($reader)->with('rater:id,name,customer_id,email_verified_at', 'response:id,rating_request_id')->latest('id')->paginate(12, ['*'], 'invites')->withQueryString();
        $invitations->through(fn (RatingRequest $item): array => [
            'invitation' => $item->invitation,
            'recipient' => $item->recipientName() ?? 'Conta indisponível',
            'rateable_type' => $item->rateable_type, 'rateable_id' => $item->rateable_id, 'subject' => SatisfactionRegister::subject($item),
            'status' => $item->status === 'pending' && ! $item->expires_at->isFuture() ? 'expired' : $item->status,
            'expires_at' => $item->expires_at, 'created_at' => $item->created_at, 'response' => $item->response?->id,
        ]);

        return $invitations;
    }

    public function report(RatingFilterRequest $request, SatisfactionRegister $register, SatisfactionMetrics $metrics): HttpResponse
    {
        $lab = $this->laboratoryAccess->activeLabId();
        $reader = $this->access->member($lab, $request->user()->id);
        abort_unless($reader->can('view_ratings'), 403);
        $report = $metrics->dashboard($lab, $request->safe()->only(['start_date', 'end_date', 'type']), $register->recheck($lab));

        return PdfResponse::download(PDF::loadView('PDFs.customer-satisfaction', [
            'report' => $report, 'laboratory' => VAPLab::findOrFail($lab)->name, 'type' => $request->validated('type'),
        ]), 'satisfacao-'.$report['from'].'-'.$report['to'].'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function subjects(Request $request): JsonResponse
    {
        $lab = $this->laboratoryAccess->activeLabId();
        $reader = $this->access->member($lab, $request->user()->id);
        abort_unless(! $request->session()->has('impersonate') && $reader->can('view_ratings') && $reader->can('add_ratings'), 403);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'], 'type' => ['required', Rule::in(array_keys(RatingLaboratoryAccess::SUBJECT_ACCESS))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        abort_unless($reader->can(RatingLaboratoryAccess::SUBJECT_ACCESS[$data['type']]), 403);
        $recipient = Warehouse::query()->where('email', $data['email'])->whereNotNull('email_verified_at')->whereHas('customer')->first();
        if (! $recipient) {
            return response()->json([])->header('Cache-Control', 'private, no-store');
        }
        [$query, $field] = match ($data['type']) {
            'customer_request' => [CustomerRequest::query()->complaintOrigins($recipient)->whereRaw(CustomerRequest::PORTAL_STATUS_SQL." = 'completed'")
                ->whereNotIn('id', RatingRequest::query()->where('channel', 'portal')->where('lab_id', $lab)
                    ->where('rateable_type', 'customer_request')->where('status', 'completed')->select('rateable_id')), 'reference'],
            'sample_entry' => [VAPSampleEntry::query()->customerOrigin(), 'code'],
            'proposal' => [VAPProposal::withoutGlobalScope('proposal_laboratory'), 'proposal_no'],
        };
        $results = $query->where('lab_id', $lab)->where('warehouse_id', $recipient->id)->where('customer_id', $recipient->customer_id)
            ->when($data['search'] ?? null, fn (Builder $q, string $search) => $q->whereLike($field, '%'.addcslashes($search, '%_\\').'%'))
            ->latest('id')->limit(20)->get(['id', $field, 'created_at'])->map(fn ($row): array => [
                'id' => $row->id, 'label' => ($row->{$field} ?: '#'.$row->id).' · '.$row->created_at?->format('d/m/Y'),
            ]);

        return response()->json($results)->header('Cache-Control', 'private, no-store');
    }

    public function inviteRequest(Request $request, int $id, IssuePortalRatingInvitation $issue): RedirectResponse
    {
        abort_if($request->session()->has('impersonate'), 403);
        $lab = $this->laboratoryAccess->activeLabId();
        $reader = $this->access->member($lab, $request->user()->id);
        abort_unless($reader->can('view_customer_requests') && $reader->can('view_ratings') && $reader->can('add_ratings'), 403);
        $request->validate(['search' => ['nullable', 'string', 'max:150']]);
        $ticket = CustomerRequest::query()->forLaboratory($lab)->contactable()->findOrFail($id);
        $issue->execute($lab, $reader->id, [
            'rateable_type' => 'customer_request', 'rateable_id' => $ticket->id, 'recipient_email' => $ticket->warehouse->email,
        ]);

        $return = $request->input('return_to') === 'eligible'
            ? to_route('ratings.index', ['tab' => 'eligible', 'search' => $request->input('search')])
            : to_route('customerrequests.conversation', $id);

        return $return->with('success', 'Convite para avaliação disponível no portal.');
    }

    public function store(SubmitRatingRequest $request, SubmitRating $submit, string $rateableType, string $rateableId = '0'): RedirectResponse
    {
        $submit->internal($this->laboratoryAccess->activeLabId(), (int) $request->user()->id, $rateableType, $this->subjectId($rateableId), $request->validated());

        return $this->thanks('dashboard');
    }

    public function portalStore(SubmitRatingRequest $request, SubmitRating $submit, string $invitation): RedirectResponse
    {
        $response = $submit->portal($invitation, (int) $request->user('portal')->id, $request->validated());

        return to_route('portal.home')->with('submitted_rating_id', $response->id);
    }

    public function create(Request $request, string $rateableType, string $rateableId = '0'): Response
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $this->access->member($labId, (int) $request->user()->id);
        $id = $this->subjectId($rateableId);
        $subject = $this->access->subject($labId, $rateableType, $id);
        $pending = RatingRequest::query()->where('lab_id', $labId)->where('channel', 'internal')
            ->where('rateable_type', $rateableType)->where('rateable_id', $id)
            ->where('rater_type', $request->user()->getMorphClass())->where('rater_id', $request->user()->id)->first();

        return Inertia::render('RateForm', [
            'criteria' => $this->access->criteria($rateableType), 'rateableType' => $rateableType, 'rateableId' => $id,
            'rateableLabel' => $this->access->label($rateableType, $subject),
            'storeRoute' => 'rating.store', 'storeParameters' => ['rateableType' => $rateableType, 'rateableId' => $id],
            'returnRoute' => 'dashboard', 'ratingRequest' => $pending ? ['status' => $pending->status] : null,
        ]);
    }

    public function portalCreate(Request $request, string $invitation): Response
    {
        abort_if($request->session()->has('impersonate'), 403);
        $pending = $this->access->invitation($invitation, (int) $request->user('portal')->id);
        $recipient = $this->access->recipient((int) $request->user('portal')->id);
        $subject = $this->access->subject((int) $pending->lab_id, $pending->rateable_type, (int) $pending->rateable_id, $recipient);

        return Inertia::render('RateForm', [
            'criteria' => $pending->criteria_snapshot, 'rateableType' => $pending->rateable_type, 'rateableId' => (int) $pending->rateable_id,
            'rateableLabel' => $this->access->label($pending->rateable_type, $subject), 'laboratoryName' => $pending->lab?->name,
            'storeRoute' => 'portal.rating.store', 'storeParameters' => ['invitation' => $pending->invitation],
            'returnRoute' => 'portal.home', 'ratingRequest' => ['status' => $pending->status, 'expires_at' => $pending->expires_at],
        ]);
    }

    public function portalIndex(Request $request, SatisfactionRegister $register): Response
    {
        abort_if($request->session()->has('impersonate'), 403);
        $site = $this->access->recipient($request->user('portal')->id);
        $invitations = $this->access->pendingInvitations($site->id)->withReferences()->with('lab:id,name')->orderBy('expires_at')->paginate(10)->withQueryString();
        $invitations->through(fn (RatingRequest $invitation): array => [
            'invitation' => $invitation->invitation, 'laboratory' => $invitation->lab->name,
            'rateable_type' => $invitation->rateable_type, 'rateable_id' => (int) $invitation->rateable_id,
            'expires_at' => $invitation->expires_at, 'questions' => count($invitation->criteria_snapshot), 'subject' => SatisfactionRegister::subject($invitation),
        ]);

        $responses = $this->access->responses($site)->with(['lab:id,name', 'complaint:id,status', 'invitation' => fn ($relation) => $relation->withReferences()])
            ->orderByRaw("case when follow_up_status = 'waiting' then 0 else 1 end")->latest('updated_at')->latest('id')
            ->paginate(10, ['*'], 'history')->withQueryString()->through(fn (Rating $row): array => $register->publicCard($row));

        return Inertia::render('ClientPortal/Ratings/Index', ['invitations' => $invitations, 'responses' => $responses]);
    }

    public function issueInvitation(IssuePortalRatingInvitationRequest $request, IssuePortalRatingInvitation $issue): RedirectResponse
    {
        $issue->execute($this->laboratoryAccess->activeLabId(), (int) $request->user()->id, $request->validated());

        return to_route('ratings.index', $request->input('return_to') === 'invitations' ? ['tab' => 'invitations'] : [])
            ->with('toast', ['title' => 'Convite disponível', 'message' => 'Consulte a data de validade na lista de convites.']);
    }

    public function revokeInvitation(Request $request, string $invitation): RedirectResponse
    {
        $labId = $this->laboratoryAccess->activeLabId();
        abort_if($request->session()->has('impersonate'), 403);
        DB::transaction(function () use ($request, $labId, $invitation): void {
            $this->mutationAccess->operator((int) $request->user()->id, $labId, 'add_ratings');
            $pending = RatingRequest::query()->where('lab_id', $labId)->where('channel', 'portal')
                ->where('invitation', $invitation)->lockForUpdate()->firstOrFail();
            abort_if($pending->status === 'completed', 409);
            $pending->update(['status' => 'revoked']);
        }, 3);

        return to_route('ratings.index', $request->input('return_to') === 'invitations' ? ['tab' => 'invitations'] : [])
            ->with('success', 'Convite revogado.');
    }

    private function subjectId(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        abort_if($id === false, 404);

        return $id;
    }

    private function thanks(string $route): RedirectResponse
    {
        return redirect()->route($route)->with('toast', ['title' => trans('gestlab.toasts.notification'), 'message' => __('gestlab.rating.thank_you')]);
    }

    /** @return array{sum: int, count: int, distribution: array<int, int>} */
    private function scoreSummary(int $labId): array
    {
        $summary = ['sum' => 0, 'count' => 0, 'distribution' => []];
        $counts = SatisfactionMetrics::scores(Rating::query()->where('lab_id', $labId))
            ->selectRaw('answer.score::text::integer as value, count(*) as total')
            ->groupBy('value')->toBase()->get();
        foreach ($counts as $row) {
            $summary['sum'] += $row->value * $row->total;
            $summary['count'] += $row->total;
            $summary['distribution'][$row->value] = $row->total;
        }

        return $summary;
    }

    private function ratingCharts(array $scores): array
    {
        return [
            'by_type' => $this->ratingDistributionChart('rateable_type'),
            'by_channel' => $this->ratingDistributionChart('channel', [
                'internal' => 'Interno',
                'portal' => 'Portal',
            ]),
            'monthly' => $this->ratingMonthlyTrendChart(),
            'score_distribution' => $this->ratingScoreDistributionChart($scores),
        ];
    }

    private function ratingDistributionChart(string $column, ?array $labels = null): array
    {
        $distribution = Rating::query()->where('lab_id', $this->laboratoryAccess->activeLabId())
            ->selectRaw("{$column}, count(*) as aggregate")
            ->groupBy($column)
            ->pluck('aggregate', $column);

        $items = $labels
            ? collect($labels)->map(fn (string $label, string $key) => [
                'label' => $label,
                'value' => (int) ($distribution[$key] ?? 0),
            ])
            : $distribution->map(fn ($value, $key) => [
                'label' => (string) $key,
                'value' => (int) $value,
            ])->values();

        return [
            'labels' => $items->pluck('label')->values()->all(),
            'series' => $items->pluck('value')->values()->all(),
        ];
    }

    private function ratingMonthlyTrendChart(): array
    {
        $months = collect(range(5, 0))->map(fn (int $monthsAgo) => now()->startOfMonth()->subMonths($monthsAgo));
        $firstMonth = $months->first()->copy();
        $lastMonth = $months->last()->copy()->endOfMonth();

        $aggregates = Rating::query()->where('lab_id', $this->laboratoryAccess->activeLabId())
            ->whereBetween('created_at', [$firstMonth, $lastMonth])
            ->selectRaw("to_char(created_at, 'YYYY-MM') as month_key, count(*) as aggregate")
            ->groupByRaw("to_char(created_at, 'YYYY-MM')")
            ->pluck('aggregate', 'month_key');

        return [
            'categories' => $months->map(fn ($month) => $month->translatedFormat('M Y'))->values()->all(),
            'series' => [
                [
                    'name' => 'Avaliações',
                    'data' => $months->map(fn ($month) => (int) ($aggregates[$month->format('Y-m')] ?? 0))->values()->all(),
                ],
            ],
        ];
    }

    /** @param array<int, int> $scores */
    private function ratingScoreDistributionChart(array $scores): array
    {
        $labels = [1, 2, 3, 4, 5];

        return [
            'labels' => array_map(fn (int $score): string => (string) $score, $labels),
            'series' => array_map(fn (int $score): int => $scores[$score] ?? 0, $labels),
        ];
    }
}
