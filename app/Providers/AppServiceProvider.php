<?php

namespace App\Providers;

use App\Jobs\ProcessNotificationOutbox;
use App\Models\Analysis;
use App\Models\AuditCheck;
use App\Models\CalibrationCertificate;
use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\CollectionProduct;
use App\Models\CompetencePlan;
use App\Models\Complaint;
use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\CounterAnalysis;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\CustomerRequest;
use App\Models\Department;
use App\Models\DirectCollection;
use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\EnvironmentalPlan;
use App\Models\EquipmentControl;
use App\Models\ExportCertificate;
use App\Models\ExportCertificateItem;
use App\Models\ImportCertificate;
use App\Models\ImportCertificateItem;
use App\Models\IntegrationConnector;
use App\Models\IntegrationDelivery;
use App\Models\IntegrationMapping;
use App\Models\IntegrationTransmission;
use App\Models\InternalAudit;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventorySupplierAssessment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceReceipt;
use App\Models\LabCode;
use App\Models\MaintenanceTask;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\Matrix;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\Occurrence;
use App\Models\PackagingCategory;
use App\Models\PaidService;
use App\Models\Parameter;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyPlan;
use App\Models\ProficiencyTest;
use App\Models\Profile;
use App\Models\ProgrammedCollection;
use App\Models\QualityCertificate;
use App\Models\QualityCertificateRevision;
use App\Models\QualityImprovement;
use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\QualityRisk;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Rating;
use App\Models\ReagentConsumption;
use App\Models\Receipt;
use App\Models\ReferenceMaterialCertificate;
use App\Models\ResponsibilityMatrixEntry;
use App\Models\Result;
use App\Models\Sample;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPProposal;
use App\Models\VAPProposalItem;
use App\Models\VAPProposalTemplate;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Models\Worksheet;
use App\Notifications\InboxChannel;
use App\Observers\InternalQualityControlObserver;
use App\Observers\OperationalModelObserver;
use App\Services\FinancialDocumentAssembly;
use App\Services\LaboratoryApprovalChain;
use App\Services\ProposalActivityAccess;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentSession;
use App\Support\Agents\StaffRoute;
use App\Support\ChromePdfSupport;
use HeadlessChromium\BrowserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Vite as FoundationVite;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use ReflectionClass;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->resolving(SendQueuedNotifications::class, static function (SendQueuedNotifications $job): void {
            // Only the outbox shares the business transaction. Mail keeps its own dispatch policy.
            if ($job->channels === [InboxChannel::class]) {
                $job->beforeCommit();
            }
        });

        $this->app->scoped(FinancialDocumentAssembly::class);
        $this->app->scoped(LaboratoryApprovalChain::class);
        $this->app->scoped(AgentSession::class);
        $this->app->scoped(StaffRoute::class);
        $this->app->bind(ChromePdfSupport::class, static function (): ChromePdfSupport {
            $binary = config('laravel-pdf.chrome.chrome_binary');

            return new ChromePdfSupport(class_exists(BrowserFactory::class), is_string($binary) && $binary !== '' ? $binary : null);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Queue::looping(ProcessNotificationOutbox::wake(...));

        // An access made for an agent opens the agents' address and nothing else, and that address takes no other access.
        Sanctum::authenticateAccessTokensUsing(static fn (PersonalAccessToken $token, bool $valid): bool => $valid
            && AgentAccess::isAgent($token) === request()->is(AgentAccess::PATH));

        Activity::addGlobalScope('proposal_laboratory', function (Builder $query): void {
            ProposalActivityAccess::constrain($query->getQuery());
        });
        $activityModel = config('activitylog.activity_model', Activity::class);
        if ($activityModel !== Activity::class) {
            $activityModel::addGlobalScope('financial_laboratory', function (Builder $query): void {
                ProposalActivityAccess::constrainStaffAccounts($query->getQuery());
                ProposalActivityAccess::constrainMemberships($query->getQuery());
                ProposalActivityAccess::constrainFinancialDocuments($query->getQuery());
                ProposalActivityAccess::constrainInventoryWarehouses($query->getQuery());
                ProposalActivityAccess::constrainInventoryItems($query->getQuery());
            });
        }

        if ($this->app->environment('local')) {
            $this->flushCachedViteManifest();
        }

        Relation::enforceMorphMap([
            'laboratory' => VAPLab::class,
            'programmed' => ProgrammedCollection::class,
            'direct' => DirectCollection::class,
            'analysis' => Analysis::class,
            'user' => User::class,
            'counteranalysis' => CounterAnalysis::class,
            'collectionproduct' => CollectionProduct::class,
            'complaint' => Complaint::class,
            'rating' => Rating::class,
            'labcode' => LabCode::class,
            'sample' => Sample::class,
            'department' => Department::class,
            'profile' => Profile::class,
            'result' => Result::class,
            'invoice' => Invoice::class,
            'invoice_item' => InvoiceItem::class,
            'quote' => Quote::class,
            'quote_item' => QuoteItem::class,
            'import_certificate' => ImportCertificate::class,
            'import_certificate_item' => ImportCertificateItem::class,
            'export_certificate' => ExportCertificate::class,
            'export_certificate_item' => ExportCertificateItem::class,
            'credit_note' => CreditNote::class,
            'credit_note_item' => CreditNoteItem::class,
            'receipt' => Receipt::class,
            'proposal' => VAPProposal::class,
            'proposal_item' => VAPProposalItem::class,
            'proposal_template' => VAPProposalTemplate::class,
            'receipt_item' => InvoiceReceipt::class,
            'quality_certificate' => QualityCertificate::class,
            'parameter' => Parameter::class,
            'warehouse' => Warehouse::class,
            'matrix' => Matrix::class,
            'order' => InventoryOrder::class,
            'customer_request' => CustomerRequest::class,
            'sample_entry' => VAPSampleEntry::class,
            'maintenance_task' => MaintenanceTask::class,
            'management_review' => ManagementReview::class,
            'management_review_decision' => ManagementReviewDecision::class,
            'environmental_condition' => EnvironmentalCondition::class,
            'environmental_plan' => EnvironmentalPlan::class,
            'calibration_trace_issue' => CalibrationTraceIssue::class,
            'environmental_deviation' => EnvironmentalDeviation::class,
            'responsibility_matrix_entry' => ResponsibilityMatrixEntry::class,
            'proficiency_test' => ProficiencyTest::class,
            'proficiency_plan' => ProficiencyPlan::class,
            'proficiency_finding' => ProficiencyFinding::class,
            'internal_audit' => InternalAudit::class,
            'audit_check' => AuditCheck::class,
            'quality_risk' => QualityRisk::class,
            'equipment_control' => EquipmentControl::class,
            'competence_plan' => CompetencePlan::class,
            'quality_improvement' => QualityImprovement::class,
            'quality_objective' => QualityObjective::class,
            'quality_objective_measurement' => QualityObjectiveMeasurement::class,
            'method_validation' => MethodValidation::class,
            'method_validation_study' => MethodValidationStudy::class,
            'uncertainty_budget' => UncertaintyBudget::class,
            'uncertainty_source' => UncertaintySource::class,
            'occurrence' => Occurrence::class,
            'packaging_category' => PackagingCategory::class,
            'inventoryitem' => InventoryItem::class,
            'inventory_warehouse' => InventoryItemWarehouse::class,
            'integration_connector' => IntegrationConnector::class,
            'integration_delivery' => IntegrationDelivery::class,
            'integration_mapping' => IntegrationMapping::class,
            'integration_transmission' => IntegrationTransmission::class,
            'vap_file' => VAPFile::class,
            'vap_non_conformity' => VAPNonConformity::class,
            'control_chart' => ControlChart::class,
            'control_chart_point' => ControlChartPoint::class,
            'calibration_certificate' => CalibrationCertificate::class,
            'calibration_instrument' => CalibrationInstrument::class,
            'calibration_job' => CalibrationJob::class,
            'calibration_procedure' => CalibrationProcedure::class,
            'calibration_standard' => CalibrationStandard::class,
            'inventory_supplier_assessment' => InventorySupplierAssessment::class,
            'reference_material_certificate' => ReferenceMaterialCertificate::class,
            'calibration_standard_certificate' => CalibrationStandardCertificate::class,
            'reagent_consumption' => ReagentConsumption::class,
            'quality_certificate_revision' => QualityCertificateRevision::class,
            'paid_service' => PaidService::class,
            'worksheet' => Worksheet::class,
            // Older commercial lines use full names. Keep the short aliases first for new writes.
            Matrix::class => Matrix::class,
            Parameter::class => Parameter::class,
            // Passkeys are stored under the full name of the account that owns them.
            User::class => User::class,
            Warehouse::class => Warehouse::class,
        ]);

        foreach ([Analysis::class, CollectionProduct::class, CounterAnalysis::class, LabCode::class, Result::class, Sample::class] as $model) {
            $model::observe(InternalQualityControlObserver::class);
        }

        foreach ([Invoice::class, Quote::class, CreditNote::class, Receipt::class, ImportCertificate::class, ExportCertificate::class, QualityCertificate::class] as $model) {
            $model::observe(OperationalModelObserver::class);
        }
    }

    protected function flushCachedViteManifest(): void
    {
        static $reflection = null;

        if ($reflection === null) {
            $reflection = new ReflectionClass(FoundationVite::class);
        }

        $property = $reflection->getProperty('manifests');
        $property->setAccessible(true);
        $property->setValue(null, []);
    }
}
