<?php

namespace Tests\Feature;

use App\Actions\RegularizeMissingAnalyticalScope;
use App\Actions\ValidateQualityCertificate;
use App\Models\Analysis;
use App\Models\AnalysisCategory;
use App\Models\CounterAnalysis;
use App\Models\Customer;
use App\Models\Department;
use App\Models\ISOActivityLog;
use App\Models\Matrix;
use App\Models\NormativeWorkProcedure;
use App\Models\Parameter;
use App\Models\PersonnelQualification;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Protocol;
use App\Models\QualityCertificate;
use App\Models\QualityCertificateRevision;
use App\Models\Result;
use App\Models\ResultCategory;
use App\Models\Sample;
use App\Models\Standard;
use App\Models\Unit;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPProposal;
use App\Models\VAPProposalTemplate;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Settings\GeneralSettings;
use App\Support\AnalysisReportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Phase 3 exit journey: a shared customer, a private proposal in laboratory A, its
 * public acceptance, sample intake, three-person result review and a controlled
 * certificate, while laboratory B never sees or changes any of it.
 */
class LaboratoryJourneyEndToEndTest extends TestCase
{
    use DatabaseTransactions;

    private const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9sX6lz4AAAAASUVORK5CYII=';

    private VAPLab $lab;

    private VAPLab $peerLab;

    private Department $department;

    private Customer $customer;

    private Warehouse $site;

    private Product $product;

    private Profile $profile;

    /** @var array<string, User> */
    private array $people = [];

    private User $peer;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['broadcasting.default' => 'null', 'mail.default' => 'array']);
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake(config('filesystems.default', 'local'));
        config(['media-library.disk_name' => 'public']);
        Notification::fake();
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);

        $this->lab = VAPLab::factory()->create(['name' => 'Laboratório Central E2E']);
        $this->peerLab = VAPLab::factory()->create(['name' => 'Laboratório Norte E2E']);
        $this->department = Department::factory()->create();
        $this->customer = Customer::query()->create(['name' => 'Cliente partilhado E2E']);
        $this->site = Warehouse::query()->create(['name' => 'Fábrica E2E', 'address' => 'Viana, Luanda', 'customer_id' => $this->customer->id]);
        $this->catalogue();

        $roles = [
            'commercial' => ['add_proposals', 'edit_proposals', 'view_proposals'],
            'reception' => ['add_samples', 'view_samples', 'view_proposals'],
            'analyst' => ['insert_results', 'view_results', 'view_analysis'],
            'verifier' => ['verify_results', 'view_results', 'view_analysis'],
            'approver' => ['approve_results', 'view_results', 'view_analysis'],
            'releaser' => ['view_quality_certificates', 'validate_quality_certificates', 'edit_quality_certificates', 'view_proposals'],
            'customers' => ['view_customers'],
        ];
        $capabilities = [
            'reception' => 'sample_intake_validation', 'analyst' => 'insert_results',
            'verifier' => 'verify_results', 'approver' => 'approve_results',
        ];
        foreach ($roles as $role => $permissions) {
            $user = User::factory()->create(['is_active' => true, 'name' => 'E2E '.$role]);
            $user->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
            DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
            if (isset($capabilities[$role])) {
                $this->qualify($user, $capabilities[$role]);
            }
            $this->people[$role] = $user;
        }

        $this->peer = User::factory()->create(['is_active' => true, 'name' => 'E2E peer']);
        $this->peer->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), array_merge(...array_values($roles))));
        DB::table('lab_user')->insert(['lab_id' => $this->peerLab->id, 'user_id' => $this->peer->id]);
    }

    public function test_certificate_revisions_keep_the_original_signature_and_make_restoration_a_new_version(): void
    {
        $certificate = $this->approvedCertificate();
        $this->as('releaser')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $certificate->refresh();
        $author = $this->people['releaser'];
        $signature = $certificate->only(['validated_by', 'validated_by_id', 'validated_at', 'collection_id', 'cl_id']);
        $original = $certificate->obs;
        $store = route('qualitycertificates.iso-revisions.store', $certificate);
        $input = [
            'approved_by_id' => $author->id, 'iso_section' => '7.8.8', 'risk_assessment' => 'LOW',
            'change_reason' => 'Correcção da designação do local no boletim.', 'change_type' => 'CORRECTED',
            'fields' => ['obs' => 'Versão A', 'extra_data' => '{"nota":"Interna"}'],
            'context_lab_id' => $this->lab->id, 'expected_version' => $certificate->revisionKey(),
        ];

        $this->as('releaser')->get(route('qualitycertificates.iso-revisions.create', $certificate))->assertInertia(fn (Assert $page) => $page
            ->where('revisionAccess.expected_version', $input['expected_version'])->has('approvers', 1)
            ->where('approvers.0.id', $author->id)->missing('approvers.0.email'));
        $this->post($store, $input)->assertSessionHasNoErrors()->assertRedirect(route('qualitycertificates.iso-revisions.index', $certificate));
        $first = $certificate->revisions()->sole();
        $this->assertSame('CORRECTED', $first->change_type);
        $this->assertSame($original, $first->snapshot_data['before']['obs']);
        $this->assertSame('Versão A', $first->snapshot_data['certificate']['obs']);
        $this->assertNotEmpty($first->snapshot_data['relations']['results']);
        $this->assertSame($author->id, $first->approved_by_id);
        $this->assertCount(1, $first->activity_log_ids);
        $this->assertDatabaseHas('activity_log', ['id' => $first->activity_log_ids[0], 'subject_type' => $first->getMorphClass(),
            'subject_id' => $first->id, 'log_name' => QualityCertificateRevision::LOG, 'causer_id' => $author->id]);
        $this->post($store, $input)->assertSessionHasErrors('expected_version');
        $input['expected_version'] = $certificate->fresh()->revisionKey();
        $this->post($store, $input)->assertSessionHasErrors('fields');
        $input['fields'] = ['obs' => 'Versão B', 'extra_data' => '{"nota":"Conservar"}'];
        $this->post($store, $input)->assertSessionHasNoErrors();
        $second = $certificate->currentRevision()->sole();
        $this->assertFalse($first->fresh()->is_current);

        $this->getJson(route('qualitycertificates.iso-revisions.compare-two', [$certificate, $first, $second]))
            ->assertOk()->assertJsonPath('differences.0.items.0.valueA', 'Versão A')->assertJsonPath('differences.0.items.0.valueB', 'Versão B');
        $this->get(route('iso-revisions.export-comparison', [$certificate, $first, $second]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('qualitycertificates.iso-revisions.audit-trail', ['certificate' => $certificate, 'change_type' => 'revised']))
            ->assertInertia(fn (Assert $page) => $page->has('logs.data', 2)->where('logs.data.0.event', 'revised')->where('logs.data.0.causer.id', $author->id));
        $this->get(route('qualitycertificates.iso-revisions.index', $certificate))->assertInertia(fn (Assert $page) => $page
            ->where('evidence.with_reason', 2)->missing('complianceStats')->where('certificate.current_revision.id', $second->id)
            ->where('revisions.data.1.historical.obs', 'Versão A')->missing('revisions.data.1.historical.validated_by'));

        $restore = [
            'restore_reason' => 'Reposição das observações da primeira revisão.', 'confirmed' => true,
            'approval_data' => ['approved_by_id' => $author->id, 'iso_section' => '7.8.8', 'change_category' => 'CORRECTION',
                'restore_scope' => 'SELECTIVE', 'selected_fields' => ['obs']],
            'context_lab_id' => $this->lab->id, 'expected_version' => $certificate->fresh()->revisionKey(),
        ];
        $this->post(route('qualitycertificates.iso-revisions.restore', [$certificate, $second]), $restore)->assertSessionHasErrors('restore_reason');
        $this->post(route('qualitycertificates.iso-revisions.restore', [$certificate, $first]), $restore)->assertSessionHasNoErrors();
        $third = $certificate->currentRevision()->sole();
        $this->assertSame(3, $third->revision_number);
        $this->assertSame($first->id, $third->compliance_metadata['restored_from_revision']);
        $this->assertSame($second->id, $third->compliance_metadata['previous_revision_id']);
        $this->assertEquals($signature, $certificate->refresh()->only(array_keys($signature)));
        $this->assertSame('Versão A', $certificate->obs);
        $this->assertSame('Conservar', json_decode($certificate->extra_data, true)['nota']);
        $this->artisan('iso:audit', ['--certificate' => $certificate->id])->expectsOutputToContain('Revisões a investigar · 0')->assertSuccessful();
        $snapshot = $first->snapshot_data;
        $snapshot['certificate']['obs'] = 'Inconsistente';
        DB::table('quality_certificate_revisions')->where('id', $first->id)->update(['snapshot_data' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        $restore['expected_version'] = $certificate->fresh()->revisionKey();
        $this->post(route('qualitycertificates.iso-revisions.restore', [$certificate, $first]), $restore)->assertSessionHasErrors('restore_reason');
        $this->assertSame('Versão A', $certificate->fresh()->obs);
        $this->artisan('iso:audit', ['--certificate' => $certificate->id])->expectsOutputToContain('Revisões a investigar · 1')->assertFailed();
        $this->assertSame('2.1', QualityCertificateRevision::calculateVersion(3, '2.0'));
        $this->assertSame('2.0', QualityCertificateRevision::calculateVersion(11, '1.9'));
    }

    public function test_revision_updates_require_real_actor_and_preserve_the_last_report_if_history_cannot_be_written(): void
    {
        $certificate = $this->approvedCertificate();
        $store = route('qualitycertificates.iso-revisions.store', $certificate);
        $input = [
            'approved_by_id' => $this->people['releaser']->id, 'iso_section' => '7.8.8', 'risk_assessment' => 'LOW',
            'change_reason' => 'Rectificação da designação do local.', 'change_type' => 'CORRECTED',
            'fields' => ['obs' => 'Primeira revisão.'],
        ];
        $this->as('commercial')->get(route('qualitycertificates.iso-revisions.index', $certificate))->assertForbidden();
        $this->as('commercial')->post($store, $input)->assertForbidden();
        $this->asPeer()->get(route('qualitycertificates.iso-revisions.index', $certificate))->assertNotFound();
        $this->as('releaser')->post($store, ['approved_by_id' => $this->peer->id] + $input)->assertSessionHasErrors('approved_by_id');
        $this->post($store, ['fields' => ['validated_by' => 'B', 'customer_id' => 1]] + $input)->assertSessionHasErrors('fields');
        $this->post($store, ['fields' => ['extra_data' => '[]']] + $input)->assertSessionHasErrors('fields.extra_data');
        $this->post($store, ['context_lab_id' => $this->peerLab->id] + $input)->assertSessionHasErrors('context_lab_id');
        $this->post($store, ['change_type' => 'REISSUED'] + $input)->assertSessionHasErrors('change_type');
        $this->post($store, $input)->assertSessionHasNoErrors();
        $first = $certificate->revisions()->sole();
        $input['fields'] = ['obs' => 'Segunda revisão.'];
        activity()->disableLogging();
        $this->post($store, $input)->assertSessionHasErrors('revision');
        activity()->enableLogging();
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === QualityCertificateRevision::LOG) {
                $log->properties = collect(['change_reason' => 'Inconsistente']);
            }
        });
        $this->post($store, $input)->assertSessionHasErrors('revision');
        $this->assertTrue($first->fresh()->is_current);
        $this->assertSame($first->id, $certificate->revisions()->sole()->id);
        $this->assertSame('Primeira revisão.', $certificate->fresh()->obs);
        $this->as('releaser')->withSession(['impersonate' => true])->post($store, $input)->assertForbidden();
    }

    public function test_two_laboratory_journey_from_private_proposal_to_controlled_certificate(): void
    {
        // 1. Laboratory A authors a private proposal for the shared customer.
        $template = VAPProposalTemplate::query()->create(['name' => 'Modelo E2E', 'content' => '<p>Condições</p>', 'user_id' => $this->people['commercial']->id, 'is_active' => true]);
        $unit = Unit::query()->create(['code' => 'E2E-'.Str::random(6), 'description' => 'Ensaio']);
        $this->as('commercial')->post(route('vap-proposals.store'), [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id, 'department_id' => $this->department->id,
            'template_id' => $template->id, 'service_location' => 'Fábrica de Viana', 'tolerance_days' => 15,
            'items' => [['item_description' => 'Água de processo — físico-química', 'unit_id' => $unit->id, 'qty' => 2, 'unit_price' => 15000]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $proposal = VAPProposal::withoutGlobalScopes()->where('service_location', 'Fábrica de Viana')->sole();
        $this->assertSame($this->lab->id, $proposal->lab_id);

        // Laboratory B shares the customer but never the proposal.
        // The 404 comes from route-model binding, before the Inertia middleware: the error page still needs its shared routes.
        Inertia::flushShared();
        $this->asPeer()->get(route('vap-proposals.show', $proposal))->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 404)->has('ziggy.routes')->has('auth'));

        $this->assertSame('30000.00', (string) $proposal->sub_total);
        $this->as('commercial')->get(route('vap-proposals.index', ['search' => 'cliente partilhado']))
            ->assertInertia(fn (Assert $page) => $page->where('proposals.data.0.id', $proposal->id));
        $this->asPeer()->get(route('vap-proposals.index', ['search' => 'cliente partilhado']))
            ->assertInertia(fn (Assert $page) => $page->has('proposals.data', 0));

        // A revision recalculates totals on the server and keeps the previous version in history.
        $revision = ['customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id, 'department_id' => $this->department->id,
            'template_id' => $template->id, 'service_location' => 'Fábrica de Viana', 'tolerance_days' => 15, 'revision_reason' => 'Cliente pediu mais uma amostra.',
            'items' => [['item_description' => 'Água de processo — físico-química', 'unit_id' => $unit->id, 'qty' => 3, 'unit_price' => 15000, 'sub_total' => 1, 'total' => 1]]];
        $this->as('commercial')->put(route('vap-proposals.update', $proposal), $revision)->assertRedirect()->assertSessionHasNoErrors();
        $proposal->refresh();
        $this->assertSame(['REVISED', '45000.00'], [$proposal->status, (string) $proposal->sub_total]);
        $history = DB::table('activity_log')->where('subject_type', $proposal->getMorphClass())->where('subject_id', $proposal->id)->where('event', 'revised')->sole();
        $this->assertSame('30.000,00', number_format((float) data_get(json_decode($history->properties, true), 'old_values.sub_total'), 2, ',', '.'));
        $this->as('commercial')->put(route('vap-proposals.update', $proposal), $revision)->assertStatus(409);
        $this->asPeer()->put(route('vap-proposals.update', $proposal), $revision)->assertNotFound();

        // 2. Sent, then accepted by the customer through the public link.
        $this->as('commercial')->post(route('vap-proposals.send', $proposal))->assertRedirect();
        $this->assertSame('SENT', $proposal->fresh()->status);
        $this->postJson(route('proposals.api.accept', $proposal->unique_hash), ['confidentiality' => true, 'impartiality' => true, 'nondisclosure' => true])
            ->assertOk();
        $this->postJson(route('proposals.api.accept', $proposal->unique_hash), ['confidentiality' => true, 'impartiality' => true, 'nondisclosure' => true])
            ->assertStatus(400);
        $this->assertSame('ACCEPTED', $proposal->fresh()->status);
        $this->assertSame('awaiting_samples', $this->dossierStage($proposal));

        // 3. Reception registers the sample from the accepted proposal; accession and analysis follow.
        $this->as('reception')->get(route('vap_samples.index', ['proposal_id' => $proposal->id, 'start' => 1]))
            ->assertInertia(fn (Assert $page) => $page->where('entryWorkflowDefaults.proposal.id', $proposal->id));
        $this->as('reception')->post(route('vap_samples.samples.store'), [
            'name' => 'Água de processo — linha 2', 'sample_type' => 'AGUA', 'status' => 'POR_INICIAR',
            'proposal_id' => $proposal->id, 'customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id,
            'department_id' => $this->department->id, 'lab_id' => $this->lab->id,
            'received_at' => now()->toDateTimeString(), 'collected_at' => now()->subHour()->toDateTimeString(),
            'client_submitted_info' => [
                'request_origin' => 'client', 'collection_type' => 'direct',
                'product_id' => $this->product->id, 'matrix_id' => $this->product->matrix_id,
                'requested_profile_ids' => [$this->profile->id],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $entry = VAPSampleEntry::query()->where('proposal_id', $proposal->id)->sole();
        $this->assertSame($this->lab->id, $entry->lab_id);
        $this->assertNotNull($entry->collection_product_id);
        $analysis = Analysis::query()->whereIn('sample_id', data_get($entry->client_submitted_info, 'linked_sample_ids', []))->sole();
        $this->assertSame('results', $this->dossierStage($proposal));
        $this->asPeer()->get(route('vap_samples.show', $entry))->assertNotFound();
        $this->asPeer()->get(route('vap_samples.index', ['edit' => $entry->id]))->assertNotFound();
        $this->asPeer()->get(route('vap_samples.index', ['discard' => $entry->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('discardableSamples', fn ($samples) => collect($samples)->doesntContain('id', $entry->id)));
        $this->asPeer()->get(route('customers.show', $this->customer))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('customerState.summary.accepted_proposals', 0)
                ->where('customerState.summary.samples_in_progress', 0)
                ->has('customerState.recent_samples', 0));

        // 4. Results: three different people insert, verify and approve.
        $rows = $this->resultRows('analyst', $analysis, 'analyze', 'inserted_value', '7.2');
        $this->as('analyst')->post(route('results.store'), ['action' => 'analyze', 'sample_id' => $analysis->sample_id, 'results' => $rows])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('verification', $this->dossierStage($proposal));

        // The analyst also holds a verification qualification, but four-eyes still refuses.
        $this->people['analyst']->givePermissionTo(Permission::findOrCreate('verify_results', 'web'));
        $this->qualify($this->people['analyst'], 'verify_results');
        $rows = $this->resultRows('analyst', $analysis, 'verify', 'verified_value', '7.2');
        $this->as('analyst')->post(route('results.store'), ['action' => 'verify', 'sample_id' => $analysis->sample_id, 'results' => $rows, 'signature' => self::SIGNATURE])
            ->assertSessionHasErrors('results');
        $this->assertSame(0, Result::query()->where('sample_id', $analysis->sample_id)->whereNotNull('verified_date')->count());

        $rows = $this->resultRows('verifier', $analysis, 'verify', 'verified_value', '7.2');
        $this->as('verifier')->post(route('results.store'), ['action' => 'verify', 'sample_id' => $analysis->sample_id, 'results' => $rows, 'signature' => self::SIGNATURE])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approval', $this->dossierStage($proposal));

        $rows = $this->resultRows('approver', $analysis, 'approve', 'approved_value', '7.2');
        $this->as('approver')->post(route('results.store'), ['action' => 'approve', 'sample_id' => $analysis->sample_id, 'results' => $rows, 'signature' => self::SIGNATURE])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('report_generation', $this->dossierStage($proposal));

        // 5. The certificate is generated once, even when the request is repeated.
        $this->as('releaser')->post(route('laboratory-workflow.reports.store', $proposal))->assertRedirect();
        $this->as('releaser')->post(route('laboratory-workflow.reports.store', $proposal))->assertRedirect();
        $certificate = QualityCertificate::withoutGlobalScopes()->where('collection_id', $entry->collection_product_id)->sole();
        $this->assertSame('report_validation', $this->dossierStage($proposal));

        // Laboratory B can neither list, open, download nor validate it.
        $this->asPeer()->get(route('qualitycertificates.show', $certificate))->assertNotFound();
        $this->asPeer()->get(route('qualitycertificates.getPDF', ['id' => $certificate->id]))->assertNotFound();
        $this->asPeer()->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])->assertNotFound();
        $this->asPeer()->get(route('qualitycertificates.index'))
            ->assertInertia(fn (Assert $page) => $page->where('counts.all', 0)->has('record.data', 0));

        // The dossier shows the same release rule, and the validator sees who did each stage.
        $this->as('releaser')->get(route('qualitycertificates.show', $certificate))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('QualityCertificates/Show')
                ->where('release.ready', true)->where('release.results', 2)->where('release.approved', 2)
                ->where('release.sample.url', route('vap_samples.show', $entry->id))
                ->where('release.proposal.url', route('vap-proposals.show', $proposal->id)));
        $this->as('releaser')->withHeader('X-Modal', '1')->get(route('qualitycertificates.getApprove', $certificate))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('QualityCertificates/validation-modal')
                ->where('release.ready', true)
                ->has('results', 2)
                ->where('results.0.value', '7.2')
                ->where('results.0.inserted.by', $this->people['analyst']->name)
                ->where('results.0.verified.by', $this->people['verifier']->name)
                ->where('results.0.approved.by', $this->people['approver']->name)
                ->whereNot('results.0.approved.at', null));

        // 6. Validation is signed once; afterwards the certificate is locked.
        $this->as('releaser')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])
            ->assertRedirect(route('qualitycertificates.show', $certificate));
        $this->as('releaser')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])
            ->assertRedirect(route('qualitycertificates.show', $certificate));
        $certificate->refresh();
        $this->assertSame($this->people['releaser']->id, $certificate->validated_by_id);
        $this->assertCount(1, $certificate->getMedia('validation_signature'));

        $this->people['approver']->givePermissionTo(Permission::findOrCreate('validate_quality_certificates', 'web'));
        $this->as('approver')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])
            ->assertSessionHasErrors('signature');
        $this->as('releaser')->put(route('qualitycertificates.update', $certificate), ['obs' => 'Tentativa após validação'])
            ->assertSessionHasErrors('obs');
        $this->as('releaser')->get(route('qualitycertificates.edit', $certificate))->assertRedirect(route('qualitycertificates.show', $certificate));
        $this->assertSame('issued', $this->dossierStage($proposal));
    }

    public function test_a_certificate_cannot_be_validated_while_a_result_is_unapproved(): void
    {
        [$entry, $analysis] = $this->registeredSample();
        $rows = $this->resultRows('analyst', $analysis, 'analyze', 'inserted_value', '3.1');
        $this->as('analyst')->post(route('results.store'), ['action' => 'analyze', 'sample_id' => $analysis->sample_id, 'results' => $rows])->assertSessionHasNoErrors();
        $certificate = app(AnalysisReportService::class)->ensureForCollectionProduct($entry->collectionProduct, $this->people['releaser']->id);

        $this->as('releaser')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])
            ->assertSessionHasErrors('signature');
        $this->assertNull($certificate->fresh()->validated_at);
        $this->assertCount(0, $certificate->fresh()->getMedia('validation_signature'));
    }

    #[DataProvider('incompleteReleaseScopes')]
    public function test_certificate_release_requires_the_complete_issued_scope(string $defect): void
    {
        $certificate = $this->approvedCertificate();
        $results = Result::query()->where('code_id', $certificate->cl_id)->get();
        $analysis = Analysis::query()->where('cl_id', $certificate->cl_id)->sole();
        $entry = VAPSampleEntry::query()->where('collection_product_id', $certificate->collection_id)->sole();
        match ($defect) {
            'missing' => $results->last()->delete(),
            'duplicate' => $results->last()->replicate()->saveQuietly(),
            'extra' => $results->last()->replicate()->forceFill(['parameter_id' => Parameter::query()->create(['name' => 'Unrequested', 'code' => 'EXTRA-'.Str::random(8)])->id])->saveQuietly(),
            'unfinished' => $analysis->forceFill(['status' => false, 'end_date' => null])->save(),
            'wrong_lineage' => $results->last()->forceFill(['collection_id' => null])->saveQuietly(),
            'wrong_root' => $results->last()->forceFill(['resultable_id' => 0])->saveQuietly(),
            'wrong_profile' => $results->last()->forceFill(['profile_id' => null])->saveQuietly(),
            'invalid_snapshot' => DB::table('sample_entries')->where('id', $entry->id)->update(['client_submitted_info' => json_encode(array_replace($entry->client_submitted_info, ['required_parameters' => [['profile_ids' => 'invalid']]]))]),
            'missing_snapshot' => DB::table('sample_entries')->where('id', $entry->id)->update(['client_submitted_info' => json_encode(array_diff_key($entry->client_submitted_info, ['required_parameters' => true]))]),
        };
        $beforeAudit = DB::table('activity_log')->count();
        $beforeFiles = Storage::disk('public')->allFiles();
        $this->assertFalse(app(ValidateQualityCertificate::class)->readiness($this->lab->id, $certificate)['ready']);
        $proposal = (new VAPProposal)->setRelation('sampleEntries', collect([$entry->fresh()]));
        $this->assertCount(0, app(AnalysisReportService::class)->ensureForProposal($proposal, $this->people['releaser']->id));
        $this->as('releaser')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])
            ->assertSessionHasErrors('signature');
        $this->assertNull($certificate->fresh()->validated_at);
        $this->assertCount(0, $certificate->fresh()->getMedia('validation_signature'));
        $this->assertSame($beforeFiles, Storage::disk('public')->allFiles());
        $this->assertSame($beforeAudit, DB::table('activity_log')->count());
    }

    #[DataProvider('invalidCertificateIdentities')]
    public function test_release_rejects_mismatched_certificate_and_analysis_identity(string $defect): void
    {
        $certificate = $this->approvedCertificate();
        $entry = $certificate->collection->sampleEntry;
        $analysis = Analysis::query()->where('cl_id', $certificate->cl_id)->sole();
        if (str_starts_with($defect, 'certificate ')) {
            $field = substr($defect, strlen('certificate '));
            $certificate->forceFill([$field => null])->saveQuietly();
            $candidate = new QualityCertificate($certificate->only(['collection_id', 'cl_id', 'customer_id', 'warehouse_id', 'product_id']));
            $this->assertFalse(app(ValidateQualityCertificate::class)->readiness($this->lab->id, $candidate)['ready']);
        } elseif ($defect === 'code type') {
            $certificate->lab_code->forceFill(['codeable_type' => 'counteranalysis'])->saveQuietly();
        } elseif ($defect === 'code root') {
            $certificate->lab_code->forceFill(['codeable_id' => 0])->saveQuietly();
        } elseif ($defect === 'analysis product') {
            $analysis->forceFill(['product_id' => null])->saveQuietly();
        } elseif ($defect === 'analysis department') {
            $analysis->forceFill(['department_id' => null])->saveQuietly();
        } else {
            $entry->collectionProduct->forceFill(['warehouse_id' => null])->saveQuietly();
        }
        $auditCount = DB::table('activity_log')->count();
        $files = Storage::disk('public')->allFiles();
        $this->assertFalse(app(ValidateQualityCertificate::class)->readiness($this->lab->id, $certificate)['ready']);
        $this->as('releaser')->post(route('qualitycertificates.approve', $certificate), ['signature' => self::SIGNATURE])->assertSessionHasErrors('signature');
        $this->assertNull($certificate->fresh()->validated_at);
        $this->assertSame($files, Storage::disk('public')->allFiles());
        $this->assertSame($auditCount, DB::table('activity_log')->count());
    }

    public static function invalidCertificateIdentities(): array
    {
        return array_map(fn (string $defect): array => [$defect], [
            'certificate customer_id', 'certificate warehouse_id', 'certificate product_id',
            'code type', 'code root', 'analysis product', 'analysis department', 'product warehouse',
        ]);
    }

    public function test_complete_issued_scope_is_ready_and_reuses_its_draft_report(): void
    {
        $certificate = $this->approvedCertificate();
        $entry = VAPSampleEntry::query()->where('collection_product_id', $certificate->collection_id)->sole();
        $this->assertTrue(app(ValidateQualityCertificate::class)->readiness($this->lab->id, $certificate)['ready']);
        $proposal = (new VAPProposal)->setRelation('sampleEntries', collect([$entry]));
        $reports = app(AnalysisReportService::class)->ensureForProposal($proposal, $this->people['releaser']->id);
        $this->assertSame([$certificate->id], $reports->pluck('id')->all());
        $this->assertNull($certificate->fresh()->validated_at);
    }

    public static function incompleteReleaseScopes(): array
    {
        return array_combine(['missing', 'duplicate', 'extra', 'unfinished', 'wrong_profile', 'wrong_lineage', 'wrong_root', 'invalid_snapshot', 'missing_snapshot'],
            array_map(fn (string $defect): array => [$defect], ['missing', 'duplicate', 'extra', 'unfinished', 'wrong_profile', 'wrong_lineage', 'wrong_root', 'invalid_snapshot', 'missing_snapshot']));
    }

    public function test_direct_certificate_release_requires_current_owning_lab_membership(): void
    {
        $certificate = $this->approvedCertificate();
        $this->expectException(AuthorizationException::class);

        app(ValidateQualityCertificate::class)->execute($this->lab->id, $this->peer->id, $certificate->id, self::SIGNATURE);
    }

    public function test_direct_certificate_release_rejects_an_unverified_validator(): void
    {
        $certificate = $this->approvedCertificate();
        $this->people['releaser']->forceFill(['email_verified_at' => null])->save();
        $this->expectException(AuthorizationException::class);

        app(ValidateQualityCertificate::class)->execute($this->lab->id, $this->people['releaser']->id, $certificate->id, self::SIGNATURE);
    }

    public function test_certificate_save_veto_cannot_create_release_signature_or_success_evidence(): void
    {
        $certificate = $this->approvedCertificate();
        $auditCount = DB::table('activity_log')->where('subject_type', $certificate->getMorphClass())->where('subject_id', $certificate->id)->count();
        $dispatcher = QualityCertificate::getEventDispatcher();
        QualityCertificate::setEventDispatcher(clone $dispatcher);
        QualityCertificate::saving(fn (QualityCertificate $record): ?bool => $record->is($certificate) && $record->isDirty('validated_at') ? false : null);

        try {
            app(ValidateQualityCertificate::class)->execute($this->lab->id, $this->people['releaser']->id, $certificate->id, self::SIGNATURE);
            $this->fail('A vetoed certificate write must fail release.');
        } catch (LogicException $exception) {
            $this->assertSame('Certificate release evidence was not persisted.', $exception->getMessage());
        } finally {
            QualityCertificate::setEventDispatcher($dispatcher);
        }

        $this->assertNull($certificate->fresh()->validated_at);
        $this->assertCount(0, $certificate->fresh()->getMedia('validation_signature'));
        $this->assertSame($auditCount, DB::table('activity_log')->where('subject_type', $certificate->getMorphClass())->where('subject_id', $certificate->id)->count());
    }

    public function test_a_colleague_signs_on_behalf_of_an_absent_validator(): void
    {
        $certificate = $this->approvedCertificate();
        $absent = User::factory()->create(['is_active' => true, 'name' => 'E2E absent validator']);
        $absent->givePermissionTo(Permission::findOrCreate('validate_quality_certificates', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $absent->id]);
        $outsider = User::factory()->create(['is_active' => true]);
        $outsider->givePermissionTo(Permission::findOrCreate('validate_quality_certificates', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->peerLab->id, 'user_id' => $outsider->id]);
        $unauthorised = $this->people['approver'];
        $unverified = User::factory()->unverified()->create(['is_active' => true]);
        $unverified->givePermissionTo('validate_quality_certificates');
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $unverified->id]);

        $this->as('releaser')->get(route('qualitycertificates.getApprove', $certificate), ['X-Modal' => '1'])
            ->assertInertia(fn (Assert $page) => $page->component('QualityCertificates/validation-modal')
                ->where('release.ready', true)
                ->where('validators', fn ($options): bool => collect($options)->contains(['value' => $absent->id, 'label' => $absent->name])
                    && collect($options)->pluck('value')->intersect([$this->people['releaser']->id, $outsider->id, $unverified->id, $unauthorised->id])->isEmpty()));

        $attempt = fn (?int $userId, bool $onBehalf = true) => $this->as('releaser')->post(route('qualitycertificates.approve', $certificate),
            ['signature' => self::SIGNATURE, 'approve_on_behalf_of' => $onBehalf, 'signed_by_user_id' => $userId]);

        $attempt(null)->assertSessionHasErrors('signed_by_user_id');
        $attempt($this->people['releaser']->id)->assertSessionHasErrors('signed_by_user_id');
        $attempt($outsider->id)->assertSessionHasErrors('signed_by_user_id');
        $attempt($unauthorised->id)->assertSessionHasErrors('signed_by_user_id');
        $attempt($unverified->id)->assertSessionHasErrors('signed_by_user_id');
        $this->assertNull($certificate->fresh()->validated_at);
        $this->assertCount(0, $certificate->fresh()->getMedia('validation_signature'));

        $attempt($absent->id)->assertRedirect(route('qualitycertificates.show', $certificate))->assertSessionHasNoErrors();
        $this->as('releaser')->get(route('qualitycertificates.getApprove', $certificate), ['X-Modal' => '1'])
            ->assertInertia(fn (Assert $page) => $page->component('QualityCertificates/validation-modal')
                ->where('release.ready', false)->has('validators', 0)
                ->where('record.data.validated_by_user', $this->people['releaser']->name)
                ->where('release.blocking_reason', 'Este boletim já foi validado. As correcções seguem o processo de revisão ISO.'));
        $certificate->refresh();
        $this->assertSame($this->people['releaser']->id, $certificate->validated_by_id);
        $this->assertTrue((bool) $certificate->validated_on_behalf_of);
        $this->assertSame($absent->id, $certificate->validated_on_behalf_of_id);
        $this->assertCount(1, $certificate->getMedia('validation_signature'));
        $this->as('releaser')->get(route('qualitycertificates.show', $certificate))
            ->assertInertia(fn (Assert $page) => $page->where('record.data.validated_on_behalf_of_user', $absent->name));
    }

    public function test_a_proposal_created_outside_the_authoring_form_still_gets_a_public_link(): void
    {
        $template = VAPProposalTemplate::query()->create(['name' => 'Modelo importado', 'content' => '<p>Condições</p>', 'user_id' => $this->people['commercial']->id, 'is_active' => true]);
        $proposal = new VAPProposal;
        $proposal->forceFill(['lab_id' => $this->lab->id, 'customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id, 'template_id' => $template->id,
            'department_id' => $this->department->id, 'user_id' => $this->people['commercial']->id, 'status' => 'PENDING'])->save();

        $this->assertTrue(Str::isUuid($proposal->unique_hash));
        $this->as('commercial')->get(route('vap-proposals.show', $proposal))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('VAPProposals/Show')->where('proposal.unique_hash', $proposal->unique_hash));
    }

    public function test_the_verifier_cannot_also_approve(): void
    {
        [, $analysis] = $this->registeredSample();
        $this->as('analyst')->post(route('results.store'), ['action' => 'analyze', 'sample_id' => $analysis->sample_id, 'results' => $this->resultRows('analyst', $analysis, 'analyze', 'inserted_value', '1')])->assertSessionHasNoErrors();
        $this->as('verifier')->post(route('results.store'), ['action' => 'verify', 'sample_id' => $analysis->sample_id, 'results' => $this->resultRows('verifier', $analysis, 'verify', 'verified_value', '1'), 'signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->people['verifier']->givePermissionTo(Permission::findOrCreate('approve_results', 'web'));
        $this->qualify($this->people['verifier'], 'approve_results');

        $this->as('verifier')->post(route('results.store'), ['action' => 'approve', 'sample_id' => $analysis->sample_id, 'results' => $this->resultRows('verifier', $analysis, 'approve', 'approved_value', '1'), 'signature' => self::SIGNATURE])
            ->assertSessionHasErrors('results');
        $this->assertSame(0, Result::query()->where('sample_id', $analysis->sample_id)->whereNotNull('approved_date')->count());
    }

    private function legacyScopeFixture(): array
    {
        [$entry, $analysis] = $this->registeredSample();
        $info = $entry->client_submitted_info;
        unset($info['required_parameters']);
        DB::table('sample_entries')->where('id', $entry->id)->update(['client_submitted_info' => json_encode($info)]);
        $this->people['approver']->givePermissionTo(Permission::findOrCreate('edit_analysis', 'web'));
        $this->as('approver');

        return [$entry->fresh(), $analysis];
    }

    public function test_missing_legacy_scope_has_an_explicit_review_page_and_controlled_recovery(): void
    {
        [$entry, $analysis] = $this->legacyScopeFixture();
        $response = $this->get(route('analysis.edit', $analysis))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Analysis/ScopeBlocked')->where('can_regularize', true)->has('proposal.scope.required_parameters', 2));
        $fingerprint = data_get($response->viewData('page'), 'props.proposal.fingerprint');
        $this->post(route('analysis.regularize-scope', $analysis), ['source_reference' => 'Original order 42',
            'reason' => 'Confirmed against the signed original order.', 'confirmation' => true, 'fingerprint' => $fingerprint])
            ->assertRedirect(route('analysis.edit', $analysis))->assertSessionHasNoErrors();
        $this->assertCount(2, $entry->fresh()->client_submitted_info['required_parameters']);
        $audit = DB::table('activity_log')->where('log_name', 'analytical_scope_regularization')->where('subject_id', $entry->id)->sole();
        $properties = json_decode($audit->properties, true);
        $this->assertSame('Original order 42', $properties['source_reference']);
        $this->assertArrayNotHasKey('required_parameters', $properties['old']);
        $this->assertCount(2, $properties['new']['required_parameters']);
        $this->assertSame($this->people['approver']->id, $properties['user_id']);
        $this->get(route('analysis.edit', $analysis))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Analysis/ResultsWorkflow'));
        $this->expectException(LogicException::class);
        $entry = $entry->fresh();
        $info = $entry->client_submitted_info;
        $info['required_parameters'] = [];
        $entry->update(['client_submitted_info' => $info]);
    }

    #[DataProvider('legacyScopeRefusals')]
    public function test_legacy_scope_recovery_refuses_unsafe_or_unconfirmed_changes(string $defect): void
    {
        [$entry, $analysis] = $this->legacyScopeFixture();
        $proposal = app(RegularizeMissingAnalyticalScope::class)->preview($this->lab->id, $analysis);
        $data = ['source_reference' => 'Original order 42', 'reason' => 'Confirmed against original order.', 'confirmation' => true, 'fingerprint' => $proposal['fingerprint']];
        if ($defect === 'trashed result') {
            $result = new Result;
            $result->forceFill(['sample_id' => $analysis->sample_id, 'parameter_id' => $this->profile->parameters->first()->id])->saveQuietly();
            $result->delete();
        } elseif ($defect === 'released certificate') {
            $certificate = app(AnalysisReportService::class)->ensureForCollectionProduct($entry->collectionProduct, $this->people['approver']->id);
            $certificate->forceFill(['validated_at' => now()])->saveQuietly();
            $certificate->delete();
        } elseif ($defect === 'existing scope') {
            DB::table('sample_entries')->where('id', $entry->id)->update(['client_submitted_info' => json_encode(array_replace($entry->client_submitted_info, $proposal['scope']))]);
        } elseif ($defect === 'changed catalogue') {
            $parameter = $this->profile->parameters->first();
            $parameter->update(['name' => 'Changed after review']);
        } elseif ($defect === 'changed lineage') {
            $analysis->update(['product_id' => null]);
        } elseif ($defect === 'foreign laboratory') {
            $this->peer->givePermissionTo(Permission::findOrCreate('edit_analysis', 'web'));
            $this->asPeer();
        } elseif ($defect === 'unqualified') {
            $this->people['approver']->personnelQualifications()->update(['is_active' => false]);
        } elseif ($defect === 'unconfirmed') {
            $data['confirmation'] = false;
        }
        $before = $entry->fresh()->client_submitted_info;
        $response = $this->post(route('analysis.regularize-scope', $analysis), $data);
        if ($defect === 'foreign laboratory') {
            $response->assertNotFound();
        } elseif ($defect === 'unqualified') {
            $response->assertForbidden();
        } else {
            $response->assertSessionHasErrors($defect === 'unconfirmed' ? 'confirmation' : 'scope');
        }
        $this->assertSame($before, $entry->fresh()->client_submitted_info);
        $this->assertSame(0, DB::table('activity_log')->where('log_name', 'analytical_scope_regularization')->where('subject_id', $entry->id)->count());
    }

    public static function legacyScopeRefusals(): array
    {
        return array_map(fn (string $defect): array => [$defect], ['trashed result', 'released certificate', 'existing scope', 'changed catalogue', 'changed lineage', 'foreign laboratory', 'unqualified', 'unconfirmed']);
    }

    private function catalogue(): void
    {
        $category = AnalysisCategory::query()->create(['name' => 'Físico-química E2E '.Str::random(4), 'code' => 'FQ-'.Str::random(6), 'department_id' => $this->department->id]);
        $matrix = Matrix::query()->create(['code' => 'AGUA-'.Str::random(6), 'description' => 'Água de processo E2E']);
        $this->profile = Profile::query()->create(['name' => 'Físico-química básica E2E', 'code' => 'PFQ-'.Str::random(6), 'category_id' => $category->id]);
        $refs = [];
        foreach (['unit' => Unit::class, 'protocol' => Protocol::class, 'standard' => Standard::class, 'nwp' => NormativeWorkProcedure::class] as $key => $class) {
            $reference = $class::query()->create(['name' => $key.' E2E '.Str::random(4), 'code' => strtoupper($key).'-'.Str::random(6)]);
            $refs[$key.'_id'] = $reference->id;
            $refs[$key.'_label'] = $reference->code;
        }
        $resultCategory = ResultCategory::query()->create(['name' => 'Categoria E2E '.Str::random(4)]);
        foreach (['pH a 20 °C', 'Condutividade'] as $name) {
            $parameter = Parameter::query()->create(['name' => $name.' E2E', 'code' => 'P-'.Str::random(6), 'active' => true]);
            $this->profile->parameters()->attach($parameter->id, [...$refs, 'category_id' => $resultCategory->id, 'category_label' => $resultCategory->name]);
        }
        $matrix->profiles()->attach($this->profile->id);
        $this->product = Product::query()->create(['name' => 'Água de processo E2E', 'matrix_id' => $matrix->id]);
    }

    #[DataProvider('incompleteInternalQualityScopes')]
    public function test_internal_quality_control_rejects_incomplete_issued_scope(string $defect): void
    {
        $settings = app(GeneralSettings::class);
        $originalMode = $settings->app_operation_mode;
        try {
            $settings->app_operation_mode = 'hybrid';
            $settings->save();
            $certificate = $this->approvedCertificate(true);
            $entry = $certificate->collection->sampleEntry;
            $analysis = Analysis::query()->where('cl_id', $certificate->cl_id)->sole();
            if ($defect === 'missing parameter') {
                $certificate->results->last()->delete();
            } else {
                $sample = Sample::query()->create(['cl_id' => $certificate->cl_id, 'sample_month' => now()->format('y/m')]);
                $analysis->replicate()->forceFill(['sample_id' => $sample->id, 'status' => false, 'init_date' => null, 'end_date' => null])->save();
            }
            $before = $entry->fresh()->client_submitted_info;
            $auditCount = DB::table('activity_log')->count();
            $this->as('reception')->get(route('vap_samples.show', $entry))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('workflowSummary.quality_control_release.can_release', false));
            $this->people['reception']->givePermissionTo(Permission::findOrCreate('edit_samples', 'web'));
            $this->as('reception')->patch(route('vap_samples.samples.internal-quality-control-decision', $entry), [
                'decision' => 'released', 'notes' => 'Attempt release with incomplete scope',
            ])->assertSessionHasErrors('decision');
            $this->assertSame($before, $entry->fresh()->client_submitted_info);
            $this->assertSame($auditCount, DB::table('activity_log')->count());
        } finally {
            $settings->app_operation_mode = $originalMode;
            $settings->save();
        }
    }

    public static function incompleteInternalQualityScopes(): array
    {
        return [['missing parameter'], ['empty root']];
    }

    public function test_internal_quality_control_audit_veto_rolls_back_decision_and_history(): void
    {
        $entry = VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'sample_type' => 'MATERIA_PRIMA',
            'client_submitted_info' => ['request_origin' => 'internal']]);
        $this->people['reception']->givePermissionTo(Permission::findOrCreate('edit_samples', 'web'));
        $before = $entry->client_submitted_info;
        $auditCount = DB::table('activity_log')->count();
        $dispatcher = ISOActivityLog::getEventDispatcher();
        ISOActivityLog::setEventDispatcher(clone $dispatcher);
        ISOActivityLog::creating(fn ($audit): ?bool => $audit->log_name === 'internal_quality_control' ? false : null);
        try {
            $this->withoutExceptionHandling()->as('reception')->patch(route('vap_samples.samples.internal-quality-control-decision', $entry), [
                'decision' => 'quarantined', 'notes' => 'Should roll back when audit is vetoed',
            ]);
            $this->fail('A missing audit must abort the decision.');
        } catch (LogicException $exception) {
            $this->assertSame('A auditoria da decisão de CQ não foi guardada.', $exception->getMessage());
        } finally {
            ISOActivityLog::setEventDispatcher($dispatcher);
        }
        $this->assertSame($before, $entry->fresh()->client_submitted_info);
        $this->assertSame($auditCount, DB::table('activity_log')->count());
        Notification::assertNothingSent();
    }

    public function test_completed_counteranalysis_no_longer_blocks_internal_quality_control_release(): void
    {
        $settings = app(GeneralSettings::class);
        $originalMode = $settings->app_operation_mode;
        try {
            $settings->app_operation_mode = 'hybrid';
            $settings->save();
            $certificate = $this->approvedCertificate(true);
            $entry = $certificate->collection->sampleEntry;
            $source = $certificate->results->first();
            $counter = CounterAnalysis::query()->create([
                'result_id' => $source->id, 'sample_id' => $source->sample_id,
                'cl_id' => $source->cl_id, 'status' => false,
            ]);
            $this->as('reception')->get(route('vap_samples.show', $entry))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('workflowSummary.quality_control_release.can_release', false)
                    ->where('workflowSummary.quality_control_release.totals.counter_analysis_requested', 1));

            $counter->update(['status' => true, 'end_date' => now()]);
            $this->assertFalse((bool) $source->fresh()->requested_counter_analysis);
            $this->as('reception')->get(route('vap_samples.show', $entry))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('workflowSummary.quality_control_release.can_release', true)
                    ->where('workflowSummary.quality_control_release.totals.counter_analysis_requested', 0));

            $source->update(['requested_counter_analysis' => true]);
            $this->as('reception')->get(route('vap_samples.show', $entry))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('workflowSummary.quality_control_release.can_release', false)
                    ->where('workflowSummary.quality_control_release.totals.counter_analysis_requested', 1));
        } finally {
            $settings->app_operation_mode = $originalMode;
            $settings->save();
        }
    }

    /** @return array{0: VAPSampleEntry, 1: Analysis} */
    private function registeredSample(bool $internal = false): array
    {
        $this->as('reception')->post(route('vap_samples.samples.store'), [
            'name' => 'Amostra directa E2E', 'sample_type' => $internal ? 'MATERIA_PRIMA' : 'AGUA', 'status' => 'POR_INICIAR',
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id, 'department_id' => $this->department->id,
            'lab_id' => $this->lab->id, 'received_at' => now()->toDateTimeString(),
            'client_submitted_info' => ['request_origin' => $internal ? 'internal' : 'client', 'collection_type' => 'direct', 'product_id' => $this->product->id,
                'matrix_id' => $this->product->matrix_id, 'requested_profile_ids' => [$this->profile->id]],
        ])->assertSessionHasNoErrors();
        $entry = VAPSampleEntry::query()->where('name', 'Amostra directa E2E')->latest('id')->firstOrFail();

        return [$entry, Analysis::query()->whereIn('sample_id', data_get($entry->client_submitted_info, 'linked_sample_ids', []))->sole()];
    }

    private function approvedCertificate(bool $internal = false): QualityCertificate
    {
        [$entry, $analysis] = $this->registeredSample($internal);
        $stages = [['analyst', 'analyze', 'inserted_value'], ['verifier', 'verify', 'verified_value'], ['approver', 'approve', 'approved_value']];
        foreach ($stages as [$role, $action, $field]) {
            $this->as($role)->post(route('results.store'), ['action' => $action, 'sample_id' => $analysis->sample_id,
                'results' => $this->resultRows($role, $analysis, $action, $field, '5'), 'signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        }

        return app(AnalysisReportService::class)->ensureForCollectionProduct($entry->collectionProduct, $this->people['releaser']->id);
    }

    /** @return array<int, array<string, mixed>> */
    private function resultRows(string $role, Analysis $analysis, string $action, string $field, string $value): array
    {
        $rows = $this->as($role)->getJson(route('results.getDefaultResultsData', ['sample_id' => $analysis->sample_id, 'action' => $action]))
            ->assertOk()->json();
        $this->assertNotEmpty($rows);

        $review = $action === 'analyze' ? [] : ['uncertainty_value' => '0.1'];

        return array_map(fn (array $row): array => [...$row, $field => $value, ...$review], $rows);
    }

    private function dossierStage(VAPProposal $proposal): string
    {
        $response = $this->as('commercial')->get(route('laboratory-workflow.index'))->assertOk();

        return (string) data_get(collect(data_get($response->viewData('page'), 'props.dossiers', []))->firstWhere('id', $proposal->id), 'stage.key');
    }

    private function qualify(User $user, string $capability): void
    {
        PersonnelQualification::query()->updateOrCreate(
            ['lab_id' => $this->lab->id, 'user_id' => $user->id, 'capability' => $capability, 'department_id' => $this->department->id],
            ['qualified_by_id' => $user->id, 'authorized_from' => now()->subDay()->toDateString(), 'authorized_until' => now()->addYear()->toDateString(),
                'training_completed_at' => now()->subDay()->toDateString(), 'training_reference' => 'E2E-'.$capability, 'is_active' => true],
        );
    }

    private function as(string $role): static
    {
        return $this->actingAs($this->people[$role])->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function asPeer(): static
    {
        return $this->actingAs($this->peer)->withSession(['active_lab_id' => $this->peerLab->id]);
    }
}
