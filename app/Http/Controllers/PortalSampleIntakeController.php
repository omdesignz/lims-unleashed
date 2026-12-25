<?php

namespace App\Http\Controllers;

use App\Http\Requests\VAP\ApprovePortalSamplesRequest;
use App\Http\Requests\VAP\ReceivePortalSamplesRequest;
use App\Http\Requests\VAP\ScanSampleLabelRequest;
use App\Models\Department;
use App\Models\Profile;
use App\Models\VAPSampleEntry;
use App\Services\AnalysisCatalogue;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\PortalSampleIntake;
use App\Services\SampleLaboratoryAccess;
use App\Support\PersonnelQualificationGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PortalSampleIntakeController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly PortalSampleIntake $intake,
    ) {}

    public function scanner(Request $request): Response
    {
        abort_if($request->session()->has('impersonate'), 403);

        $request->validate(['request_id' => ['nullable', 'integer', 'min:1']]);
        $ticket = $request->filled('request_id')
            ? $this->intake->find($this->access->activeLabId(), $request->integer('request_id')) : null;

        return Inertia::render('VAPSamples/Scan', [
            'selectedRequest' => $ticket?->only('id', 'reference'),
            'sampleTypes' => ReceivePortalSamplesRequest::TYPES,
        ]);
    }

    public function lookup(ScanSampleLabelRequest $request): JsonResponse
    {
        $scan = $this->intake->scan($this->access->activeLabId(), $request->user(), $request->validated('code'));

        return response()->json($scan)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $id, PersonnelQualificationGate $qualifications, AnalysisCatalogue $catalogue): Response
    {
        $request->validate(['product_id' => ['nullable', 'integer', 'min:1']]);
        $lab = $this->access->activeLabId();
        $ticket = $this->intake->find($lab, $id);
        $details = collect($ticket->extra_data);
        $productId = $details->get('product_id') ?: ($request->integer('product_id') ?: data_get($details, 'intake_approval.scope.product_id'));
        $profiles = $details->get('requested_profiles', []);
        $review = null;
        $blocker = null;
        if ($productId) {
            try {
                $review = $this->intake->review($ticket, (int) $productId);
            } catch (ValidationException $exception) {
                $blocker = collect($exception->errors())->flatten()->first();
            }
        }

        $department = $review['scope']['department_id'] ?? null;
        $canReview = $department && ! $request->session()->has('impersonate')
            && $qualifications->allows($request->user(), 'sample_intake_validation', $department, $lab);

        $canContact = $request->user()->can('view_customer_requests');
        $canRequestCorrection = $canContact && $request->user()->can('edit_customer_requests') && ! $request->session()->has('impersonate')
            && $ticket->canReviseAnalysis() && ! $ticket->pendingCorrection();

        return Inertia::render('VAPSamples/Review', [
            'ticket' => [
                ...$ticket->only(['id', 'reference', 'title', 'description', 'priority', 'submitted_at']),
                'status' => $ticket->portal_status, 'preferred_date' => $ticket->preferred_date?->format('Y-m-d'),
                'customer' => $ticket->customer->name, 'site' => $ticket->warehouse->name ?: $ticket->warehouse->address,
                'details' => $ticket->serviceDetails(), 'notes' => $details->get('notes'),
                'progress' => $ticket->intakeProgress(),
                'version' => $ticket->analysisVersion(), 'revised_at' => $details->get('revised_at'),
                'profile_names' => Profile::query()->whereKey($profiles)->pluck('name'),
                'rows' => $ticket->intakeRows(),
                'previous_scope' => data_get($details, 'intake_approval.scope') ?? $details->get('submitted_scope'),
            ],
            'review' => $review, 'blocker' => $blocker, 'qualified' => $canReview,
            'department' => $department ? Department::query()->whereKey($department)->value('name') : null,
            'productId' => $productId ? (int) $productId : null,
            'productOptions' => $details->get('product_id') ? null : $catalogue->products()
                ->when($details->get('matrix_id'), fn (Builder $query, int $id): Builder => $query->where('matrix_id', $id))
                ->whereHas('matrix', fn (Builder $query): Builder => $query->whereHas('profiles',
                    fn (Builder $profilesQuery): Builder => $profilesQuery->whereKey($profiles)->has('activeParameters')->has('type.department'),
                    '>=', count($profiles)))
                ->orderBy('name')->get(['id', 'name']),
            'sampleTypes' => ReceivePortalSamplesRequest::TYPES,
            'canContact' => $canContact,
            'canViewProfiles' => $request->user()->can('view_profiles'),
            'correctionRevision' => $canRequestCorrection ? $ticket->analysisRevision() : null,
            'feedback' => $canContact ? $ticket->pendingCorrection() : null,
            'entries' => VAPSampleEntry::query()->forCustomerRequest($ticket)
                ->orderBy('id')->get(['id', 'name', 'code', 'received_at']),
        ]);
    }

    public function approve(ApprovePortalSamplesRequest $request, int $id, LaboratoryWorkflowMutationAccess $access): RedirectResponse
    {
        DB::transaction(function () use ($request, $id, $access): void {
            $lab = $this->access->activeLabId();
            $operator = $access->operator($request->user()->id, $lab, 'add_samples');
            $this->intake->approve($this->intake->find($lab, $id, true), $operator, $request->validated());
        });

        Inertia::flash('intake', [
            'id' => $id,
            'title' => 'Pedido aprovado', 'message' => 'O cliente já pode imprimir as etiquetas QR. Leia cada etiqueta à chegada da amostra.',
        ]);

        return to_route('vap_samples.review', $id);
    }
}
