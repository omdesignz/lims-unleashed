<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\PersonnelQualification;
use App\Models\ReportStudioTemplate;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class QmsModuleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_document_coverage_does_not_count_drafts_future_approvals_or_peer_documents_as_effective(): void
    {
        $user = $this->verifiedAdmin();
        $labId = (int) DB::table('lab_user')->where('user_id', $user->id)->value('lab_id');
        $base = ['lab_id' => $labId, 'name' => 'Quality coverage QA', 'type' => 'file', 'created_by' => $user->id, 'modified_at' => now(), 'is_controlled' => true, 'archived' => false];
        VAPFile::create($base + ['status' => 'draft']);
        VAPFile::create($base + ['status' => 'approved', 'approved_at' => now()->addDay(), 'effective_at' => now()->subDay()]);
        VAPFile::create($base + ['status' => 'effective', 'effective_at' => now()->subDay()]);
        VAPFile::create($base + ['status' => 'approved', 'approved_at' => now(), 'effective_at' => now()->addDay()]);
        VAPFile::create($base + ['status' => 'effective', 'approved_at' => now(), 'effective_at' => now()->subDay()]);
        VAPFile::create(array_replace($base, ['lab_id' => VAPLab::factory()->create()->id, 'status' => 'effective', 'approved_at' => now(), 'effective_at' => now()->subDay()]));
        $this->actingAs($user)->get(route('qms.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('coverage.controlled_documents', 5)->where('coverage.effective_controlled_documents', 1));
    }

    public function test_document_review_window_includes_day_45_but_excludes_archives_folders_and_obsolete_files(): void
    {
        $this->freezeTime();
        $user = $this->verifiedAdmin();
        $labId = DB::table('lab_user')->where('user_id', $user->id)->value('lab_id');
        $file = [
            'lab_id' => $labId, 'name' => 'Revisão SGQ', 'type' => 'file',
            'created_by' => $user->id, 'modified_at' => now(), 'archived' => false,
            'review_due_at' => today()->addDays(45)->endOfDay(),
        ];
        $due = VAPFile::create($file);
        $late = VAPFile::create(['review_due_at' => today()->subDay()] + $file);
        VAPFile::create(['review_due_at' => today()->addDays(46)] + $file);
        VAPFile::create(['type' => 'folder'] + $file);
        VAPFile::create(['archived' => true] + $file);
        VAPFile::create(['obsolete_at' => now()] + $file);

        $this->actingAs($user)->get(route('qms.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.documents_due_review', 2)
            ->has('dueDocumentReviews', 2)
            ->where('dueDocumentReviews.0.id', $late->id)
            ->where('dueDocumentReviews.1.id', $due->id));
    }

    public function test_empty_quality_registers_show_missing_coverage_in_the_active_lab(): void
    {
        $user = $this->verifiedAdmin();
        $labId = (int) DB::table('lab_user')->where('user_id', $user->id)->value('lab_id');
        $peer = VAPLab::factory()->create();
        PersonnelQualification::create(['lab_id' => $peer->id, 'user_id' => $user->id, 'capability' => '*', 'is_active' => true]);
        $this->actingAs($user)->get(route('qms.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('coverage.active_staff', 1)->where('coverage.staff_without_valid_qualification', 1)
                ->where('coverage.equipment_records', 0)->where('coverage.controlled_documents', 0));

        PersonnelQualification::create(['lab_id' => $labId, 'user_id' => $user->id, 'capability' => 'insert_results',
            'authorized_until' => today(), 'is_active' => true]);
        $this->get(route('qms.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('coverage.staff_with_valid_qualification', 1)->where('coverage.staff_without_valid_qualification', 0));
    }

    private function verifiedAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        return $user;
    }

    public function test_admin_can_open_qms_and_related_pages(): void
    {
        $user = $this->verifiedAdmin();

        $this->actingAs($user)->get(route('qms.index'))->assertOk();
        $this->actingAs($user)->get(route('responsibility-matrix.index'))->assertOk();
        $this->actingAs($user)->get(route('uncertainty-sources.index'))->assertOk();
    }

    public function test_qms_related_breadcrumbs_use_professional_module_labels(): void
    {
        $user = $this->verifiedAdmin();

        $checks = [
            route('qms.index') => 'SGQ',
            route('supplier-assessments.index') => 'Avaliações de fornecedores',
            route('responsibility-matrix.index') => 'Matriz de responsabilidades',
            route('uncertainty-sources.index') => 'Incerteza de medição',
            route('report-studios.index') => 'Estúdios de relatórios',
        ];

        foreach ($checks as $url => $expectedTitle) {
            $response = $this->actingAs($user)->get($url);

            $response->assertOk();

            $this->assertSame($expectedTitle, data_get($response->viewData('page'), 'props.breadcrumbs.0.title'));
            $this->assertTrue(data_get($response->viewData('page'), 'props.breadcrumbs.0.current'));
        }
    }

    public function test_admin_can_create_proposal_report_studio_template(): void
    {
        $user = $this->verifiedAdmin();

        $this->actingAs($user)->post(route('report-studios.store'), [
            'name' => 'Proposal Studio Premium',
            'studio_type' => 'proposal',
            'renderer' => 'internal',
            'status' => 'active',
            'is_default' => true,
            'theme_preset' => 'corporate',
            'description' => 'Template para propostas multipágina.',
            'layout_schema' => [
                'first_page_header_html' => '<div>Header</div>',
                'default_header_html' => '<div>Repeat</div>',
                'footer_html' => '<div>Footer</div>',
            ],
            'export_settings' => [
                'paper_size' => 'A4',
                'orientation' => 'P',
            ],
        ])->assertRedirect();

        $this->assertDatabaseHas('report_studio_templates', [
            'name' => 'Proposal Studio Premium',
            'studio_type' => 'proposal',
            'status' => 'active',
        ]);

        $this->assertNotNull(ReportStudioTemplate::resolveDefaultFor('proposal'));
    }

    public function test_qms_dashboard_surfaces_competence_follow_up_signals(): void
    {
        $user = $this->verifiedAdmin();
        $department = Department::query()->create(['name' => 'QMS competence '.Str::random(8)]);

        PersonnelQualification::query()->create([
            'lab_id' => DB::table('lab_user')->where('user_id', $user->id)->value('lab_id'),
            'user_id' => $user->id,
            'capability' => 'Verificação de resultados '.Str::upper(Str::random(5)),
            'department_id' => $department->id,
            'qualified_by_id' => $user->id,
            'authorized_from' => now()->subMonths(10)->toDateString(),
            'authorized_until' => now()->addDays(15)->toDateString(),
            'training_completed_at' => now()->subMonths(11)->toDateString(),
            'training_reference' => 'CERT-QMS-001',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('qms.index'));

        $response->assertOk();

        $page = $response->viewData('page');

        $this->assertSame(1, data_get($page, 'props.summary.expiring_qualifications'));
        $this->assertSame('CERT-QMS-001', data_get($page, 'props.renewalReadyQualifications.0.training_reference'));
        $this->assertSame('overdue', data_get($page, 'props.qualificationFollowUps.0.follow_up_state'));
    }

    public function test_qms_dashboard_surfaces_receiving_non_conformities(): void
    {
        $user = $this->verifiedAdmin();
        $department = Department::query()->create(['name' => 'QMS receiving '.Str::random(8)]);

        VAPNonConformity::query()->create([
            'lab_id' => DB::table('lab_user')->where('user_id', $user->id)->value('lab_id'),
            'department_id' => $department->id,
            'nc_number' => 'NC-REC-0001',
            'title' => 'Desvio na recepção de reagente',
            'description' => 'Material recebido com dano visível.',
            'status' => 'opened',
            'severity' => 'high',
            'category' => 'quality',
            'reported_by' => $user->name,
            'reported_by_id' => $user->id,
            'reported_at' => now(),
            'occurrence_area' => 'procurement_receipt',
            'batch_number' => 'PO-2026-001',
        ]);

        $response = $this->actingAs($user)->get(route('qms.index'));

        $response->assertOk();

        $page = $response->viewData('page');

        $this->assertSame(1, data_get($page, 'props.summary.receiving_non_conformities_open'));
        $this->assertSame('Desvio na recepção de reagente', data_get($page, 'props.receivingNonConformities.0.title'));
    }

    public function test_user_edit_page_shows_competence_monitoring_panel(): void
    {
        $admin = $this->verifiedAdmin();
        $targetUser = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        DB::table('lab_user')->insert([
            'lab_id' => DB::table('lab_user')->where('user_id', $admin->id)->value('lab_id'),
            'user_id' => $targetUser->id,
        ]);
        $department = Department::query()->create(['name' => 'QMS user competence '.Str::random(8)]);

        PersonnelQualification::query()->create([
            'lab_id' => DB::table('lab_user')->where('user_id', $admin->id)->value('lab_id'),
            'user_id' => $targetUser->id,
            'capability' => 'Leitura cromatográfica',
            'department_id' => $department->id,
            'qualified_by_id' => $admin->id,
            'authorized_from' => now()->subMonths(8)->toDateString(),
            'authorized_until' => now()->addDays(20)->toDateString(),
            'training_completed_at' => now()->subMonths(9)->toDateString(),
            'training_reference' => 'CERT-USER-020',
            'is_active' => true,
            'notes' => 'Agendar reciclagem interna antes da renovação.',
        ]);

        $response = $this->actingAs($admin)->get(route('users.edit', ['user' => $targetUser->id]));

        $response->assertOk();

        $page = $response->viewData('page');

        $this->assertSame(1, data_get($page, 'props.competenceSummary.total'));
        $this->assertSame('CERT-USER-020', data_get($page, 'props.record.personnel_qualifications.0.training_reference'));
        $this->assertSame('Agendar reciclagem interna antes da renovação.', data_get($page, 'props.record.personnel_qualifications.0.notes'));
    }

    public function test_a_qualification_follow_up_is_late_only_after_its_day(): void
    {
        $state = fn (int $days): string => (new PersonnelQualification(['authorized_until' => today()->addDays($days)]))->followUpState();

        $this->assertSame('overdue', $state(29));
        $this->assertSame('due_soon', $state(30));
        $this->assertSame('scheduled', $state(60));
    }
}
