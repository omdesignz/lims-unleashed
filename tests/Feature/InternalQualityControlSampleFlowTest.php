<?php

namespace Tests\Feature;

use App\Models\Analysis;
use App\Models\AnalysisCategory;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\PersonnelQualification;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\InternalQualityControlReview;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InternalQualityControlSampleFlowTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['user_id' => $this->admin->id, 'lab_id' => $this->lab->id]);
        $this->withSession(['active_lab_id' => $this->lab->id]);
        Notification::fake();
    }

    private function verifiedAdmin(): User
    {
        return $this->admin;
    }

    private function qualifyUser(User $user, Department $department): void
    {
        PersonnelQualification::query()->updateOrCreate(
            [
                'lab_id' => $this->lab->id,
                'user_id' => $user->id,
                'capability' => 'sample_intake_validation',
                'department_id' => $department->id,
            ],
            [
                'qualified_by_id' => $user->id,
                'authorized_from' => now()->subDay()->toDateString(),
                'authorized_until' => now()->addYear()->toDateString(),
                'training_completed_at' => now()->subDay()->toDateString(),
                'training_reference' => 'INTERNAL-QC-SAMPLE',
                'is_active' => true,
            ]
        );
    }

    public function test_decision_history_is_preserved_beyond_twenty_events_and_audited(): void
    {
        $history = array_map(fn ($index) => ['decision' => 'quarantined', 'notes' => "Earlier decision {$index}"], range(1, 20));
        $sample = VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'sample_type' => 'MATERIA_PRIMA',
            'client_submitted_info' => ['request_origin' => 'internal', 'qc_release_history' => $history]]);
        $this->actingAs($this->admin)->patch(route('vap_samples.samples.internal-quality-control-decision', $sample), [
            'revision' => app(InternalQualityControlReview::class)->inspect($sample->fresh())['gate']['revision'],
            'decision' => 'quarantined', 'notes' => 'Decision 21',
        ])->assertSessionHasNoErrors();
        $stored = $sample->fresh()->client_submitted_info['qc_release_history'];
        $this->assertCount(21, $stored);
        $this->assertSame($history[0], $stored[0]);
        $this->assertSame($this->admin->id, $stored[20]['decided_by_id']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'internal_quality_control', 'subject_id' => $sample->id, 'event' => 'decision_recorded']);
    }

    public function test_sample_entry_exposes_internal_raw_material_quality_control_path(): void
    {
        $this->actingAs($this->verifiedAdmin())
            ->get(route('vap_samples.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VAPSamples/Index')
                ->where('internalQualityControlPath.sample_type', 'MATERIA_PRIMA')
                ->where('internalQualityControlPath.request_origin', 'internal')
                ->where('internalQualityControlPath.requires_proposal', false)
                ->has('internalQualityControlPath.presets.microbiology')
                ->has('internalQualityControlPath.presets.chemistry')
                ->has('internalQualityControlPath.workflow')
            );
    }

    public function test_internal_raw_material_quality_control_sample_enters_normal_analysis_flow(): void
    {
        $user = $this->verifiedAdmin();
        $department = Department::factory()->create();
        $category = AnalysisCategory::query()->create([
            'name' => 'Internal QC category', 'code' => fake()->unique()->bothify('ICQ-######'),
            'department_id' => $department->id,
        ]);
        $matrix = Matrix::query()->create(['code' => fake()->unique()->bothify('ICQ-M-######')]);
        $profile = Profile::query()->create([
            'name' => 'Internal QC profile', 'code' => fake()->unique()->bothify('ICQ-P-######'),
            'category_id' => $category->id,
        ]);
        $matrix->profiles()->attach($profile->id);
        $parameter = Parameter::query()->create(['name' => 'Internal QC parameter', 'active' => true]);
        $profile->parameters()->attach($parameter->id);
        $product = Product::query()->create(['name' => 'Internal QC product', 'matrix_id' => $matrix->id]);
        $customer = Customer::query()->create(['name' => 'Internal QC customer']);
        $warehouse = Warehouse::query()->create(['name' => 'Internal QC site', 'customer_id' => $customer->id]);
        $lab = $this->lab;
        $this->qualifyUser($user, $department);

        /** @var GeneralSettings $settings */
        $settings = app(GeneralSettings::class);
        $originalMode = $settings->app_operation_mode;
        $code = 'MP-CQ-'.Str::upper(Str::random(6));

        try {
            $settings->app_operation_mode = 'hybrid';
            $settings->save();

            $this->actingAs($user)
                ->post(route('vap_samples.samples.store'), [
                    'name' => 'Matéria-prima para CQ interno',
                    'code' => $code,
                    'sample_type' => 'MATERIA_PRIMA',
                    'customer_id' => $customer->id,
                    'lab_id' => $lab->id,
                    'department_id' => $department->id,
                    'warehouse_id' => $warehouse->id,
                    'received_at' => now()->toDateTimeString(),
                    'requested_services' => 'Controlo interno de matéria-prima',
                    'status' => 'EN_PROGRESO',
                    'analysis_start_date' => now()->toDateTimeString(),
                    'client_submitted_info' => [
                        'request_origin' => 'internal',
                        'product_id' => $product->id,
                        'matrix_id' => $product->matrix_id,
                        'requested_profile_ids' => [$profile->id],
                        'quality_control_purpose' => 'raw_material_release',
                        'analysis_discipline' => 'microbiology',
                        'material_category' => 'raw_material',
                        'qc_decision' => 'hold_until_release',
                        'lot' => 'LOT-CQ-001',
                        'batch' => 'BATCH-CQ-001',
                        'supplier_name' => 'Fornecedor CQ',
                    ],
                ])
                ->assertRedirect()
                ->assertSessionHas('type', 'success');

            $sample = VAPSampleEntry::query()->where('code', $code)->firstOrFail();
            $this->assertSame($sample->id, session('internal_qc_id'));
            $sampleInfo = $sample->client_submitted_info;

            $this->assertSame('internal', data_get($sampleInfo, 'request_origin'));
            $this->assertSame('internal_quality_control', data_get($sampleInfo, 'quality_control_path.procedure_type'));
            $this->assertSame('microbiology', data_get($sampleInfo, 'quality_control_path.discipline'));
            $this->assertTrue((bool) data_get($sampleInfo, 'quality_control_path.follows_normal_analysis_flow'));
            $this->assertFalse((bool) data_get($sampleInfo, 'quality_control_path.requires_proposal'));
            $this->assertSame(120, $sample->retention_period_days);
            $this->assertNotNull($sample->collection_product_id);
            $this->assertNotEmpty(data_get($sampleInfo, 'linked_sample_ids', []));

            $this->assertTrue(
                Analysis::query()
                    ->where('profile_id', $profile->id)
                    ->where('product_id', $product->id)
                    ->whereIn('sample_id', data_get($sampleInfo, 'linked_sample_ids', []))
                    ->exists()
            );

            $this->actingAs($user)->get(route('vap_samples.internal_qc', ['search' => $code, 'sample' => $sample->id]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('samples.data.0.progress.total', 1)
                ->where('samples.data.0.progress.stage', 'insertion')
                ->where('selected.gate.totals.expected', 1)
                ->where('selected.gate.totals.missing', 1)
                ->where('selected.gate.missing.0.parameter', 'Internal QC parameter')
                ->where('selected.gate.missing.0.profile', $profile->name));

            $reportResponse = $this->actingAs($user)
                ->get(route('vap_samples.reports', ['sample_scope' => 'internal_qc', 'status' => 'EN_PROGRESO']));

            $reportResponse
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('VAPSamples/Reports')
                    ->where('filters.sample_scope', 'internal_qc')
                    ->where('summary.internal_qc_samples', data_get($reportResponse->viewData('page'), 'props.internalQualityControl.total'))
                    ->has('internalQualityControl.samples')
                );

            $reportSamples = collect(data_get($reportResponse->viewData('page'), 'props.internalQualityControl.samples', []));
            $reportedSample = $reportSamples->firstWhere('code', $code);

            $this->assertNotNull($reportedSample, 'Expected the internal raw material QC sample to appear in the dedicated report cut.');
            $this->assertTrue((bool) data_get($reportedSample, 'quality_control.is_internal_qc'));
            $this->assertSame('microbiology', data_get($reportedSample, 'quality_control.discipline'));

            $this->actingAs($user)
                ->get(route('vap_samples.show', $sample))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('VAPSamples/Show')
                    ->where('workflowSummary.quality_control_release.applies', true)
                    ->where('workflowSummary.quality_control_release.status', 'pending_results')
                    ->where('workflowSummary.quality_control_release.decision', 'hold_until_release')
                    ->where('workflowSummary.quality_control_release.requires_full_approval', true)
                    ->has('workflowSummary.quality_control_release.totals')
                );

            $this->actingAs($user)
                ->from(route('vap_samples.show', $sample))
                ->patch(route('vap_samples.samples.internal-quality-control-decision', $sample), [
                    'revision' => app(InternalQualityControlReview::class)->inspect($sample->fresh())['gate']['revision'],
                    'decision' => 'released',
                    'notes' => 'Tentativa de liberação antes dos resultados.',
                ])
                ->assertRedirect(route('vap_samples.show', $sample))
                ->assertSessionHasErrors('decision');

            $this->actingAs($user)
                ->from(route('vap_samples.show', $sample))
                ->patch(route('vap_samples.samples.internal-quality-control-decision', $sample), [
                    'revision' => app(InternalQualityControlReview::class)->inspect($sample->fresh())['gate']['revision'],
                    'decision' => 'quarantined',
                    'notes' => 'Lote retido até conclusão da investigação técnica.',
                ])
                ->assertRedirect(route('vap_samples.show', $sample))
                ->assertSessionHas('type', 'success');

            $sample->refresh();

            $this->assertSame('quarantined', data_get($sample->client_submitted_info, 'qc_release.decision'));
            $this->assertSame('Em quarentena', data_get($sample->client_submitted_info, 'qc_release.label'));
            $this->assertSame('Lote retido até conclusão da investigação técnica.', data_get($sample->client_submitted_info, 'qc_release.notes'));
            $this->assertNotEmpty(data_get($sample->client_submitted_info, 'qc_release.decided_at'));
            $this->assertCount(1, data_get($sample->client_submitted_info, 'qc_release_history', []));

            $releaseReportResponse = $this->actingAs($user)
                ->get(route('vap_samples.reports', [
                    'sample_scope' => 'internal_qc',
                    'qc_release' => 'quarantined',
                ]));

            $releaseReportResponse
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('VAPSamples/Reports')
                    ->where('filters.qc_release', 'quarantined')
                    ->has('internalQualityControl.by_release_decision')
                    ->has('internalQualityControl.samples')
                );

            $releaseReportSamples = collect(data_get($releaseReportResponse->viewData('page'), 'props.internalQualityControl.samples', []));
            $releaseReportedSample = $releaseReportSamples->firstWhere('code', $code);

            $this->assertNotNull($releaseReportedSample, 'Expected the quarantined internal QC sample to appear in the release decision report cut.');
            $this->assertSame('quarantined', data_get($releaseReportedSample, 'quality_control.final_decision'));
            $this->assertSame('Em quarentena', data_get($releaseReportedSample, 'quality_control.final_decision_label'));

            $exportResponse = $this->actingAs($user)
                ->get(route('vap_samples.samples.export', [
                    'sample_scope' => 'internal_qc',
                    'qc_release' => 'quarantined',
                ]));

            $exportResponse->assertOk();
            $exportCsv = $exportResponse->streamedContent();

            $this->assertStringContainsString('Decisão final do CQ', $exportCsv);
            $this->assertStringContainsString('Em quarentena', $exportCsv);
            $this->assertStringContainsString('BATCH-CQ-001', $exportCsv);

            $repeat = route('vap_samples.index', ['repeat_qc' => $sample->id]);
            $this->get($repeat)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('entryWorkflowDefaults.internal_qc.source', $code)
                ->where('entryWorkflowDefaults.internal_qc.department_id', $department->id)
                ->where('entryWorkflowDefaults.internal_qc.customer_id', $customer->id)
                ->where('entryWorkflowDefaults.internal_qc.warehouse_id', $warehouse->id)
                ->where('entryWorkflowDefaults.internal_qc.scope_changed', false)
                ->where('entryWorkflowDefaults.internal_qc.plan.product_id', $product->id)
                ->where('entryWorkflowDefaults.internal_qc.plan.requested_profile_ids', [$profile->id])
                ->where('entryWorkflowDefaults.internal_qc.plan.supplier_name', 'Fornecedor CQ')
                ->missing('entryWorkflowDefaults.internal_qc.plan.qc_release')
                ->missing('entryWorkflowDefaults.internal_qc.plan.qc_release_history')
                ->missing('entryWorkflowDefaults.internal_qc.plan.lot')
                ->missing('entryWorkflowDefaults.internal_qc.plan.batch')
                ->missing('entryWorkflowDefaults.internal_qc.plan.linked_sample_ids'));

            $this->putJson(route('vap_samples.samples.update', $sample), [
                'name' => $sample->name, 'sample_type' => $sample->sample_type, 'status' => $sample->status,
                'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id,
                'department_id' => $department->id, 'lab_id' => $lab->id, 'received_at' => $sample->received_at,
                'client_submitted_info' => ['qc_decision' => 'trend_only'],
            ])->assertJsonValidationErrors('client_submitted_info.qc_decision');
            $this->assertSame('hold_until_release', $sample->fresh()->client_submitted_info['qc_decision']);

            $profile->parameters()->attach(Parameter::query()->create(['name' => 'New parameter', 'active' => true])->id);
            $this->get($repeat)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('entryWorkflowDefaults.internal_qc.scope_changed', true)
                ->where('entryWorkflowDefaults.internal_qc.plan.product_id', null)
                ->where('entryWorkflowDefaults.internal_qc.plan.requested_profile_ids', []));
            PersonnelQualification::query()->where('user_id', $user->id)->update(['is_active' => false]);
            $this->get($repeat)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('entryWorkflowDefaults.internal_qc.department_id', null)
                ->where('entryWorkflowDefaults.internal_qc.plan.requested_profile_ids', []));
        } finally {
            $settings->app_operation_mode = $originalMode;
            $settings->save();
        }
    }
}
