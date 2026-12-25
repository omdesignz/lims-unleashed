<?php

namespace App\Http\Controllers;

use App\Models\ControlChart;
use App\Models\Result;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Services\CalibrationQualityLinks;
use App\Services\ControlChartSignals;
use App\Services\EnvironmentalImpacts;
use App\Services\InternalQualityControlQueue;
use App\Services\InternalQualityControlReview;
use App\Services\ManagementReviewDecisions;
use App\Services\ProficiencyImpacts;
use App\Services\RawMaterialControl;
use App\Services\ReagentQualityControl;
use App\Services\SampleLaboratoryAccess;
use App\Support\PdfResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

class InternalQualityControlController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly InternalQualityControlQueue $queue,
        private readonly InternalQualityControlReview $review,
    ) {}

    public function __invoke(Request $request, ControlChartSignals $signals): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', 'in:open,pending,held,closed,all,deviations'],
            'discipline' => ['nullable', Rule::in(InternalQualityControlQueue::DISCIPLINES)],
            'sample' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $stage = $filters['stage'] ?? 'open';
        $base = $this->access->samples()->internalRawMaterialQualityControl();
        $products = $this->review->ownedProductIds($this->access->activeLabId());
        $matches = clone $base;
        if (filled($filters['search'] ?? null)) {
            $pattern = '%'.addcslashes($filters['search'], '%_\\').'%';
            $matches->where(function (Builder $query) use ($pattern, $products): void {
                $query->whereLike('name', $pattern)->orWhereLike('code', $pattern)
                    ->orWhere(fn (Builder $linked) => $linked->whereIn('collection_product_id', $products)
                        ->where(fn (Builder $entry) => $entry
                            ->whereHas('collectionProduct.code', fn (Builder $codes) => $codes->whereLike('code', $pattern))
                            ->orWhereHas('collectionProduct.product', fn (Builder $items) => $items->whereLike('name', $pattern))));
                foreach (['lot', 'batch', 'supplier_name', 'product_name'] as $field) {
                    $query->orWhereLike("client_submitted_info->{$field}", $pattern);
                }
            });
        }
        if (filled($filters['discipline'] ?? null)) {
            $matches->where('client_submitted_info->analysis_discipline', $filters['discipline']);
        }
        $pending = VAPNonConformity::query()->whereColumn('qc_sample_entry_id', 'sample_entries.id')
            ->whereColumn('v_non_conformities.lab_id', 'sample_entries.lab_id')->whereNull('verified_at');
        $counts = $this->queue->totals($matches);
        $trace = CalibrationQualityLinks::pendingForQueue();
        $reagents = ReagentQualityControl::pendingForQueue();
        $environment = EnvironmentalImpacts::pendingForQueue();
        $proficiency = ProficiencyImpacts::pendingForQueue();
        $withDeviations = (clone $matches)->where(fn (Builder $q) => $q
            ->whereExists((clone $pending)->select('id')->toBase())
            ->orWhereExists((clone $reagents)->select('rc.id'))
            ->orWhereExists((clone $trace)->select('ti.issue_id'))
            ->orWhereExists((clone $environment)->select('i.id'))
            ->orWhereExists((clone $proficiency)->select('i.id')));
        $counts['deviations'] = (clone $withDeviations)->count();
        $total = $stage === 'all' ? $counts['total'] : $counts[$stage];
        $perPage = 10;
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($total / $perPage)));
        $samples = ($stage === 'deviations' ? $withDeviations : $this->queue->filter($matches, $stage))
            ->select('sample_entries.*')->selectSub($pending->selectRaw('count(*)'), 'pending_deviations')
            ->selectSub($trace->selectRaw('count(*)'), 'pending_traceability')
            ->selectSub($reagents->selectRaw('count(*)'), 'pending_reagents')
            ->selectSub($environment->selectRaw('count(*)'), 'pending_environmental')
            ->selectSub($proficiency->selectRaw('count(*)'), 'pending_proficiency')
            ->with([
                'collectionProduct' => fn (BelongsTo $relation) => $relation->select(['id', 'product_id'])->whereIn('id', $products),
                'collectionProduct.samples.results:id,sample_id,profile_id,parameter_id,inserted_date,verified_date,approved_date,approved_value,requested_counter_analysis',
                'collectionProduct.samples.results.counter_analysis:id,result_id,status',
            ])
            ->when($stage === 'open', fn (Builder $query) => $query->orderByRaw("case when qc_recheck_required_at is not null then -1 when client_submitted_info->'qc_release'->>'decision' in ('quarantined', 'investigation_required') then 0 else 1 end"))
            ->orderBy('received_at', in_array($stage, ['all', 'closed'], true) ? 'desc' : 'asc')->orderBy('id')
            ->paginate($perPage, page: $page, total: $total);
        $selected = isset($filters['sample']) ? ($samples->getCollection()->find($filters['sample']) ?? $base->findOrFail($filters['sample'])) : $samples->first();
        $user = $request->user();
        $acting = ! $request->session()->has('impersonate');
        $canViewCharts = $user->hasRole('admin') || $user->can('view_'.ControlChart::MENU_NAME);

        return Inertia::render('VAPSamples/InternalQualityControl', [
            'filters' => ['stage' => $stage, ...Arr::only($filters, ['search', 'discipline'])],
            'counts' => Arr::only($counts, ['open', 'held', 'pending', 'closed', 'total', 'deviations']),
            'samples' => $samples->through(fn (VAPSampleEntry $entry): array => [...$this->summary($entry), 'pending_deviations' => (int) $entry->pending_deviations, 'pending_traceability' => (int) $entry->pending_traceability, 'pending_environmental' => (int) $entry->pending_environmental, 'pending_proficiency' => (int) $entry->pending_proficiency, 'pending_reagents' => (int) $entry->pending_reagents, 'progress' => $this->progress($entry)]),
            'selected' => $selected ? [...$this->detail($selected), 'stock' => RawMaterialControl::stock($selected, $user)] : null,
            'awaitingLots' => fn (): array => RawMaterialControl::waiting($this->access->activeLabId(), $user),
            'reviewDecisions' => fn () => app(ManagementReviewDecisions::class)->forSource($user, $this->access->activeLabId(), 'qc_entry', $selected ? [$selected->id] : []),
            'chartOverview' => $canViewCharts ? fn (): array => $signals->overview($this->access->activeLabId()) : null,
            'permissions' => [
                'add' => $acting && $user->can('add_samples'),
                'decide' => $acting && $user->can('edit_samples'),
                'charts' => $canViewCharts,
                'deviations' => $user->can('view_occurrences'),
                'analysis' => $user->can('edit_analysis') && $user->canAny(['add_results', 'insert_results', 'verify_results', 'approve_results']),
                'counter' => $user->can('view_counter_analysis'),
            ],
            'flash' => $request->session()->only(['message', 'type']),
        ]);
    }

    /** Short, authenticated address for the QR code on the internal record. */
    public function open(VAPSampleEntry $sampleEntry): RedirectResponse
    {
        abort_unless($this->review->appliesTo($sampleEntry), 404);

        return to_route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $sampleEntry->id]);
    }

    public function record(VAPSampleEntry $sampleEntry): HttpResponse
    {
        abort_unless($this->review->appliesTo($sampleEntry), 404);
        $record = $this->detail($sampleEntry);
        $pdf = PDF::loadView('PDFs.internal-quality-control', [
            'record' => $record,
            'laboratory' => $sampleEntry->lab->name,
            'issuedAt' => now(),
        ]);

        return PdfResponse::download($pdf, 'cq-interno-'.$sampleEntry->id.'-'.now()->format('Ymd-His').'.pdf')
            ->header('Cache-Control', 'no-store, private');
    }

    /** @return array{approved:int,total:int,stage:string} */
    private function progress(VAPSampleEntry $entry): array
    {
        $samples = $entry->collectionProduct?->samples ?? collect();
        $results = $samples->flatMap(fn ($sample) => $sample->results);
        $issued = $this->review->issuedChecks($entry);
        $observed = $results->map(fn (Result $result): string => $result->profile_id.':'.$result->parameter_id);
        $total = $results->count() + $issued->except($observed->all())->count();
        $approved = $results->filter(fn (Result $result): bool => filled($result->approved_date) && filled($result->approved_value))->count();
        $stage = match (true) {
            $samples->isEmpty() => 'no_analysis',
            $results->contains(fn (Result $result): bool => $result->requested_counter_analysis || ($result->counter_analysis && ! $result->counter_analysis->status)) => 'counter',
            ! $total || $results->whereNotNull('inserted_date')->count() < $total => 'insertion',
            $results->whereNotNull('verified_date')->count() < $total => 'verification',
            $approved < $total => 'approval',
            default => 'approved',
        };

        return ['approved' => $approved, 'total' => $total, 'stage' => $stage];
    }

    /** @return array<string, mixed> */
    private function summary(VAPSampleEntry $entry, bool $evidenceChanged = false): array
    {
        $info = $entry->client_submitted_info ?? [];

        return [
            ...$entry->only(['id', 'code', 'name', 'status', 'retention_status']),
            ...Arr::only($info, ['lot', 'batch', 'supplier_name', 'product_name', 'analysis_discipline', 'quality_control_purpose']),
            'received_at' => $entry->received_at?->toIso8601String(),
            'decision' => $entry->qualityControlDecision($evidenceChanged) ?: 'pending',
        ];
    }

    /** @return array<string, mixed> */
    private function detail(VAPSampleEntry $entry): array
    {
        $inspection = $this->review->inspect($entry, auth()->user());

        return [
            ...$this->summary($entry, $inspection['gate']['evidence_changed']),
            'gate' => $inspection['gate'],
            'analyses' => $inspection['analyses'],
            'department' => $entry->department?->name,
            'product_name' => $entry->collectionProduct?->product?->name ?: data_get($entry->client_submitted_info, 'product_name'),
            'matrix' => data_get($entry->client_submitted_info, 'matrix_description'),
            'lab_code' => $entry->collectionProduct?->code?->code,
        ];
    }
}
