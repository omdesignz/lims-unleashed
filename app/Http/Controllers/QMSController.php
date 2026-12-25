<?php

namespace App\Http\Controllers;

use App\Models\CompetencePlan;
use App\Models\Complaint;
use App\Models\InventorySupplierAssessment;
use App\Models\ManagementReview;
use App\Models\PersonnelQualification;
use App\Models\VAPFile;
use App\Models\VAPNonConformity;
use App\Services\LaboratoryGuide;
use App\Services\SampleLaboratoryAccess;
use App\Support\EnvironmentalMonitoring;
use App\Support\QualityAgenda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QMSController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function index(Request $request, LaboratoryGuide $guide, QualityAgenda $agenda, EnvironmentalMonitoring $monitoring): Response
    {
        $labId = $this->access->activeLabId();
        $plans = CompetencePlan::query()->visibleTo($request->user(), $labId)
            ->whereNotNull('qualification_id')->pluck('id', 'qualification_id');
        $qualificationMonitoring = PersonnelQualification::query()
            ->where('lab_id', $labId)
            ->when(! $request->user()->can('view_users'), fn (Builder $query) => $query->where('user_id', $request->user()->id))
            ->with(['user:id,name', 'department:id,name', 'qualifiedBy:id,name'])
            ->where('is_active', true)
            ->orderBy('authorized_until')
            ->orderBy('id')
            ->get()
            ->map(fn (PersonnelQualification $qualification): array => [
                ...$qualification->toMonitoringArray(),
                'plan_id' => $plans[$qualification->id] ?? null,
                'activity' => CompetencePlan::ACTIVITIES[$qualification->capability] ?? $qualification->capability,
                'user' => [
                    'id' => $qualification->user?->id,
                    'name' => $qualification->user?->name,
                ],
            ]);

        $expiringQualifications = $qualificationMonitoring
            ->whereIn('monitoring_status', ['expired', 'expiring_critical', 'expiring_soon'])
            ->sortBy([['days_until_expiry', 'asc'], ['authorized_until', 'asc']]);

        $followUpQueue = $qualificationMonitoring
            ->whereIn('follow_up_state', ['overdue', 'due_soon', 'scheduled'])
            ->sortBy([['follow_up_due_at', 'asc'], ['authorized_until', 'asc']]);

        $renewalReadyQualifications = $qualificationMonitoring
            ->whereIn('renewal_readiness', ['ready_for_review', 'training_pending', 'missing_evidence']);

        $documents = VAPFile::query()->visibleTo($request->user())
            ->where('lab_id', $labId)
            ->where('type', 'file')
            ->where('archived', false)
            ->whereNull('obsolete_at');
        $reviewBefore = today()->addDays(46);
        $dueDocumentReviewQuery = $documents
            ->with(['owner:id,name', 'versions'])
            ->where(fn (Builder $query) => $query->dueForReview($reviewBefore)
                ->orWhere(fn (Builder $legacy) => $legacy->doesntHave('versions')->where('review_due_at', '<', $reviewBefore)))
            ->orderByReviewDeadline()->orderBy('id');
        $dueDocumentReviews = (clone $dueDocumentReviewQuery)
            ->limit(12)
            ->get(['id', 'name', 'owner_id', 'review_due_at', 'status'])
            ->map(function (VAPFile $file): array {
                $issued = $file->versionInForce();
                $owner = data_get($issued?->issue, 'owner', $file->owner?->name);

                return [
                    'id' => $file->id, 'name' => $issued?->issue['name'] ?? $file->name,
                    'status' => $issued ? 'effective' : $file->status, 'owner' => $owner ? ['id' => data_get($issued?->issue, 'owner_id', $file->owner_id), 'name' => $owner] : null,
                    'review_due_at' => ($issued?->review_due_at ?? $file->review_due_at)?->toDateString(),
                ];
            });

        $dueSupplierAssessmentQuery = InventorySupplierAssessment::current($labId)
            ->when(! $request->user()->can('view_isuppliers'), fn ($q) => $q->whereRaw('false'))
            ->whereHas('supplier')
            ->with(['supplier:id,name', 'department:id,name'])
            ->where('next_review_at', '<', $reviewBefore)
            ->orderBy('next_review_at')->orderBy('id');
        $dueSupplierAssessments = (clone $dueSupplierAssessmentQuery)
            ->limit(12)
            ->get();

        $receivingNonConformityQuery = VAPNonConformity::query()
            ->where('lab_id', $labId)
            ->with(['department:id,name', 'reportedByUser:id,name'])
            ->when(! $request->user()->can('view_occurrences'), fn ($q) => $q->whereRaw('false'))
            ->where(fn (Builder $q) => $q->where('occurrence_area', 'procurement_receipt')
                ->orWhereIn('supplier_link->kind', ['receipt', 'historical_receipt']))
            ->whereNotIn('status', ['closed', 'resolved'])
            ->latest('reported_at');
        $receivingNonConformities = (clone $receivingNonConformityQuery)
            ->limit(12)
            ->get(['id', 'department_id', 'reported_by_id', 'nc_number', 'title', 'status', 'severity', 'reported_at', 'batch_number']);

        $coverage = $guide->coverage($labId);

        return Inertia::render('QMS/Index', [
            'coverage' => $coverage,
            'today' => today()->toDateString(),
            ...$agenda->workspace($request->user(), $labId),
            'summary' => [
                'open_complaints' => Complaint::query()->where('lab_id', $labId)->where('status', '!=', 'closed')->count(),
                'open_non_conformities' => VAPNonConformity::query()->where('lab_id', $labId)->whereNotIn('status', ['closed', 'resolved'])->count(),
                'scheduled_management_reviews' => ManagementReview::query()->where('lab_id', $labId)->whereDate('review_date', '>=', now()->toDateString())->count(),
                'expiring_qualifications' => $expiringQualifications->count(),
                'expired_qualifications' => $qualificationMonitoring->where('monitoring_status', 'expired')->count(),
                'renewal_ready_qualifications' => $qualificationMonitoring->where('renewal_readiness', 'ready_for_review')->count(),
                'qualifications_missing_evidence' => $qualificationMonitoring->where('renewal_readiness', 'missing_evidence')->count(),
                'qualification_followups_due' => $qualificationMonitoring->whereIn('follow_up_state', ['overdue', 'due_soon'])->count(),
                'responsibility_assignments' => $coverage['responsibility_assignments'],
                'uncertainty_sources' => $coverage['uncertainty_sources'],
                'supplier_assessments_due' => $dueSupplierAssessmentQuery->count(),
                'suppliers_high_risk' => $request->user()->can('view_isuppliers') ? InventorySupplierAssessment::current($labId)->whereHas('supplier')->whereIn('risk_level', ['high', 'critical'])->count() : 0,
                'receiving_non_conformities_open' => $receivingNonConformityQuery->count(),
                'documents_due_review' => $dueDocumentReviewQuery->count(),
                ...($request->user()->can('view_temperatures') ? $monitoring->overview($labId) : []),
            ],
            'expiringQualifications' => $expiringQualifications->take(12)->values(),
            'qualificationFollowUps' => $followUpQueue->take(12)->values(),
            'renewalReadyQualifications' => $renewalReadyQualifications->take(12)->values(),
            'dueSupplierAssessments' => $dueSupplierAssessments,
            'receivingNonConformities' => $receivingNonConformities,
            'dueDocumentReviews' => $dueDocumentReviews,
        ]);
    }
}
