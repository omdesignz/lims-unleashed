<?php

namespace App\Http\Controllers;

use App\Actions\RecordRatingFollowUp;
use App\Http\Requests\ComplaintWorkRequest;
use App\Http\Requests\Portal\RespondToRatingRequest;
use App\Http\Requests\RatingFollowUpRequest;
use App\Models\Complaint;
use App\Models\Rating;
use App\Services\ImprovementRegister;
use App\Services\ManagementReviewDecisions;
use App\Services\RatingLaboratoryAccess;
use App\Services\SampleLaboratoryAccess;
use App\Services\SatisfactionRegister;
use App\Support\ComplaintQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

final class RatingFollowUpController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratory,
        private readonly RatingLaboratoryAccess $access,
        private readonly SatisfactionRegister $register,
    ) {}

    public function show(Request $request, int $id, ManagementReviewDecisions $decisions): Response
    {
        $lab = $this->laboratory->activeLabId();
        $reader = $this->access->member($lab, $request->user()->id);
        abort_unless($reader->can('view_ratings'), 403);
        $record = Rating::query()->where('lab_id', $lab)->with(['owner:id,name', 'invitation' => fn ($relation) => $relation->withReferences($reader)])->findOrFail($id);
        $customer = $record->channel === 'portal';
        $canWork = $customer && $reader->can('edit_ratings') && ! $request->session()->has('impersonate');
        $site = $this->access->contact($record);
        $canReply = $site !== null;
        $canLink = $canReply && $canWork && ! $record->complaint_id && $record->follow_up_status !== 'closed'
            && $reader->can('view_occurrences') && $reader->can('edit_occurrences');
        $check = $this->register->dependency($record);

        return Inertia::render('Ratings/Show', [
            'rating' => [
                ...$record->only(['id', 'created_at', 'channel', 'review', 'owner_id', 'reply_requested', 'follow_up_status', 'closed_at']),
                'reference' => $record->reference(), 'subject' => SatisfactionRegister::subject($record),
                'criteria' => $record->breakdown(), 'average' => $record->average(), 'low' => $record->isLow(),
                'owner' => $record->owner?->name, 'due_on' => $record->due_on?->toDateString(),
                'recipient' => $canReply ? $site->name : null, 'can_reply' => $canReply,
                'revision' => $record->revision(), 'linked' => (bool) $record->complaint_id,
                'request_url' => $canReply && $record->rateable_type === 'customer_request' && $reader->can('view_customer_requests')
                    ? route('customerrequests.conversation', $record->rateable_id) : null,
                'events' => collect($record->follow_up_events)->reverse()->map(fn (array $event): array => Arr::except($event, ['actor_id']))->values(),
            ],
            'linkedImprovements' => fn () => $customer ? app(ImprovementRegister::class)->related($reader, $lab, 'rating', [$id]) : [],
            'dependency' => $check,
            'complaint' => $reader->can('view_occurrences') ? $this->register->complaint($record, false) : null,
            'hasCandidates' => fn (): bool => $canLink && $this->register->candidates($record)->exists(),
            'candidates' => Inertia::optional(function () use ($request, $canLink, $record): array {
                if (! $canLink) {
                    return [];
                }
                $data = $request->validate(['term' => ['nullable', 'string', 'max:150']]);
                $term = trim($data['term'] ?? '');
                $pattern = '%'.addcslashes($term, '%_\\').'%';

                return $this->register->candidates($record)
                    ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                        ->whereLike('reference', $pattern)->orWhereLike('title', $pattern)))
                    ->latest('id')->limit(20)->get()->map(fn (Complaint $case): array => [
                        'id' => $case->id, 'title' => $case->reference().' · '.$case->title, 'revision' => $case->revision(),
                        'description' => $case->created_at->format('d/m/Y').' · '.ComplaintQuery::stage($case),
                    ])->all();
            }),
            'team' => fn () => $canWork ? $this->register->team($lab) : [],
            'objectives' => fn () => $customer ? $this->register->objectives($reader, $lab, $record) : [],
            'reviewDecisions' => fn () => $customer ? $decisions->forSource($reader, $lab, 'rating', [$id], includeProposals: true) : [],
            'canWork' => $canWork, 'canLink' => $canLink, 'operatorId' => $reader->id,
            'today' => today()->toDateString(), 'nextWeek' => today()->addDays(7)->toDateString(),
        ]);
    }

    public function store(RatingFollowUpRequest $request, int $id, RecordRatingFollowUp $work): RedirectResponse
    {
        $work->staff($request->user(), $this->laboratory->activeLabId(), $id, $request->validated());

        return to_route('ratings.show', $id)->with('success', $request->validated('operation') === 'reply'
            ? 'Resposta publicada no portal.' : 'Seguimento registado.');
    }

    public function portal(Request $request, int $id): Response
    {
        abort_if($request->session()->has('impersonate'), 403);
        $site = $this->access->recipient($request->user('portal')->id);
        $rating = $this->access->responses($site)->with(['lab:id,name', 'invitation' => fn ($relation) => $relation->withReferences()])->findOrFail($id);

        return Inertia::render('ClientPortal/Ratings/Show', [
            'rating' => $this->register->publicCard($rating, true),
            'contact' => $site->primary_phone, 'complaintUploads' => ComplaintWorkRequest::uploadLimits(),
        ]);
    }

    public function respond(RespondToRatingRequest $request, int $id, RecordRatingFollowUp $work): RedirectResponse
    {
        $record = $work->customer($request->user('portal'), $id, $request->validated());
        if ($request->validated('operation') === 'complaint') {
            return to_route('portal.requests.conversation', $record->complaint->related_request_id)
                ->with('toast', ['title' => 'Reclamação recebida', 'message' => $record->complaint->reference().' · Acompanhe aqui a investigação e a resposta.']);
        }

        return to_route('portal.ratings.show', $id)->with('toast', ['title' => 'Resposta registada', 'message' => 'O laboratório recebeu a sua mensagem.']);
    }
}
