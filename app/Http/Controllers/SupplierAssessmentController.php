<?php

namespace App\Http\Controllers;

use App\Actions\ManageSupplierAssessment;
use App\Http\Requests\SupplierActivityRequest;
use App\Http\Requests\SupplierAssessmentDecisionRequest;
use App\Http\Requests\SupplierAssessmentRequest;
use App\Http\Requests\SupplierCaseRequest;
use App\Models\Department;
use App\Models\InventoryItemSupplier;
use App\Models\InventorySupplierAssessment;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\NonConformityEvidence;
use App\Services\SampleLaboratoryAccess;
use App\Services\SupplierConnections;
use App\Services\SupplierMonitoring;
use App\Services\SupplierQualification;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupplierAssessmentController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly SupplierQualification $qualification,
        private readonly ManageSupplierAssessment $workflow,
        private readonly SupplierMonitoring $monitoring,
    ) {}

    private function lab(Request $request, ?InventorySupplierAssessment $assessment = null): int
    {
        abort_unless($request->user()->can('view_isuppliers'), 403);
        $lab = $this->laboratoryAccess->activeLabId();
        abort_if($assessment && $assessment->lab_id !== $lab, 404);

        return $lab;
    }

    /** @return array<string,mixed> */
    private function workspace(User $user, int $lab, ?int $supplier = null): array
    {
        $write = ! session()->has('impersonate');
        $edit = $write && $user->can('edit_isuppliers');
        $add = $write && $user->can('add_isuppliers');
        $people = ($edit || $add) ? $this->workflow->reviewers($lab) : collect();
        $cases = $write && $user->can('view_occurrences');

        return [
            'contextLabId' => $lab, 'today' => today()->toDateString(),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'people' => $people->map->only(['id', 'name']),
            'can' => [
                'actor' => $user->id, 'add' => $add, 'edit' => $edit, 'cancel' => $write && $user->can('delete_isuppliers'),
                'otherReviewer' => $people->contains(fn (User $other): bool => $user->id !== $other->id),
                'createCase' => $cases && $user->can('add_occurrences'),
                'link' => $cases && $edit && $user->can('edit_occurrences'),
                'orders' => $user->can('view_iorders'), 'services' => $user->can('view_maintenance_tasks'),
                'equipment' => $user->can('view_iequipments'), 'cases' => $user->can('view_occurrences'),
            ],
            'performance' => (object) $this->monitoring->metrics($lab, $supplier),
        ];
    }

    /** @return Collection<int,InventorySupplierAssessment> */
    private function records(int $lab, ?int $supplier = null): Collection
    {
        return InventorySupplierAssessment::where('lab_id', $lab)
            ->when($supplier, fn ($query) => $query->where('inventory_item_supplier_id', $supplier))
            ->with([
                'supplier' => fn ($query) => $query->withTrashed()->select(['id', 'name', 'address', 'deleted_at']),
                'department:id,name', 'assessedBy:id,name', 'owner:id,name', 'reviewer:id,name',
            ])->latest('assessment_date')->latest('id')->get();
    }

    /** @return array<string,mixed> */
    private function assessment(InventorySupplierAssessment $assessment, bool $detail = false): array
    {
        $row = [
            ...$assessment->toArray(), 'reference' => $assessment->reference(), 'revision' => $assessment->revision(),
            'assessment_date' => $assessment->assessment_date->toDateString(),
            'next_review_at' => $assessment->next_review_at?->toDateString(),
            'follow_up_due_at' => $assessment->follow_up_due_at?->toDateString(),
        ];
        if (! $detail) {
            return Arr::except($row, ['strengths', 'notes', 'gaps', 'evidence_reference', 'corrective_actions', 'hold_reason', 'review_note']);
        }

        return $row + [
            'history' => $assessment->history ?? [],
            'snapshot' => Arr::except($assessment->evidence_snapshot ?? [], ['previous', 'cases_version']),
        ];
    }

    public function index(Request $request): Response
    {
        $lab = $this->lab($request);

        return Inertia::render('SupplierAssessments/Index', [
            ...$this->workspace($request->user(), $lab),
            'assessments' => $this->records($lab)->map(fn (InventorySupplierAssessment $item): array => $this->assessment($item)),
            'suppliers' => $this->qualification->options($lab, $request->user()),
        ]);
    }

    public function show(Request $request, InventoryItemSupplier $supplier): Response
    {
        $lab = $this->lab($request);
        $records = $this->records($lab, $supplier->id);
        abort_if($supplier->trashed() && $records->isEmpty() && ! VAPNonConformity::where('lab_id', $lab)
            ->where('qualification_supplier_id', $supplier->id)->exists(), 404);
        $selected = $request->has('assessment') ? $request->integer('assessment') : null;
        abort_if($selected !== null && ! $records->contains('id', $selected), 404);
        $this->qualification->decorate(collect([$supplier]), $lab, $request->user());
        $current = $records->firstWhere('id', data_get($supplier->qualification, 'current.id'));

        $workspace = $this->workspace($request->user(), $lab, $supplier->id);
        $pending = $records->firstWhere('phase', 'pending');
        $metrics = ((array) $workspace['performance'])[$supplier->id];
        $issue = $pending ? $this->workflow->decisionIssue($pending, $supplier, $current, $metrics) : null;
        if ($pending && $workspace['can']['edit'] && ! $workspace['people']->contains('id', $pending->owner_id)) {
            $issue = 'O responsável perdeu o acesso. Devolva para indicar outra pessoa.';
        }

        return Inertia::render('SupplierAssessments/Show', [
            ...$workspace,
            'decisionIssue' => $issue,
            'awaitingCases' => $metrics['unresolved'] > 0 ? $this->workflow->awaitingCases($lab, $supplier->id) : [],
            'supplier' => $supplier, 'selected' => $selected,
            'revision' => SupplierConnections::revision($lab, $supplier, $current),
            'assessments' => $records->map(fn (InventorySupplierAssessment $item): array => $this->assessment($item, true)),
            'activity' => $this->monitoring->activity($lab, $supplier->id, $request->user()),
        ]);
    }

    public function activity(SupplierActivityRequest $request, InventoryItemSupplier $supplier): JsonResponse
    {
        return response()->json($this->monitoring->details(
            $this->lab($request), $supplier->id, $request->user(), $request->validated('metric'), $request->integer('page', 1)
        ));
    }

    public function store(SupplierAssessmentRequest $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(SupplierAssessmentRequest $request, InventorySupplierAssessment $supplierAssessment): RedirectResponse
    {
        return $this->save($request, $supplierAssessment);
    }

    private function save(SupplierAssessmentRequest $request, ?InventorySupplierAssessment $record = null): RedirectResponse
    {
        $saved = $this->workflow->save($request->user()->id, $this->lab($request, $record), $record?->id, $request->validated());

        return redirect(SupplierConnections::url($saved->inventory_item_supplier_id, $saved->id))
            ->with('success', $saved->phase === 'pending' ? 'Avaliação enviada para decisão.' : 'Rascunho guardado.');
    }

    public function review(SupplierAssessmentDecisionRequest $request, InventorySupplierAssessment $supplierAssessment): RedirectResponse
    {
        $this->workflow->transition($request->user()->id, $this->lab($request, $supplierAssessment), $supplierAssessment, $request->validated());

        return back()->with('success', 'Seguimento da avaliação registado.');
    }

    public function destroy(SupplierAssessmentDecisionRequest $request, InventorySupplierAssessment $supplierAssessment): RedirectResponse
    {
        $this->workflow->transition($request->user()->id, $this->lab($request, $supplierAssessment), $supplierAssessment,
            [...$request->validated(), 'operation' => 'cancel']);

        return back()->with('success', 'Preparação cancelada. O histórico foi conservado.');
    }

    public function cases(Request $request): JsonResponse
    {
        $lab = $this->lab($request);
        $actor = $request->user();
        abort_unless(! session()->has('impersonate') && $actor->can('edit_isuppliers')
            && $actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);
        $text = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'context_lab_id' => ['sometimes', 'integer', Rule::in([$lab])],
        ])['q'] ?? null;

        return response()->json(['data' => SupplierConnections::candidates($lab)
            ->when($text, fn ($query) => $query->where(fn ($q) => $q->whereLike('nc_number', '%'.$text.'%')->orWhereLike('title', '%'.$text.'%')))
            ->latest('reported_at')->latest('id')->limit(30)->get(['id', 'nc_number', 'title', 'severity', 'workflow_revision'])]);
    }

    public function link(SupplierCaseRequest $request, InventoryItemSupplier $supplier, SupplierConnections $connections): RedirectResponse
    {
        $connections->link($request->user()->id, $this->lab($request), $supplier->id, $request->validated());

        return back()->with('success', 'Não conformidade associada ao fornecedor.');
    }

    public function pdf(Request $request, InventorySupplierAssessment $supplierAssessment, GeneralSettings $settings): HttpResponse
    {
        $this->lab($request, $supplierAssessment);
        $supplierAssessment->load(['supplier' => fn ($q) => $q->withTrashed(), 'lab:id,name', 'assessedBy:id,name',
            'owner:id,name', 'reviewer:id,name', 'department:id,name']);
        $report = PDF::loadView('PDFs.supplier-qualification', [
            'assessment' => $supplierAssessment, 'settings' => $settings, 'laboratory' => $supplierAssessment->lab->name,
            'issued_by' => $request->user()->name, 'card' => $this->qualification->cards($supplierAssessment->lab_id, [$supplierAssessment->inventory_item_supplier_id])[$supplierAssessment->inventory_item_supplier_id],
        ], [], ['format' => 'A4']);

        return PdfResponse::download($report, $supplierAssessment->reference().'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function evidence(Request $request, InventorySupplierAssessment $supplierAssessment, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $this->lab($request, $supplierAssessment);

        return $files->download($supplierAssessment, collect($supplierAssessment->history)->pluck('files')->collapse(), $media);
    }
}
