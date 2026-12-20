<?php

namespace App\Http\Controllers;

use App\Actions\UpdateComplaint;
use App\Http\Requests\ComplaintFilterRequest;
use App\Http\Requests\StoreComplaintRequest;
use App\Http\Requests\UpdateComplaintRequest;
use App\Models\AgentRequest;
use App\Models\Complaint;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\ComplaintQuery;
use App\Support\NotificationTemplateService;
use App\Support\RelatedNonConformities;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ComplaintController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess, private readonly ComplaintQuery $complaints) {}

    public function index(ComplaintFilterRequest $request): Response
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validated();
        $query = $this->complaints->query($labId, $filters);

        return Inertia::render('Complaints/Index', [
            'complaints' => (clone $query)->with(['customer:id,name', 'assignedTo:id,name'])
                ->orderByRaw('coalesce(received_at, created_at) desc')->orderByDesc('id')->paginate(15)->withQueryString()
                ->through(fn (Complaint $complaint): array => $this->complaints->card($complaint)),
            'board' => $this->complaints->board($query),
            'filters' => $filters,
            // The counters choose the scope, so they keep counting what the other filters let through.
            'stats' => $this->complaints->stats($this->complaints->query($labId, Arr::except($filters, ['scope']))),
            'performance' => $this->complaints->performance($labId),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('add_occurrences'), 403);

        return Inertia::render('Complaints/Create', [
            'team' => $this->team($this->laboratoryAccess->activeLabId()),
        ]);
    }

    public function store(StoreComplaintRequest $request, NotificationTemplateService $templates): RedirectResponse
    {
        $labId = $this->laboratoryAccess->activeLabId();

        $complaint = DB::transaction(function () use ($request, $labId): Complaint {
            $validated = $request->validated();
            $complaint = Complaint::query()->create([
                ...$validated,
                'lab_id' => $labId,
                'status' => 'open',
                'received_at' => $validated['received_at'] ?? now(),
            ]);
            $complaint->update(['reference' => 'CMP-'.now()->format('Y').'-'.str_pad((string) $complaint->id, 6, '0', STR_PAD_LEFT)]);

            activity()->causedBy($request->user())->performedOn($complaint)->withProperties([
                'complaint_reference' => $complaint->reference,
                'status' => $complaint->status,
                'owner' => $complaint->assignedTo?->name,
            ])->log('Registou uma reclamação ISO 17025');

            return $complaint;
        });

        $targets = User::role('admin')->whereIn('id', DB::table('lab_user')->where('lab_id', $labId)->select('user_id'))->get()
            ->merge($complaint->assignedTo ? collect([$complaint->assignedTo]) : collect())
            ->unique('id');

        if ($targets->isNotEmpty()) {
            $templates->notify($targets, 'quality.complaint.created', [
                'lab_id' => $labId,
                'document_number' => $complaint->reference,
                'severity' => $complaint->severity,
                'document_url' => route('complaints.show', $complaint),
            ]);
        }

        return redirect()->route('complaints.show', $complaint)->with('success', 'Reclamação registada com sucesso.');
    }

    public function show(Request $request, Complaint $complaint, RelatedNonConformities $related): Response
    {
        abort_unless((int) $complaint->lab_id === $this->laboratoryAccess->activeLabId(), 404);
        abort_unless($request->user()->can('view_occurrences'), 403);

        $complaint->load(['customer:id,name', 'warehouse:id,name,address', 'assignedTo:id,name']);

        return Inertia::render('Complaints/Show', [
            'complaint' => [
                ...$this->complaints->card($complaint),
                ...$complaint->only(['description', 'confidentiality_level', 'reported_by_email', 'customer_id', 'root_cause', 'corrective_action', 'follow_up_notes']),
                'warehouse' => $complaint->warehouse?->name ?? $complaint->warehouse?->address,
                'acknowledged_at' => $complaint->acknowledged_at?->toIso8601String(),
            ],
            'agent' => AgentRequest::agentOf($complaint),
            'revision' => $complaint->revision(),
            'history' => $this->complaints->history($complaint),
            'nonConformities' => $related->mentioning((int) $complaint->lab_id, $complaint->reference),
            'team' => $this->team($complaint->lab_id),
        ]);
    }

    public function update(UpdateComplaintRequest $request, Complaint $complaint, UpdateComplaint $update): RedirectResponse
    {
        $update->execute($request->user(), $complaint, $request->validated());

        return redirect()->back()->with('success', 'Reclamação actualizada com sucesso.');
    }

    /** @return Collection<int, User> */
    private function team(int $labId): Collection
    {
        return app(LaboratoryWorkflowOwnership::class)->eligibleUsers($labId)->orderBy('name')->get(['users.id', 'name']);
    }
}
