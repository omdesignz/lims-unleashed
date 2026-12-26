<?php

namespace Tests\Feature;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Notifications\OperationalNotification;
use App\Support\QualityAgenda;
use App\Support\QualityModuleNotifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class InternalAuditWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected setUpCases;
    }

    private InternalAudit $audit;

    protected function setUp(): void
    {
        $this->setUpCases();
        $this->operator->givePermissionTo(Permission::findOrCreate('manage_audits', 'web'));
        $this->audit = InternalAudit::factory()->create([
            'lab_id' => $this->lab->id, 'lead_auditor_id' => $this->operator->id, 'title' => 'Emissão de relatórios',
            'planned_from' => today(), 'planned_until' => today()->addDay(), 'status' => InternalAudit::RUNNING, 'started_at' => now(),
        ])->refresh();
    }

    private function finding(string $verdict = 'nonconform'): AuditCheck
    {
        return AuditCheck::factory()->create([
            'lab_id' => $this->lab->id, 'audit_id' => $this->audit->id, 'verdict' => $verdict,
            'question' => 'Os modelos usados estão actualizados?', 'evidence' => 'Dois relatórios na versão anterior.',
            'answered_by_id' => $this->operator->id, 'answered_at' => now(),
        ])->refresh();
    }

    /** @return array{kind:string,id:int,revision:string} */
    private function source(AuditCheck $check): array
    {
        $page = $this->get(route('vap_non_conformities.create', ['audit_check' => $check->id]))->assertOk()->viewData('page');
        $this->assertStringContainsString($check->question, data_get($page, 'props.prefill.description'));
        $this->assertSame($check->findingUrl(), data_get($page, 'props.prefill.source.url'));

        return Arr::only(data_get($page, 'props.prefill.source'), ['kind', 'id', 'revision']);
    }

    /** @param array<string,mixed> $input */
    private function follow(AuditCheck $check, string $operation, array $input = []): TestResponse
    {
        $current = $check->fresh();

        return $this->postJson(route('internal-audits.checks.follow-up', [$current->audit_id, $current->id]), [
            'operation' => $operation, 'note' => 'Revistos os registos de Dezembro.', 'context_lab_id' => $this->lab->id,
            'revision' => $current->revision(), ...($current->non_conformity_id ? ['case_revision' => $current->nonConformity->workflow_revision] : []),
            ...$input,
        ]);
    }

    private function report(?string $revision = null): TestResponse
    {
        return $this->postJson(route('internal-audits.close', $this->audit), [
            'context_lab_id' => $this->lab->id, 'revision' => $revision ?? $this->audit->fresh()->revision(), 'conclusion' => 'Concluída com desvios.',
        ]);
    }

    /** @return array<string,mixed> */
    private function row(AuditCheck $check): array
    {
        $page = $this->get($check->findingUrl())->assertOk()->viewData('page');
        $this->assertSame($check->id, data_get($page, 'props.selectedFinding'));

        return collect(data_get($page, 'props.checks'))->firstWhere('id', $check->id);
    }

    public function test_a_report_can_be_issued_while_follow_up_tracks_failed_effectiveness_new_work_and_reopening(): void
    {
        $check = $this->finding();
        $this->report()->assertJsonValidationErrors('audit');
        $source = $this->source($check);
        $case = $this->openCase(['source' => $source, 'description' => 'Texto alterado sem a referência.']);
        $this->assertSame($case->id, $check->fresh()->non_conformity_id);
        $this->assertSame($check->reference(), $this->dossier()['auditFindings'][0]['reference']);
        $this->get(route('vap_non_conformities.create', ['audit_check' => $check->id]))->assertInertia(fn (Assert $page) => $page->where('prefill.source.existing.number', $case->nc_number));
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('source');
        $this->assertSame(1, VAPNonConformity::where('lab_id', $this->lab->id)->count());
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->report()->assertRedirect();
        $this->assertSame(InternalAudit::CLOSED, $this->audit->fresh()->status);
        $this->follow($check, 'plan', ['owner_id' => $this->operator->id, 'due_on' => today()->subDay()->toDateString()])->assertRedirect();
        $this->assertTrue($this->row($check)['follow_up']['late']);
        $this->follow($check, 'complete')->assertJsonValidationErrors('operation');
        $this->follow($check, 'unlink')->assertJsonValidationErrors('operation');
        $this->investigate();
        $action = $this->implement();
        $this->assertSame('resolve', $this->row($check)['follow_up']['stage']);
        $this->transition('resolve')->assertRedirect();
        $this->assertSame('verify', $this->row($check)['follow_up']['stage']);
        $this->transition('verify', ['checks' => [$this->assessment($action, false)]])->assertRedirect();
        $row = $this->row($check);
        $this->assertSame('rework', $row['follow_up']['stage']);
        $this->assertSame('ineffective', $row['non_conformity']['actions'][0]['stage']);
        $this->assertSame('Nova divergência na revisão.', $row['non_conformity']['actions'][0]['evidence']);
        $this->follow($check, 'complete')->assertUnprocessable();
        $this->implement(['action_id' => $action->id, 'reason' => 'Nova revisão dos modelos.']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->assertSame('close', $this->row($check)['follow_up']['stage']);
        $this->follow($check, 'complete')->assertUnprocessable();
        $this->transition('close')->assertRedirect();
        $row = $this->row($check);
        $this->assertTrue($row['follow_up']['ready']);
        $this->assertSame(1, $row['non_conformity']['effective']);
        $this->get(route('internal-audits.index', ['queue' => 'review', 'year' => 2020]))->assertInertia(fn (Assert $page) => $page
            ->where('followUp.counts.review', 1)->where('followUp.counts.late', 1)->where('findings.0.id', $check->id));
        $this->follow($check, 'complete', ['case_revision' => 0])->assertJsonValidationErrors('case_revision');
        $this->follow($check, 'complete')->assertRedirect();
        $this->assertTrue($this->row($check)['follow_up']['done']);
        $this->get(route('internal-audits.index'))->assertInertia(fn (Assert $page) => $page->where('followUp.counts.all', 0));
        $this->assertSame([$action->id], $check->fresh()->follow_up_history[2]['case']['actions']);
        $this->assertStringStartsWith('%PDF', $this->get(route('internal-audits.pdf', $this->audit))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent());
        $this->transition('reopen')->assertRedirect();
        $this->assertTrue($this->row($check)['follow_up']['review_outdated']);
        $this->assertFalse($this->dossier()['auditFindings'][0]['follow_up']['done']);
        $this->get(route('internal-audits.index'))->assertInertia(fn (Assert $page) => $page->where('followUp.counts.all', 1));
        $this->follow($check, 'complete')->assertUnprocessable();
        $this->assertSame(InternalAudit::CLOSED, $this->audit->fresh()->status);
    }

    public function test_a_repeat_plan_reuses_only_questions_and_a_changed_checklist_blocks_stale_signatures(): void
    {
        $check = $this->finding('observation');
        $this->follow($check, 'complete')->assertRedirect();
        $newLead = $this->member(['manage_audits']);
        $input = ['title' => 'Novo ciclo', 'kind' => 'internal', 'objectives' => 'Rever a emissão.', 'agenda' => '09h · Entrevista',
            'planned_from' => today()->addMonth()->toDateString(), 'planned_until' => today()->addMonth()->toDateString(),
            'lead_auditor_id' => $newLead->id, 'context_lab_id' => $this->lab->id, 'copy_from' => $this->audit->id,
            'copy_revision' => $this->audit->fresh()->revision(), 'clauses' => ['4.2']];
        $this->postJson(route('internal-audits.store'), [...$input, 'auditor_ids' => [$newLead->id]])->assertJsonValidationErrors('auditor_ids');
        $foreign = InternalAudit::factory()->create();
        $this->postJson(route('internal-audits.store'), [...$input, 'copy_from' => $foreign->id])->assertNotFound();
        $this->postJson(route('internal-audits.store'), $input)->assertRedirect();
        $repeat = InternalAudit::where('lab_id', $this->lab->id)->where('title', 'Novo ciclo')->sole();
        $this->assertSame('09h · Entrevista', $repeat->agenda);
        $this->assertCount(3, $repeat->checks);
        $copy = $repeat->checks->first();
        $this->assertSame($check->question, $copy->question);
        foreach (['answered_by_id', 'answered_at', 'verdict', 'evidence', 'non_conformity_id', 'follow_up_history', 'followed_up_at'] as $field) {
            $this->assertNull($copy->{$field});
        }
        Notification::assertSentTo($newLead, OperationalNotification::class, fn ($notice): bool => $notice->payload['key'] === 'quality.audit.scheduled' && $notice->shouldSend($newLead, 'database'));
        $this->follow($check, 'reopen')->assertRedirect();
        $this->report($input['copy_revision'])->assertJsonValidationErrors('revision');
        $this->postJson(route('internal-audits.store'), $input)->assertJsonValidationErrors('copy_from');
        $this->assertSame(2, InternalAudit::where('lab_id', $this->lab->id)->count());
        $this->assertSame(InternalAudit::RUNNING, $this->audit->fresh()->status);
    }

    public function test_first_answer_requires_a_lead_and_a_finding_with_follow_up_preserves_the_original_evidence(): void
    {
        $this->audit->update(['status' => InternalAudit::PLANNED, 'started_at' => null, 'lead_auditor_id' => null]);
        $route = route('internal-audits.checks.store', $this->audit);
        $input = ['context_lab_id' => $this->lab->id, 'question' => 'Está aprovado?', 'verdict' => 'observation', 'evidence' => 'Falta comprovar o envio.'];
        $this->postJson($route, $input)->assertJsonValidationErrors('audit');
        $this->assertSame(0, $this->audit->checks()->count());
        $this->audit->update(['lead_auditor_id' => $this->operator->id]);
        $this->postJson($route, $input)->assertRedirect();
        $check = $this->audit->checks()->sole();
        $this->assertSame(InternalAudit::RUNNING, $this->audit->fresh()->status);
        $this->follow($check, 'note')->assertRedirect();
        $input['revision'] = $check->fresh()->revision();
        $this->putJson(route('internal-audits.checks.update', [$this->audit, $check]), [...$input, 'verdict' => 'conform'])->assertJsonValidationErrors('audit');
        $this->deleteJson(route('internal-audits.checks.destroy', [$this->audit, $check]), $input)->assertJsonValidationErrors('audit');
        $this->postJson(route('internal-audits.cancel', $this->audit), ['context_lab_id' => $this->lab->id, 'revision' => $this->audit->fresh()->revision(), 'reason' => 'Mudança'])->assertJsonValidationErrors('audit');
        $this->assertSame('observation', $check->fresh()->verdict);
        $this->assertSame('Falta comprovar o envio.', $check->fresh()->evidence);
    }

    public function test_assigned_reviewers_can_add_notes_but_only_managers_conclude_and_reopen_with_evidence(): void
    {
        $check = $this->finding('opportunity');
        $reviewer = $this->member(['view_occurrences']);
        $other = $this->member(['view_occurrences']);
        $plan = ['owner_id' => $reviewer->id, 'due_on' => today()->addDays(3)->toDateString()];
        $this->follow($check, 'plan', [...$plan, 'owner_id' => $this->member()->id])->assertJsonValidationErrors('owner_id');
        $this->follow($check, 'plan', [...$plan, 'owner_id' => $this->member(['manage_audits'], VAPLab::factory()->create())->id])->assertJsonValidationErrors('owner_id');
        $this->follow($check, 'plan', [...$plan, 'context_lab_id' => 99999])->assertJsonValidationErrors('context_lab_id');
        $this->follow($check, 'plan', $plan)->assertRedirect();
        $notice = Notification::sent($reviewer, OperationalNotification::class)->sole();
        $this->assertSame($check->findingUrl(), $notice->payload['action_url']);
        $this->assertTrue($notice->shouldSend($reviewer, 'database'));
        $this->assertFalse($notice->shouldSend($other, 'database'));
        $this->actingAs($other)->follow($check, 'note')->assertForbidden();
        $this->actingAs($reviewer);
        $this->assertTrue($this->row($check)['can_note']);
        $this->follow($check, 'note', ['revision' => $check->revision()])->assertJsonValidationErrors('revision');
        $this->follow($check, 'note')->assertRedirect();
        $this->follow($check, 'complete')->assertForbidden();
        $this->get(route('internal-audits.index', ['queue' => 'mine']))->assertInertia(fn (Assert $page) => $page->where('followUp.counts.mine', 1)->where('findings.0.id', $check->id));
        $item = collect(app(QualityAgenda::class)->items($reviewer, $this->lab->id))->firstWhere('reference', $check->reference());
        $this->assertSame($check->findingUrl(), $item['url']);
        $this->assertSame($plan['due_on'], $item['due']);
        $this->actingAs($this->operator);
        $this->follow($check, 'complete', ['note' => ' '])->assertJsonValidationErrors('note');
        $this->follow($check, 'complete')->assertRedirect();
        $this->follow($check, 'note')->assertUnprocessable();
        $this->assertFalse($notice->shouldSend($reviewer, 'database'));
        $this->assertTrue($this->row($check)['follow_up']['done']);
        $this->follow($check, 'reopen', ['note' => 'Nova ocorrência na revisão.'])->assertRedirect();
        $this->assertSame(['plan', 'note', 'complete', 'reopen'], array_column($check->fresh()->follow_up_history, 'operation'));
        $this->assertFalse($this->row($check)['follow_up']['done']);
        $this->withSession(['impersonate' => 1])->follow($check, 'plan', $plan)->assertForbidden();
    }

    public function test_a_named_link_is_authorised_versioned_and_never_derived_from_new_case_text(): void
    {
        $check = $this->finding();
        $case = $this->openCase(['description' => 'Também foi citada a '.$check->reference()]);
        $this->assertNull($this->row($check)['non_conformity']);
        $this->report()->assertJsonValidationErrors('audit');
        $link = ['non_conformity_id' => $case->id, 'case_revision' => 0];
        $this->follow($check, 'link', [...$link, 'case_revision' => 4])->assertJsonValidationErrors('case_revision');
        $this->putJson(route('internal-audits.checks.update', [$this->audit, $check]), [
            'question' => $check->question, 'revision' => $check->revision(), 'context_lab_id' => $this->lab->id, ...$link,
        ])->assertJsonValidationErrors('non_conformity_id');
        $foreign = VAPNonConformity::create([...$this->payload(), 'lab_id' => VAPLab::factory()->create()->id, 'assigned_to_id' => null]);
        $this->follow($check, 'link', [...$link, 'non_conformity_id' => $foreign->id])->assertJsonValidationErrors('non_conformity_id');
        $case->delete();
        $this->follow($check, 'link', $link)->assertJsonValidationErrors('non_conformity_id');
        $case->restore();
        $manager = $this->member(['manage_audits']);
        $this->actingAs($manager)->follow($check, 'link', $link)->assertForbidden();
        $this->actingAs($this->operator);
        $this->get(route('internal-audits.show', [$this->audit, 'candidate' => $case->nc_number]))->assertInertia(fn (Assert $p) => $p
            ->has('nonConformities', 1)->where('nonConformities.0.id', $case->id));
        $this->follow($check, 'link', $link)->assertRedirect();
        $this->assertSame($case->id, $check->fresh()->non_conformity_id);
        $this->assertSame(0, $case->fresh()->workflow_revision);
        $this->actingAs($manager);
        $row = $this->row($check);
        $this->assertNull($row['non_conformity']);
        $this->assertSame('linked', $row['follow_up']['stage']);
        $this->assertNull($row['follow_up']['next_due']);
        $this->assertFalse($row['follow_up']['ready']);
        $this->assertArrayNotHasKey('case', $row['follow_up']['history'][0]);
        $this->actingAs($this->operator);
        $this->follow($check, 'link', $link)->assertUnprocessable();
        $this->follow($check, 'unlink', ['note' => 'Erro de referência.'])->assertRedirect();
        $this->assertNull($check->fresh()->non_conformity_id);
        $this->assertSame('opened', $case->fresh()->status);
        $this->assertSame(['link', 'unlink'], array_column($check->fresh()->follow_up_history, 'operation'));
    }

    public function test_audit_sources_cannot_be_forged_replayed_or_associated_without_both_permissions(): void
    {
        $check = $this->finding();
        $source = $this->source($check);
        $this->actingAs($this->member(['view_occurrences', 'add_occurrences']));
        $this->get(route('vap_non_conformities.create', ['audit_check' => $check->id]))->assertForbidden();
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertForbidden();
        $this->actingAs($this->operator);
        $foreign = AuditCheck::factory()->create(['verdict' => 'nonconform', 'evidence' => 'Outro laboratório.']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => [...$source, 'id' => $foreign->id]])->assertNotFound();
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'audit_check_id' => $check->id])->assertJsonValidationErrors('audit_check_id');
        $this->audit->update(['title' => 'Alteração do âmbito do trabalho']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('source');
        $source = $this->source($check);
        $check->update(['evidence' => 'Revisão do registo.']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('source');
        $check->update(['verdict' => 'conform']);
        $this->get(route('vap_non_conformities.create', ['audit_check' => $check->id]))->assertNotFound();
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => [...$source, 'revision' => $check->fresh()->revision()]])->assertJsonValidationErrors('source');
        $this->assertSame(0, VAPNonConformity::where('lab_id', $this->lab->id)->count());
    }

    public function test_history_failure_rolls_back_both_the_new_dossier_and_the_link(): void
    {
        $check = $this->finding();
        $source = $this->source($check);
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === AuditCheck::LOG && $log->event === 'follow_up_link') {
                $log->properties = collect([]);
            }
        });
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('history');
        $this->assertNull($check->fresh()->non_conformity_id);
        $this->assertNull($check->fresh()->follow_up_history);
        $this->assertSame(0, VAPNonConformity::where('lab_id', $this->lab->id)->count());
    }

    public function test_the_queue_counts_and_pages_all_findings_even_when_the_newest_two_hundred_are_closed(): void
    {
        $old = $this->finding();
        $closed = $this->openCase();
        $closed->forceFill(['status' => 'closed', 'verified_at' => now(), 'closed_at' => now()])->save();
        DB::table('audit_checks')->insert(collect(range(2, 202))->map(fn (int $position): array => [
            'lab_id' => $this->lab->id, 'audit_id' => $this->audit->id, 'position' => $position, 'question' => 'Q'.$position,
            'verdict' => 'nonconform', 'evidence' => 'Verificar a versão.', 'answered_at' => now()->addMinute(), 'non_conformity_id' => $closed->id,
        ])->all());
        $this->get(route('internal-audits.index', ['queue' => 'link']))->assertInertia(fn (Assert $p) => $p
            ->where('counts.findings', 1)->where('followUp.counts.all', 202)->where('followUp.total', 1)->where('findings.0.id', $old->id));
        $this->get(route('internal-audits.index', ['page' => 11]))->assertInertia(fn (Assert $p) => $p->has('findings', 2)->where('followUp.pages', 11));
        $this->get(route('internal-audits.index', ['q' => $old->reference()]))->assertInertia(fn (Assert $p) => $p->has('findings', 1));
    }

    public function test_private_evidence_is_accessible_from_the_audit_and_case_without_copying_files(): void
    {
        Storage::fake('local');
        $check = $this->finding();
        $route = route('internal-audits.checks.update', [$this->audit, $check]);
        $fields = ['context_lab_id' => $this->lab->id, 'revision' => $check->revision(),
            ...$check->only(['clause', 'question', 'verdict', 'evidence'])];
        $this->putJson($route, [...$fields, 'evidence_files' => [['id' => 1]]])->assertJsonValidationErrors('evidence_files');
        $this->putJson($route, [...$fields, 'attachment_files' => [UploadedFile::fake()->create('script.exe', 1, 'application/x-dosexec')]])->assertUnprocessable();
        $this->post($route, [...$fields, '_method' => 'put', 'attachment_files' => [UploadedFile::fake()->createWithContent('relatorio.txt', 'Versão anterior')]])->assertSessionHasNoErrors();
        $this->assertNotSame($fields['revision'], $check->fresh()->revision());
        $original = $check->fresh()->getMedia('attachments')->sole();
        $link = $this->row($check)['files'][0];
        $this->assertSame('relatorio.txt', $link['name']);
        $this->assertArrayNotHasKey('sha256', $link);
        $this->assertStringStartsWith('quality-evidence/', $original->getPathRelativeToRoot());
        $this->assertSame('Versão anterior', $this->get($link['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->streamedContent());
        $this->openCase(['source' => $this->source($check)]);
        $this->assertSame($link, $this->dossier()['auditFindings'][0]['files'][0]);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->follow($check, 'note', ['attachment_files' => [UploadedFile::fake()->createWithContent('revisao.txt', 'Revisão 5')]])->assertRedirect();
        $followUpFile = $this->row($check)['follow_up']['history'][0]['files'][0];
        $this->assertSame('Revisão 5', $this->get($followUpFile['url'])->assertOk()->streamedContent());
        $this->get(route('internal-audits.checks.files', [$this->audit, $this->finding(), $original->id]))->assertNotFound();
        $this->actingAs($this->member())->get($link['url'])->assertForbidden();
        $foreign = VAPLab::factory()->create();
        $this->actingAs($this->member(['view_occurrences'], $foreign))->withSession(['active_lab_id' => $foreign->id])->get($link['url'])->assertNotFound();
        Storage::disk('local')->put($original->getPathRelativeToRoot(), 'Conteúdo alterado');
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id])->get($link['url'])->assertConflict();
    }

    public function test_evidence_is_cleaned_up_if_the_history_write_fails(): void
    {
        Storage::fake('local');
        $check = $this->finding('observation');
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === AuditCheck::LOG) {
                $log->description = 'Registo incompleto';
            }
        });
        $this->follow($check, 'complete', ['attachment_files' => [UploadedFile::fake()->createWithContent('evidencia.txt', 'Demonstração de eficácia')]])->assertJsonValidationErrors('history');
        $this->assertNull($check->fresh()->followed_up_at);
        $this->assertSame(0, $check->media()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_single_case_retains_both_audit_and_quality_sources_across_the_register_tasks_and_exports(): void
    {
        $lot = VAPSampleEntry::factory()->create([
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => [
                'request_origin' => 'internal', 'lot' => 'L-720', 'qc_decision' => 'hold_until_release',
                'qc_release' => ['decision' => 'released', 'notes' => 'Decisão original.'],
            ],
        ]);
        $page = $this->get(route('vap_non_conformities.create', ['internal_qc' => $lot->id]))->assertOk()->viewData('page');
        $case = $this->openCase(['source' => Arr::only(data_get($page, 'props.prefill.source'), ['kind', 'id', 'revision'])]);
        $check = $this->finding();
        $this->follow($check, 'link', ['non_conformity_id' => $case->id, 'case_revision' => $case->workflow_revision])->assertRedirect();
        $this->investigate();
        $this->work('plan', $this->planFields())->assertRedirect();
        $dossier = $this->dossier();
        $this->assertSame('Decisão original.', $dossier['qualitySource']['snapshot']['response']);
        $this->assertSame($check->findingUrl(), $dossier['auditFindings'][0]['url']);
        $this->openCase();
        $this->implement();

        $this->get(route('vap_non_conformities.index', ['scope' => 'audit', 'tasks' => 'all']))->assertInertia(fn (Assert $p) => $p
            ->where('stats.audit', 1)->where('stats.qc', 1)->where('stats.total', 2)
            ->where('nonConformities.total', 1)->where('nonConformities.data.0.id', $case->id)
            ->where('nonConformities.data.0.linked_to_audit', true)->where('nonConformities.data.0.linked_to_qc', true)
            ->where('board.in_progress.records.0.linked_to_audit', true)->where('actionQueue.items.total', 1)
            ->where('actionQueue.items.data.0.linked_to_audit', true)->where('actionQueue.items.data.0.linked_to_qc', true));
        foreach ([$this->audit->reference(), $this->audit->title, $check->reference()] as $query) {
            $this->get(route('vap_non_conformities.index', ['search' => $query]))->assertInertia(fn (Assert $p) => $p
                ->where('nonConformities.total', 1)->where('nonConformities.data.0.id', $case->id));
        }
        $this->get(route('vap_non_conformities.index', ['search' => $check->reference().'0']))->assertInertia(fn (Assert $p) => $p->where('nonConformities.total', 0));

        $response = $this->get(route('vap_non_conformities.export.details.excel', $case))->assertOk();
        $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());
        try {
            $details = collect($workbook->getSheetByName('Dossier')->toArray())->pluck(1, 0);
            $this->assertStringContainsString('L-720', $details['Origem no CQ interno']);
            $this->assertStringContainsString($this->audit->title, $details['Auditoria · '.$check->reference()]);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    public function test_the_next_deadline_follows_the_work_and_a_resolved_case_no_longer_uses_its_resolution_date(): void
    {
        $check = $this->finding();
        $reviewer = $this->member(['view_occurrences']);
        $case = $this->openCase(['source' => $this->source($check)]);
        $this->follow($check, 'plan', ['owner_id' => $reviewer->id, 'due_on' => today()->addDays(15)->toDateString()])->assertRedirect();
        $this->investigate();
        $this->work('plan', $this->planFields())->assertRedirect();
        $action = $case->actions()->sole();
        $next = $this->row($check)['follow_up'];
        $this->assertSame('implement', $next['stage']);
        $this->assertSame('Execução da acção', $next['next_label']);
        $this->assertSame($action->id, $next['next_action_id']);
        $this->assertSame($reviewer->name, $next['owner']);
        $this->assertSame($this->operator->name, $next['next_owner']);
        $this->get(route('internal-audits.index', ['queue' => 'actions']))->assertInertia(fn (Assert $p) => $p
            ->where('findings.0.follow_up.next_owner', $this->operator->name)->where('followUp.counts.actions', 1));
        $this->work('implement', ['action_id' => $action->id, 'evidence' => 'Revisto.'])->assertRedirect();
        $this->assertSame('Resolução do dossier', $this->row($check)['follow_up']['next_label']);
        $this->transition('resolve')->assertRedirect();
        $this->travel(4)->days();
        $next = $this->row($check)['follow_up'];
        $this->assertFalse($next['late']);
        $this->assertSame('Verificação de eficácia', $next['next_label']);
        $this->assertSame($action->verification_due_on->toDateString(), $next['next_due']);
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->assertSame('Revisão da auditoria', $this->row($check)['follow_up']['next_label']);
        $this->transition('close')->assertRedirect();
        $this->assertFalse($this->row($check)['follow_up']['mine']);
        $this->actingAs($reviewer);
        $this->assertTrue($this->row($check)['follow_up']['mine']);
    }

    public function test_programme_coverage_distinguishes_partial_answers_and_includes_opportunities(): void
    {
        $this->finding('opportunity');
        $pending = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $this->audit->id, 'clause' => '7.8.2']);
        $coverage = function (): array {
            $page = $this->get(route('internal-audits.index'))->assertOk()->viewData('page');

            return collect(data_get($page, 'props.coverage'))->firstWhere('clause', '7.8');
        };
        $partial = $coverage();
        $this->assertSame('partial', $partial['state']);
        $this->assertSame(1, $partial['answered']);
        $this->assertSame(2, $partial['questions']);
        $this->assertSame(1, $partial['findings']);
        $pending->update(['verdict' => 'conform']);
        $this->assertSame('finding', $coverage()['state']);
    }

    public function test_deliberately_unlinking_a_legacy_case_prevents_its_text_from_satisfying_the_report_gate(): void
    {
        $check = $this->finding();
        $original = VAPNonConformity::create([...$this->payload(), 'lab_id' => $this->lab->id, 'description' => 'Constatação '.$check->reference().' da auditoria.'])->refresh();
        $this->assertTrue($this->row($check)['non_conformity']['suggested']);
        $other = VAPNonConformity::create([...$this->payload(), 'lab_id' => $this->lab->id, 'description' => 'Também cita '.$check->reference().'.']);
        $this->assertNull($this->row($check)['non_conformity']);
        $this->report()->assertJsonValidationErrors('audit');
        $other->delete();
        $this->follow($check, 'link', ['non_conformity_id' => $original->id, 'case_revision' => $original->workflow_revision])->assertRedirect();
        $this->follow($check, 'unlink', ['note' => 'A referência no texto não era a origem.'])->assertRedirect();
        $this->follow($check, 'note')->assertRedirect();
        $this->assertNull($this->row($check)['non_conformity']);
        $this->get(route('internal-audits.index', ['queue' => 'link']))->assertInertia(fn (Assert $p) => $p
            ->where('findings.0.follow_up.stage', 'link')->where('findings.0.non_conformity', null));
        $this->report()->assertJsonValidationErrors('audit');
    }

    public function test_an_area_representative_can_supply_evidence_but_cannot_grade_their_own_area_or_confirm_review(): void
    {
        $area = $this->member(['manage_audits', 'view_occurrences']);
        $this->audit->update(['auditee_id' => $area->id]);
        $check = $this->finding('observation');
        $this->actingAs($area)->get($check->findingUrl())->assertInertia(fn (Assert $p) => $p->where('representsArea', true));
        $this->putJson(route('internal-audits.checks.update', [$this->audit, $check]), [
            'question' => $check->question, 'clause' => $check->clause, 'verdict' => 'conform',
            'revision' => $check->revision(), 'context_lab_id' => $this->lab->id,
        ])->assertJsonValidationErrors('audit');
        $this->assertSame('observation', $check->fresh()->verdict);
        $this->report()->assertJsonValidationErrors('audit');
        $this->actingAs($this->operator)->follow($check, 'plan', ['owner_id' => $area->id, 'due_on' => today()->toDateString()])->assertRedirect();
        $this->actingAs($area)->follow($check, 'note')->assertRedirect();
        $this->follow($check, 'complete')->assertJsonValidationErrors('audit');
        $this->actingAs($this->operator)->follow($check, 'complete')->assertRedirect();
        $this->report()->assertRedirect();
    }

    public function test_the_audit_reviewer_is_notified_of_failed_verification_closure_and_reopening_and_delayed_alerts_expire(): void
    {
        $reviewer = $this->member(['view_occurrences']);
        $check = $this->finding();
        $case = $this->openCase(['source' => $this->source($check)]);
        $this->follow($check, 'plan', ['owner_id' => $reviewer->id, 'due_on' => today()->addDays(8)->toDateString()])->assertRedirect();
        $notify = function () use ($case, $reviewer, $check): OperationalNotification {
            $case->refresh();
            app(QualityModuleNotifier::class)->notifyNonConformityTransition($case, last($case->workflow_history)['request_id']);
            $notice = Notification::sent($reviewer, OperationalNotification::class)
                ->where('payload.key', 'quality.audit.follow_up')->where('payload.context.case_revision', $case->workflow_revision)->sole();
            $this->assertSame($check->findingUrl(), $notice->payload['action_url']);
            $this->assertTrue($notice->shouldSend($reviewer, 'database'));

            return $notice;
        };
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action, false)]])->assertRedirect();
        $failed = $notify();
        $this->implement(['action_id' => $action->id, 'reason' => 'Rever todos os modelos.']);
        $this->assertFalse($failed->shouldSend($reviewer, 'database'));
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $closed = $notify();
        $this->follow($check, 'complete')->assertRedirect();
        $this->assertFalse($closed->shouldSend($reviewer, 'database'));
        $this->transition('reopen')->assertRedirect();
        $reopened = $notify();
        $reviewer->revokePermissionTo('view_occurrences');
        $this->assertFalse($reopened->shouldSend($reviewer, 'database'));
    }

    public function test_management_review_distinguishes_the_period_from_current_unfinished_follow_up_across_cycles(): void
    {
        $this->audit->update(['planned_from' => today()->subYears(2), 'planned_until' => today()->subYears(2)->addDay()]);
        $check = $this->finding('observation');
        $this->report()->assertRedirect();
        $this->follow($check, 'plan', ['owner_id' => $this->operator->id, 'due_on' => today()->subDay()->toDateString()])->assertRedirect();
        InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'status' => 'closed', 'planned_from' => today(), 'planned_until' => today()]);
        AuditCheck::factory()->create(['verdict' => 'nonconform', 'evidence' => 'Outro laboratório.']);
        $review = ManagementReview::query()->create([
            'lab_id' => $this->lab->id, 'reference' => 'RG-106', 'review_date' => today(), 'status' => 'planned', 'scope' => 'Anual',
        ]);
        $audits = function () use ($review): array {
            $page = $this->get(route('management-reviews.show', $review))->assertOk()->viewData('page');

            return collect(data_get($page, 'props.inputs'))->firstWhere('key', 'audits');
        };
        $current = $audits();
        $this->assertSame(1, $current['value']);
        $this->assertTrue($current['alert']);
        $this->assertStringContainsString('1 constatação pendente', $current['detail']);
        $this->assertStringContainsString('1 em atraso', $current['detail']);
        $this->assertSame(route('internal-audits.index', ['queue' => 'all']), $current['url']);
        $this->follow($check, 'complete')->assertRedirect();
        $this->assertFalse($audits()['alert']);
    }

    public function test_revising_an_issued_report_preserves_the_original_conclusion_reason_and_unfinished_follow_up(): void
    {
        $check = $this->finding('observation');
        $this->report()->assertRedirect();
        $revision = $this->audit->fresh()->revision();
        $input = ['context_lab_id' => $this->lab->id, 'revision' => $revision];
        $route = route('internal-audits.reopen', $this->audit);
        $this->postJson($route, $input)->assertJsonValidationErrors('reason');
        $this->assertSame(InternalAudit::CLOSED, $this->audit->fresh()->status);
        $this->postJson($route, [...$input, 'reason' => 'Corrigir a referência da conclusão.'])->assertRedirect();
        $this->assertSame(InternalAudit::RUNNING, $this->audit->fresh()->status);
        $this->get(route('internal-audits.show', $this->audit))->assertInertia(fn (Assert $p) => $p
            ->has('previousReports', 1)->where('previousReports.0.revision', 0)
            ->where('previousReports.0.conclusion', 'Concluída com desvios.')
            ->where('previousReports.0.reopened_by', $this->operator->name)
            ->where('previousReports.0.decision', 'Reabriu a auditoria · Corrigir a referência da conclusão.'));
        $this->postJson(route('internal-audits.close', $this->audit), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->audit->fresh()->revision(), 'conclusion' => 'Conclusão revista e aprovada.',
        ])->assertRedirect();
        $this->assertSame('Conclusão revista e aprovada.', $this->audit->fresh()->conclusion);
        $this->get(route('internal-audits.show', $this->audit))->assertInertia(fn (Assert $p) => $p
            ->where('audit.status', 'closed')->where('audit.conclusion', 'Conclusão revista e aprovada.')
            ->has('previousReports', 1)->where('previousReports.0.conclusion', 'Concluída com desvios.'));
        $this->assertFalse($this->row($check)['follow_up']['done']);
        $this->assertStringStartsWith('%PDF', $this->get(route('internal-audits.pdf', $this->audit))->assertOk()->getContent());
    }

    public function test_a_failed_action_in_a_legacy_closed_case_still_prevents_audit_sign_off(): void
    {
        $check = $this->finding();
        $case = VAPNonConformity::create([
            ...$this->payload(), 'lab_id' => $this->lab->id, 'description' => 'Constatação '.$check->reference(),
            'status' => 'closed', 'was_effective' => true,
        ]);
        $case->forceFill(['verified_at' => now(), 'closed_at' => now()])->save();
        $action = $case->actions()->create([
            'lab_id' => $this->lab->id, 'corrective_action' => 'Rever a lista de distribuição.',
            'was_effective' => false, 'evidence' => 'O problema persistiu.',
        ]);
        $this->assertFalse($case->tracksActions());
        $this->follow($check, 'link', ['non_conformity_id' => $case->id, 'case_revision' => 0])->assertRedirect();
        $this->assertSame('rework', $this->row($check)['follow_up']['stage']);
        $this->follow($check, 'complete')->assertJsonValidationErrors('operation');
        $this->assertNull($check->fresh()->followed_up_at);

        $action->update(['was_effective' => true, 'evidence' => 'Registos actualizados e verificados.']);
        $this->assertSame('review', $this->row($check)['follow_up']['stage']);
        $this->follow($check, 'complete')->assertRedirect();
        $this->assertTrue($this->row($check)['follow_up']['done']);
    }

    public function test_the_plan_of_an_open_audit_is_corrected_from_its_current_version(): void
    {
        $change = [
            'context_lab_id' => $this->lab->id, 'revision' => $this->audit->revision(), 'title' => 'Emissão e entrega de relatórios', 'kind' => $this->audit->kind,
            'lead_auditor_id' => $this->operator->id, 'planned_from' => today()->toDateString(), 'planned_until' => today()->addDays(3)->toDateString(),
        ];

        $this->putJson(route('internal-audits.update', $this->audit), [...$change, 'planned_until' => today()->subDay()->toDateString()])->assertJsonValidationErrors('planned_until');
        $this->putJson(route('internal-audits.update', $this->audit), $change)->assertRedirect();
        $this->assertSame('Emissão e entrega de relatórios', $this->audit->refresh()->title);
        $this->putJson(route('internal-audits.update', $this->audit), [...$change, 'title' => 'Outra'])->assertUnprocessable();
    }
}
