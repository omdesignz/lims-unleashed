<?php

namespace App\Http\Controllers;

use App\Actions\RecordComplaintWork;
use App\Actions\RegisterComplaint;
use App\Actions\UpdateComplaint;
use App\Http\Requests\ComplaintFilterRequest;
use App\Http\Requests\ComplaintWorkRequest;
use App\Http\Requests\StoreComplaintRequest;
use App\Http\Requests\UpdateComplaintRequest;
use App\Models\AgentRequest;
use App\Models\Complaint;
use App\Models\User;
use App\Services\ComplaintConnections;
use App\Services\ComplaintConversation;
use App\Services\ImprovementRegister;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ManagementReviewDecisions;
use App\Services\NonConformityEvidence;
use App\Services\RiskConnections;
use App\Services\SampleLaboratoryAccess;
use App\Services\SatisfactionRegister;
use App\Support\ComplaintQuery;
use App\Support\PdfResponse;
use App\Support\RelatedNonConformities;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ComplaintController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess, private readonly ComplaintQuery $complaints, private readonly ComplaintConversation $conversation, private readonly ComplaintConnections $connections, private readonly ManagementReviewDecisions $decisions) {}

    public function index(ComplaintFilterRequest $request): Response
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validated();
        $base = $this->complaints->query($labId, Arr::except($filters, ['scope']));
        $recheck = $this->complaints->recheck($request->user(), $labId, $base);
        $query = $this->complaints->query($labId, [...$filters, 'recheck_ids' => $recheck]);

        return Inertia::render('Complaints/Index', [
            'complaints' => $this->complaints->cards(clone $query)
                ->orderByRaw('coalesce(received_at, created_at) desc')->orderByDesc('id')->paginate(15)->withQueryString()
                ->through(fn (Complaint $complaint): array => $this->complaints->card($complaint, $recheck)),
            'board' => $this->complaints->board($query, $recheck),
            'filters' => $filters,
            // The counters choose the scope, so they keep counting what the other filters let through.
            'stats' => $this->complaints->stats($base),
            'queues' => $this->complaints->queues($base) + ['recheck' => count($recheck)],
            'performance' => $this->complaints->performance($labId),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('add_occurrences'), 403);

        return Inertia::render('Complaints/Create', [
            'complaintUploads' => ComplaintWorkRequest::uploadLimits(),
            'team' => $this->team($this->laboratoryAccess->activeLabId()),
            'labId' => $this->laboratoryAccess->activeLabId(),
        ]);
    }

    public function store(StoreComplaintRequest $request, RegisterComplaint $register): RedirectResponse
    {
        $complaint = $register->manual($request->user(), $this->laboratoryAccess->activeLabId(), $request->validated());

        return redirect()->route('complaints.show', $complaint)->with('success', 'Reclamação registada com sucesso.');
    }

    public function fromRequest(Request $request, int $id, RegisterComplaint $register): RedirectResponse
    {
        abort_if($request->session()->has('impersonate'), 403);
        $complaint = $register->existing($request->user(), $this->laboratoryAccess->activeLabId(), $id);

        return to_route('complaints.show', $complaint);
    }

    public function show(Request $request, Complaint $complaint, RelatedNonConformities $related): Response
    {
        $this->authorizeReader($request, $complaint);
        $reader = $request->user();
        $case = $this->dossier($reader, $complaint);
        $canWork = $reader->can('edit_occurrences') && ! $request->session()->has('impersonate');
        $linked = collect($case['links'])->where('type', 'non_conformity')->pluck('id');
        $ticket = $this->conversation->ticket($complaint);

        return Inertia::render('Complaints/Show', [
            'complaintUploads' => ComplaintWorkRequest::uploadLimits(),
            ...$case, 'today' => today()->toDateString(),
            'agent' => AgentRequest::agentOf($complaint),
            'linkedImprovements' => fn () => app(ImprovementRegister::class)->related($reader, $complaint->lab_id, 'complaint', [$complaint->id]),
            'feedback' => $reader->can('view_ratings') ? app(SatisfactionRegister::class)->forComplaint($complaint, false) : null,
            'revision' => $complaint->revision(),
            'canWork' => $canWork, 'canOpenCase' => $canWork && $reader->can('add_occurrences'),
            'canReview' => $canWork && $complaint->inApproval() && $reader->id === $complaint->reviewer_id,
            'canInvestigate' => $canWork && $reader->id === $complaint->assigned_to_id,
            'operatorId' => $reader->id,
            'history' => fn () => $this->complaints->history($complaint),
            'nonConformities' => fn () => collect($related->mentioning($complaint->lab_id, $complaint->reference))->whereNotIn('id', $linked)->values(),
            'team' => fn () => $canWork ? $this->team($complaint->lab_id) : [],
            'thread' => fn () => $ticket ? [
                'reference' => $ticket->reference ?: 'REQ-'.$ticket->id, 'contact' => $ticket->contact,
                'url' => $reader->can('view_customer_requests') ? route('customerrequests.conversation', $ticket) : null,
                'subject' => $this->conversation->progress($complaint, false)['subject'],
                'messages' => $this->conversation->messages($ticket->messages()->orderBy('id')->get(), false, $complaint),
            ] : null,
            'candidates' => Inertia::optional(function () use ($request, $canWork, $reader, $complaint): array {
                abort_unless($canWork, 403);
                $data = $request->validate(['origin' => ['required', Rule::in(ComplaintConnections::TYPES)], 'term' => ['nullable', 'string', 'max:150']]);

                return app(RiskConnections::class)->search($reader, $complaint->lab_id, $data['origin'], $data['term'] ?? null);
            }),
        ]);
    }

    /** @return array<string,mixed> */
    private function dossier(User $reader, Complaint $complaint): array
    {
        $complaint->load(['customer:id,name', 'warehouse:id,name,address', 'assignedTo:id,name', 'reviewer:id,name', 'proposer:id,name']);
        $links = $this->connections->load($reader, $complaint->lab_id, [$complaint->id])[$complaint->id] ?? [];

        return [
            'complaint' => [
                ...$this->complaints->card($complaint),
                ...$complaint->only(['description', 'confidentiality_level', 'reported_by_email', 'customer_id', 'root_cause', 'corrective_action', 'follow_up_notes',
                    'subject_reference', 'expected_outcome', 'outcome', 'response', 'investigation', 'reviewer_id', 'closure_basis', 'workflow_revision']),
                'warehouse' => $complaint->warehouse?->name ?? $complaint->warehouse?->address,
                'proposer' => $complaint->proposer?->name,
                'authors' => $complaint->authors(),
                'acknowledged_at' => $complaint->acknowledged_at?->toIso8601String(),
                'proposed_at' => $complaint->proposed_at?->toIso8601String(),
                'closed_at' => $complaint->closed_at?->toIso8601String(),
                'last_follow_up_at' => $complaint->last_follow_up_at?->toIso8601String(),
                'can_close_silent' => $complaint->last_follow_up_at?->isBefore(today()) && $complaint->follow_up_on?->lte(today()),
                'feedback_at' => $complaint->feedback_at?->toIso8601String(),
            ],
            'events' => collect($complaint->events)->reverse()->map(fn (array $event): array => [
                ...$event, 'files' => $this->conversation->files($complaint, $event['files'] ?? []),
            ])->values()->all(),
            'links' => $links, 'dependencies' => ComplaintConnections::check($complaint, $links),
            'reviewDecisions' => $this->decisions->forSource($reader, $complaint->lab_id, 'complaint', [$complaint->id], includeProposals: true),
        ];
    }

    public function work(ComplaintWorkRequest $request, Complaint $complaint, RecordComplaintWork $work): RedirectResponse
    {
        $work->staff($request->user(), $complaint, $request->validated());

        return to_route('complaints.show', $complaint)->with('success', match ($request->validated('operation')) {
            'propose' => 'Resposta enviada para revisão.', 'approve' => $complaint->from_portal ? 'Resposta publicada no portal.' : 'Comunicação registada.',
            'close' => 'Reclamação encerrada.', 'reopen' => 'Reclamação reaberta.', 'link' => 'Ligação guardada.',
            'read' => 'Mensagens marcadas como lidas.', default => 'Reclamação actualizada.',
        });
    }

    public function download(Request $request, Complaint $complaint, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $this->authorizeReader($request, $complaint);

        return $files->download($complaint, $complaint->manifest(), $media);
    }

    public function pdf(Request $request, Complaint $complaint): HttpResponse
    {
        $this->authorizeReader($request, $complaint);

        return PdfResponse::download(PDF::loadView('PDFs.complaint', $this->dossier($request->user(), $complaint)),
            $complaint->reference().'-'.now()->format('Ymd-His').'.pdf')->header('Cache-Control', 'private, no-store');
    }

    private function authorizeReader(Request $request, Complaint $complaint): void
    {
        abort_unless($complaint->lab_id === $this->laboratoryAccess->activeLabId(), 404);
        abort_unless($request->user()->can('view_occurrences'), 403);
    }

    public function update(UpdateComplaintRequest $request, Complaint $complaint, UpdateComplaint $update): RedirectResponse
    {
        $update->execute($request->user(), $complaint, $request->validated());

        return redirect()->back()->with('success', 'Reclamação actualizada com sucesso.');
    }

    /** @return Collection<int, User> */
    private function team(int $labId): Collection
    {
        return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->with(['permissions', 'roles.permissions'])->orderBy('name')->get(['users.id', 'name'])
            ->filter(fn (User $reader): bool => $reader->can('view_occurrences') && $reader->can('edit_occurrences'))
            ->each->unsetRelations()->values();
    }
}
