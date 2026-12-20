<?php

namespace App\Http\Controllers;

use App\Models\Complaint;
use App\Models\EnvironmentalCondition;
use App\Models\InventorySupplierAssessment;
use App\Models\ManagementReview;
use App\Models\PersonnelQualification;
use App\Models\VAPFile;
use App\Models\VAPNonConformity;
use App\Services\LaboratoryGuide;
use App\Services\SampleLaboratoryAccess;
use App\Support\QualityAgenda;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QMSController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function index(Request $request, LaboratoryGuide $guide, QualityAgenda $agenda): Response
    {
        $labId = $this->access->activeLabId();
        $qualificationMonitoring = PersonnelQualification::query()
            ->where('lab_id', $labId)
            ->with(['user:id,name', 'department:id,name', 'qualifiedBy:id,name'])
            ->where('is_active', true)
            ->orderBy('authorized_until')
            ->orderBy('id')
            ->get()
            ->map(fn (PersonnelQualification $qualification): array => [
                ...$qualification->toMonitoringArray(),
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

        $documents = VAPFile::query()
            ->where('lab_id', $labId)
            ->where('type', 'file')
            ->where('archived', false)
            ->whereNull('obsolete_at');
        $reviewBefore = today()->addDays(46);
        $dueDocumentReviewQuery = $documents
            ->with(['owner:id,name'])
            ->where('review_due_at', '<', $reviewBefore)
            ->orderBy('review_due_at')->orderBy('id');
        $dueDocumentReviews = (clone $dueDocumentReviewQuery)
            ->limit(12)
            ->get(['id', 'name', 'owner_id', 'review_due_at', 'status']);

        $dueSupplierAssessmentQuery = InventorySupplierAssessment::query()
            ->where('lab_id', $labId)
            ->with(['supplier:id,name', 'department:id,name'])
            ->where('next_review_at', '<', $reviewBefore)
            ->orderBy('next_review_at')->orderBy('id');
        $dueSupplierAssessments = (clone $dueSupplierAssessmentQuery)
            ->limit(12)
            ->get();

        $receivingNonConformityQuery = VAPNonConformity::query()
            ->where('lab_id', $labId)
            ->with(['department:id,name', 'reportedByUser:id,name'])
            ->where('occurrence_area', 'procurement_receipt')
            ->whereNotIn('status', ['closed', 'resolved'])
            ->latest('reported_at');
        $receivingNonConformities = (clone $receivingNonConformityQuery)
            ->limit(12)
            ->get(['id', 'department_id', 'reported_by_id', 'nc_number', 'title', 'status', 'severity', 'reported_at', 'batch_number']);

        $coverage = $guide->coverage($labId);

        return Inertia::render('QMS/Index', [
            'coverage' => $coverage,
            'today' => today()->toDateString(),
            'agenda' => $agenda->items($request->user(), $labId),
            'counts' => $agenda->counts($labId),
            'summary' => [
                'open_complaints' => Complaint::query()->where('lab_id', $labId)->whereNotIn('status', ['resolved', 'closed'])->count(),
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
                'suppliers_high_risk' => InventorySupplierAssessment::query()->where('lab_id', $labId)->whereIn('risk_level', ['high', 'critical'])->count(),
                'receiving_non_conformities_open' => $receivingNonConformityQuery->count(),
                'documents_due_review' => $dueDocumentReviewQuery->count(),
                'environmental_entries_today' => EnvironmentalCondition::query()->where('lab_id', $labId)->whereDate('recorded_at', today())->count(),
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
