<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Services\RiskConnections;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class ComplaintFollowUpTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private User $reviewer;

    private Complaint $case;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-12-21 10:00:00'));
        Role::findOrCreate('admin', 'web');
        $this->reviewer = $this->member(['view_occurrences', 'edit_occurrences']);
        $this->postJson(route('complaints.store'), [
            'title' => 'Atraso na emissão', 'description' => 'Relatório em atraso.', 'category' => 'delay',
            'severity' => 'high', 'confidentiality_level' => 'internal', 'reported_by_name' => 'Carla Jorge',
        ])->assertRedirect();
        $this->case = Complaint::where('lab_id', $this->lab->id)->sole();
        $this->step('acknowledge', ['severity' => 'high', 'assigned_to_id' => $this->operator->id, 'category' => 'delay', 'response_due_on' => '2026-12-24'])->assertRedirect();
    }

    private function step(string $operation, array $fields = []): TestResponse
    {
        return $this->postJson(route('complaints.work', $this->case), [
            'revision' => $this->case->refresh()->revision(), 'operation' => $operation, ...$fields,
        ]);
    }

    private function page(): array
    {
        return data_get($this->get(route('complaints.show', $this->case))->assertOk()->viewData('page'), 'props');
    }

    private function answer(): void
    {
        $this->step('propose', [
            'investigation' => 'Foram revistas as datas de expedição.', 'outcome' => 'upheld',
            'root_cause' => 'A lista estava incompleta.', 'corrective_action' => 'Reenvio efectuado.',
            'response' => 'O relatório seguiu hoje.', 'reviewer_id' => $this->reviewer->id,
        ])->assertRedirect();
        $this->actingAs($this->reviewer);
        $this->step('approve', ['independent' => true, 'follow_up_on' => '2026-12-28'])->assertJsonValidationErrors('channel');
        $this->step('approve', ['independent' => true, 'channel' => 'phone', 'follow_up_on' => '2026-12-28'])->assertRedirect();
        $this->actingAs($this->operator);
    }

    private function close(?string $revision = null): TestResponse
    {
        return $this->step('close', ['closure_basis' => 'confirmed_offline', 'reason' => 'Confirmado por telefone.',
            'sources_revision' => $revision ?? $this->page()['dependencies']['revision']]);
    }

    public function test_a_manual_contact_can_retain_private_evidence_and_print_its_history(): void
    {
        Storage::fake('local');
        $this->step('message', [
            'body' => 'Contacto telefónico com a cliente.',
            'attachment_files' => [UploadedFile::fake()->createWithContent('registo.txt', 'Recebido por telefone.')],
        ])->assertRedirect();
        $this->assertTrue($this->case->refresh()->manifest(true)->isEmpty());
        $this->assertSame('registo.txt', $this->case->manifest()->sole()['name']);
        $this->answer();
        $this->close()->assertRedirect();
        $pdf = $this->get(route('complaints.pdf', $this->case))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->actingAs($this->member())->get(route('complaints.pdf', $this->case))->assertForbidden();
    }

    public function test_a_case_created_from_the_dossier_stays_linked_without_a_reference_in_its_description(): void
    {
        $source = data_get($this->get(route('vap_non_conformities.create', ['complaint' => $this->case->id]))->assertOk()
            ->viewData('page'), 'props.prefill.source');
        $this->assertSame('complaint', $source['kind']);
        $form = Arr::only($source, ['kind', 'id', 'revision']);
        $case = $this->openCase(['source' => $form]);
        $this->assertSame($this->case->reference, $this->dossier()['linkedComplaints'][0]['reference']);
        $this->assertSame($case->nc_number, $this->page()['links'][0]['reference']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $form])->assertJsonValidationErrors('source');
        $this->assertSame(1, VAPNonConformity::where('lab_id', $this->lab->id)->count());
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->answer();
        $this->assertSame('resolved', $this->case->refresh()->status);
        $old = $this->page()['dependencies']['revision'];
        $this->close()->assertJsonValidationErrors('sources_revision');
        $this->investigate();
        $action = $this->implement();
        $this->assertSame($action->id, $this->page()['links'][0]['actions'][0]['id']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->close()->assertJsonValidationErrors('sources_revision');
        $this->transition('close')->assertRedirect();
        $this->close($old)->assertJsonValidationErrors('sources_revision');
        $this->close()->assertRedirect();
        $this->assertFalse($this->page()['dependencies']['outdated']);
        $this->get(route('complaints.pdf', $this->case))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->transition('reopen')->assertRedirect();
        $this->assertTrue($this->page()['dependencies']['outdated']);
        $this->assertSame('Rever encerramento', $this->dossier()['linkedComplaints'][0]['stage']);
        $this->get(route('complaints.index', ['scope' => 'recheck']))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('queues.recheck', 1)->where('board.closed.records.0.outdated', true)->where('complaints.data.0.outdated', true));
        $agenda = collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->where('tool', 'complaints')->sole();
        $this->assertSame($this->case->reference, $agenda['reference']);
        $this->step('reopen', ['reason' => 'Eficácia a rever', 'response_due_on' => today()->addWeek()->toDateString()])->assertRedirect();
        $this->assertFalse($this->page()['dependencies']['outdated']);
    }

    public function test_existing_corrective_action_is_protected_until_a_reasoned_unlink(): void
    {
        $case = $this->openCase(['actions' => [['corrective_action' => 'Rever lista.']]]);
        $action = $case->actions()->sole();
        $source = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'corrective_action', $action->id);
        $link = ['source_type' => 'corrective_action', 'source_id' => $action->id, 'source_stamp' => $source['stamp']];
        $this->step('link', [...$link, 'source_stamp' => str_repeat('a', 64)])->assertJsonValidationErrors('source_id');
        $this->step('link', $link)->assertRedirect();
        $this->step('link', $link)->assertJsonValidationErrors('source_id');
        $this->assertSame($action->id, $this->dossier()['linkedComplaints'][0]['action_id']);
        $this->work('withdraw', ['action_id' => $action->id, 'evidence' => 'Retirada justificada.'])->assertJsonValidationErrors('action_id');
        $this->putJson(route('vap_non_conformities.update', $case), [
            ...$this->payload(), 'nc_number' => $case->nc_number, 'workflow_revision' => $case->fresh()->workflow_revision, 'actions' => [],
        ])->assertJsonValidationErrors('actions');
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->step('unlink', $link)->assertJsonValidationErrors('reason');
        $this->step('unlink', [...$link, 'reason' => 'Associada por engano.'])->assertRedirect();
        $this->assertSame([], $this->dossier()['linkedComplaints']);
        $this->work('withdraw', ['action_id' => $action->id, 'evidence' => 'Retirada justificada.'])->assertRedirect();
    }

    public function test_a_direct_action_can_be_verified_before_its_entire_case_closes(): void
    {
        $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $source = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'corrective_action', $action->id);
        $this->step('link', ['source_type' => 'corrective_action', 'source_id' => $action->id, 'source_stamp' => $source['stamp']])->assertRedirect();
        $this->answer();
        $this->close()->assertJsonValidationErrors('sources_revision');
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->close()->assertRedirect();
        $this->assertFalse($this->page()['dependencies']['outdated']);
        $this->transition('close')->assertRedirect();
        $this->assertFalse($this->page()['dependencies']['outdated']);
    }

    public function test_a_stale_or_foreign_case_cannot_change_the_selected_laboratory(): void
    {
        $before = $this->case->revision();
        $this->step('note', ['reason' => 'Verifiquei a lista.'])->assertRedirect();
        $this->step('note', ['reason' => 'Outra nota.', 'revision' => $before])->assertJsonValidationErrors('revision');
        $this->putJson(route('complaints.update', $this->case), ['status' => 'in_review'])->assertJsonValidationErrors('status');
        $this->step('link', ['source_type' => 'complaint', 'source_id' => $this->case->id, 'source_stamp' => $before])->assertJsonValidationErrors('source_type');
        $lab = VAPLab::factory()->create();
        $other = $this->member(['view_occurrences', 'edit_occurrences'], $lab);
        $this->actingAs($other)->withSession(['active_lab_id' => $lab->id]);
        $this->step('note', ['reason' => 'Não permitido.'])->assertNotFound();
        $this->get(route('complaints.pdf', $this->case))->assertNotFound();
        $this->get(route('complaints.file', [$this->case, 42]))->assertNotFound();
        $this->get(route('complaints.index'))->assertInertia(fn (Assert $p) => $p->where('stats.total', 0));
    }
}
