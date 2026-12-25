<?php

namespace Tests\Feature;

use App\Actions\IssuePortalRatingInvitation;
use App\Actions\SubmitRating;
use App\Models\AuditCheck;
use App\Models\Complaint;
use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\CriteriaRating;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\PortalServiceInvitation;
use App\Models\Rating;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Notifications\OperationalNotification;
use App\Support\QualityAgenda;
use Database\Seeders\ManagementReviewDecisionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use PDF;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class ManagementReviewDecisionTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private ManagementReview $review;

    private User $owner;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-12-20 11:00:00'));
        Role::findOrCreate('admin', 'web');
        $this->owner = $this->member(['view_occurrences']);
        $this->review = ManagementReview::factory()->create([
            'lab_id' => $this->lab->id,
            'review_date' => today(), 'status' => 'in_progress', 'conducted_by_id' => $this->operator->id, 'approved_by_id' => $this->operator->id,
            'summary' => 'O sistema é adequado, mas requer seguimento.', 'scope' => 'Revisão semestral',
        ])->refresh();
    }

    /** @return array<string,mixed> */
    private function page(): array
    {
        return data_get($this->get(route('management-reviews.show', $this->review))->assertOk()->viewData('page'), 'props');
    }

    /** @param array<string,mixed> $input */
    private function minutes(string $operation, array $input = []): TestResponse
    {
        return $this->postJson(route('management-reviews.minutes', $this->review), [
            'operation' => $operation, 'context_lab_id' => $this->lab->id, 'revision' => $this->review->fresh()->revision(),
            ...($operation === 'submit' && ! isset($input['input_revision']) ? ['input_revision' => $this->page()['briefing']['fingerprint']] : []),
            ...$input,
        ]);
    }

    /** @return array<string,mixed> */
    private function proposal(): array
    {
        return [
            'category' => 'system', 'decision' => 'Rever os modelos em circulação.', 'criterion' => 'Nenhum modelo desactualizado nas áreas revistas.',
            'owner_id' => $this->owner->id, 'due_on' => '2026-12-22', 'verify_on' => '2026-12-30',
        ];
    }

    /** @param array<string,mixed> $input */
    private function decision(string $operation, ?ManagementReviewDecision $decision = null, array $input = []): TestResponse
    {
        return $this->postJson(route('management-reviews.decisions.record', [$this->review->id, $decision?->id]), [
            'context_lab_id' => $this->lab->id, 'operation' => $operation,
            'revision' => (in_array($operation, ['propose', 'edit', 'discard'], true) ? $this->review : $decision)->fresh()->revision(),
            ...($operation === 'propose' || $operation === 'edit' ? $this->proposal() : ['note' => 'Revistas as cópias em uso.']),
            ...$input,
        ]);
    }

    public function test_proposals_activate_only_on_approval_then_require_implementation_and_verification_across_cycles(): void
    {
        $this->minutes('submit')->assertJsonValidationErrors('decisions');
        $first = $this->review->revision();
        $this->decision('propose')->assertRedirect();
        $decision = $this->review->commitments()->sole();
        $this->assertSame('proposed', $decision->status);
        Notification::assertNothingSent();
        $this->decision('implement', $decision)->assertJsonValidationErrors('operation');
        $this->minutes('submit', ['revision' => $first])->assertJsonValidationErrors('revision');
        $this->minutes('submit')->assertRedirect();
        $this->assertSame('completed', $this->review->refresh()->status);
        $this->assertSame('open', $decision->refresh()->status);
        $this->assertSame('Rever os modelos em circulação.', $this->review->minutes['commitments'][0]['decision']);
        $this->decision('edit', $decision)->assertJsonValidationErrors('operation');
        $this->decision('verify', $decision)->assertJsonValidationErrors('operation');
        $handoff = Notification::sent($this->owner, OperationalNotification::class)->sole();
        $this->assertTrue($handoff->shouldSend($this->owner, 'database'));
        $this->travel(3)->days();
        $this->actingAs($this->owner);
        $this->get(route('management-reviews.index', ['queue' => 'mine']))->assertInertia(fn (Assert $p) => $p
            ->where('followUp.counts.late', 1)->where('followUp.items.0.url', $decision->url()));
        $this->decision('verify', $decision)->assertForbidden();
        $this->decision('implement', $decision, ['note' => ' '])->assertJsonValidationErrors('note');
        $this->decision('implement', $decision)->assertRedirect();
        $this->assertFalse($handoff->shouldSend($this->owner, 'database'));
        $this->assertSame('implemented', $decision->refresh()->status);
        $this->actingAs($this->operator);
        $this->get(route('management-reviews.index', ['queue' => 'review']))->assertInertia(fn (Assert $p) => $p
            ->where('followUp.counts.late', 0)->where('followUp.items.0.deadline', '2026-12-30'));
        $this->decision('rework', $decision, ['note' => 'Persistem duas cópias.'])->assertRedirect();
        $this->assertNull($decision->fresh()->implemented_at);
        $this->decision('implement', $decision)->assertRedirect();
        $this->decision('verify', $decision)->assertRedirect();
        $this->assertSame('verified', $decision->refresh()->status);
        $this->assertSame(['propose', 'activate', 'implement', 'rework', 'implement', 'verify'], array_column($decision->events, 'operation'));
        $this->get(route('management-reviews.index', ['queue' => 'all']))->assertInertia(fn (Assert $p) => $p->where('followUp.total', 0));
        $this->decision('reopen', $decision)->assertRedirect();
        $this->assertSame('open', $decision->refresh()->status);
        $this->assertSame('completed', $this->review->fresh()->status);
        $this->assertTrue($this->page()['briefing']['frozen']);
    }

    public function test_a_case_and_its_action_are_traceable_in_both_directions_and_reopening_invalidates_verification(): void
    {
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $page = $this->page();
        $this->assertSame(1, $page['correctiveActions']['value']);
        $this->assertSame(1, $page['correctiveActions']['pending']);
        $this->assertSame($action->id, $page['correctiveActions']['records'][0]['id']);
        $this->assertSame($case->id, collect($page['inputs'])->firstWhere('key', 'non_conformities')['records'][0]['id']);

        foreach (['non_conformity' => $case->id, 'corrective_action' => $action->id] as $source => $id) {
            $this->decision('propose', null, ['source_type' => $source, 'source_id' => $id, 'await_resolution' => true])->assertRedirect();
        }
        $this->assertSame([], $this->dossier()['reviewDecisions']);
        $this->minutes('submit')->assertRedirect();
        [$first, $second] = $this->review->commitments()->get();
        $this->assertCount(2, $this->dossier()['reviewDecisions']);
        foreach ([$first, $second] as $item) {
            $this->decision('implement', $item)->assertRedirect();
            $this->decision('verify', $item)->assertJsonValidationErrors('source_revision');
        }
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $current = $this->page();
        $this->assertTrue($current['commitments'][0]['blocked']);
        $this->assertFalse($current['commitments'][1]['blocked']);
        $this->decision('verify', $second, ['source_revision' => $current['commitments'][1]['source']['revision']])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $this->decision('verify', $first, ['source_revision' => '0'])->assertJsonValidationErrors('source_revision');
        $this->decision('verify', $first, ['source_revision' => $this->page()['commitments'][0]['source']['revision']])->assertRedirect();
        $this->get(route('management-reviews.index', ['queue' => 'all']))->assertInertia(fn (Assert $p) => $p->where('followUp.total', 0));
        $this->transition('reopen')->assertRedirect();
        $this->get(route('management-reviews.index', ['queue' => 'blocked']))->assertInertia(fn (Assert $p) => $p
            ->where('followUp.total', 2)->where('followUp.items.0.outdated', true)->where('followUp.items.0.state', 'implemented'));
        $this->assertSame(1, $this->page()['correctiveActions']['pending']);
        $this->assertCount(2, collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->where('tool', 'reviews'));
        $this->implement(['action_id' => $action->id, 'reason' => 'Repetir a avaliação após a reabertura.']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $renewed = $this->page()['commitments'][1];
        $this->assertFalse($renewed['blocked']);
        $this->assertTrue($renewed['outdated']);
        $this->assertNotSame($current['commitments'][1]['source']['revision'], $renewed['source']['revision']);
        $this->decision('verify', $second, ['source_revision' => $current['commitments'][1]['source']['revision']])->assertJsonValidationErrors('source_revision');
        $this->decision('verify', $second, ['source_revision' => $renewed['source']['revision']])->assertRedirect();
    }

    public function test_satisfaction_is_period_scoped_and_decision_verification_follows_customer_reopening(): void
    {
        foreach (['view_ratings', 'add_ratings', 'edit_ratings'] as $ability) {
            $this->operator->givePermissionTo(Permission::findOrCreate($ability, 'web'));
        }
        $site = Warehouse::findOrFail(PortalServiceInvitation::factory()->create(['lab_id' => $this->lab->id])->warehouse_id);
        CriteriaRating::where('type', 'service')->delete();
        $key = CriteriaRating::create(['name' => 'Comunicação', 'type' => 'service'])->id;
        $survey = function (int $score) use ($site, $key): Rating {
            $invite = app(IssuePortalRatingInvitation::class)->execute($this->lab->id, $this->operator->id, [
                'recipient_email' => $site->email, 'rateable_type' => 'service', 'rateable_id' => 0,
            ]);

            return app(SubmitRating::class)->portal($invite->invitation, $site->id, [
                'criteria' => [$key => $score], 'review' => 'Comentário confidencial do portal.',
            ]);
        };
        $this->travelTo(Carbon::parse('2024-12-01'));
        $old = $survey(1);
        $this->travelTo(Carbon::parse('2026-12-20 11:00'));
        $row = $survey(2);
        $survey(5);
        $topic = collect($this->page()['inputs'])->firstWhere('key', 'satisfaction');
        $this->assertSame(2, $topic['value']);
        $this->assertEquals(50, $topic['indicators']['satisfaction']);
        $this->assertSame(1, $topic['indicators']['low']);
        $this->assertSame(2, $topic['pending']);
        $this->assertSame(1, $topic['late']);
        $this->assertSame([$old->id, $row->id], array_column($topic['records'], 'id'));
        $this->assertStringNotContainsString('confidencial', json_encode($topic));
        $this->get(route('management-reviews.prepare', ['source_type' => 'rating', 'source_id' => $row->id]))->assertOk();
        $this->decision('propose', null, ['source_type' => 'rating', 'source_id' => $row->id, 'await_resolution' => true])->assertRedirect();
        $this->get(route('ratings.show', $row))->assertOk()->assertInertia(fn (Assert $p) => $p->where('reviewDecisions.0.blocked', true));
        $this->minutes('submit')->assertRedirect();
        $item = $this->review->commitments()->sole();
        $this->decision('implement', $item)->assertRedirect();
        $this->decision('verify', $item)->assertJsonValidationErrors('source_revision');
        $step = fn (string $operation, array $fields): TestResponse => $this->postJson(route('ratings.work', $row), [
            'operation' => $operation, 'revision' => $row->fresh()->revision(), ...$fields,
        ]);
        $step('assign', ['owner_id' => $this->operator->id, 'due_on' => '2026-12-22'])->assertRedirect();
        $step('reply', ['message' => 'Enviámos o documento.', 'note' => 'Verificada a entrega.', 'due_on' => '2026-12-23'])->assertRedirect();
        $this->actingAs($site, 'portal')->postJson(route('portal.ratings.respond', $row), [
            'operation' => 'accept', 'revision' => $row->fresh()->revision(true),
        ])->assertRedirect();
        inertia()->flushShared();
        $this->actingAs($this->operator, 'web');
        $step('close', ['note' => 'O cliente confirmou a recepção.'])->assertRedirect();
        $this->decision('verify', $item, ['source_revision' => $this->page()['commitments'][0]['source']['revision']])->assertRedirect();
        $step('reopen', ['note' => 'Novo elemento recebido.', 'due_on' => '2026-12-27'])->assertRedirect();
        $this->assertTrue($this->page()['commitments'][0]['outdated']);
        $this->actingAs($this->owner);
        $page = $this->page();
        $this->assertNull(collect($page['inputs'])->firstWhere('key', 'satisfaction'));
        $this->assertTrue($page['briefing']['restricted']);
        $this->assertNull($page['briefing']['commitments'][0]['source']);
        $this->assertTrue($page['commitments'][0]['restricted']);
    }

    public function test_complaint_input_is_period_scoped_but_follow_up_and_verification_track_the_live_dossier(): void
    {
        $this->postJson(route('complaints.store'), [
            'title' => 'Anexo em falta', 'description' => 'Relatório sem o anexo.', 'severity' => 'high', 'category' => 'report',
            'confidentiality_level' => 'internal', 'reported_by_name' => 'Cliente',
        ])->assertRedirect();
        $case = Complaint::where('lab_id', $this->lab->id)->sole();
        $outside = $case->replicate();
        $outside->reference .= '-OLD';
        $outside->received_at = today()->subYears(2);
        $outside->save();
        $foreign = $case->replicate();
        $foreign->reference .= '-OTHER';
        $foreign->lab_id = VAPLab::factory()->create()->id;
        $foreign->save();
        $topic = collect($this->page()['inputs'])->firstWhere('key', 'complaints');
        $this->assertSame(1, $topic['value']);
        $this->assertSame(2, $topic['pending']);
        $this->assertSame(1, $topic['late']);
        $this->assertSame([$outside->id, $case->id], array_column($topic['records'], 'id'));
        $this->assertSame([['type' => 'report', 'total' => 1, 'open' => 1]], $topic['indicators']['categories']);
        $this->assertStringContainsString('Relatório ou certificado (1)', $topic['period_detail']);
        $this->get(route('management-reviews.prepare', ['source_type' => 'complaint', 'source_id' => $case->id]))->assertOk();
        $proposal = ['source_type' => 'complaint', 'source_id' => $case->id, 'await_resolution' => true];
        $this->decision('propose', null, [...$proposal, 'source_id' => $foreign->id])->assertJsonValidationErrors('source_id');
        $this->decision('propose', null, $proposal)->assertRedirect();
        $this->get(route('complaints.show', $case))->assertInertia(fn (Assert $p) => $p
            ->where('reviewDecisions.0.source_type', 'complaint')->where('reviewDecisions.0.blocked', true));
        $this->minutes('submit')->assertRedirect();
        $item = $this->review->commitments()->sole();
        $this->decision('implement', $item)->assertRedirect();
        $this->decision('verify', $item)->assertJsonValidationErrors('source_revision');
        $answer = ['root_cause' => 'Modelo de relatório.', 'corrective_action' => 'Versão corrigida.'];
        $this->putJson(route('complaints.update', $case), [...$answer, 'status' => 'resolved'])->assertJsonValidationErrors('status');
        $step = fn (string $operation, array $fields): TestResponse => $this->postJson(route('complaints.work', $case), [
            'operation' => $operation, 'revision' => $case->fresh()->revision(), ...$fields,
        ]);
        $reviewer = $this->member(['view_occurrences', 'edit_occurrences']);
        $step('acknowledge', ['assigned_to_id' => $this->operator->id, 'category' => 'report', 'severity' => 'high',
            'response_due_on' => '2026-12-22'])->assertRedirect();
        $step('propose', [...$answer, 'response' => 'Enviado novo anexo.', 'outcome' => 'upheld',
            'investigation' => 'Revista a expedição.', 'reviewer_id' => $reviewer->id])->assertRedirect();
        $this->actingAs($reviewer);
        $step('approve', ['independent' => true, 'channel' => 'email', 'follow_up_on' => '2026-12-23'])->assertRedirect();
        $this->actingAs($this->operator);
        $this->assertTrue($this->page()['commitments'][0]['blocked']);
        $step('close', ['closure_basis' => 'confirmed_offline', 'reason' => 'Recepção confirmada por telefone.'])->assertRedirect();
        $this->decision('verify', $item, ['source_revision' => $this->page()['commitments'][0]['source']['revision']])->assertRedirect();
        $this->postJson(route('complaints.work', $case), [
            'operation' => 'reopen', 'revision' => $case->fresh()->revision(), 'reason' => 'Nova informação.', 'response_due_on' => '2026-12-25',
        ])->assertRedirect();
        $page = $this->page();
        $this->assertTrue($page['commitments'][0]['outdated']);
        $this->assertSame('implemented', $page['commitments'][0]['state']);
        $this->assertSame('Confirmar recepção', collect(collect($page['inputs'])->firstWhere('key', 'complaints')['records'])->firstWhere('id', $case->id)['state']);
        $this->get(route('complaints.show', $case))->assertInertia(fn (Assert $p) => $p->where('reviewDecisions.0.outdated', true));
    }

    public function test_a_completed_audit_finding_is_a_separate_condition_from_the_management_decision(): void
    {
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'status' => 'closed', 'planned_until' => today()->subYears(2)]);
        $check = AuditCheck::factory()->create([
            'audit_id' => $audit->id, 'lab_id' => $this->lab->id, 'verdict' => 'observation', 'evidence' => 'Rever a distribuição.',
        ]);
        $input = collect($this->page()['inputs'])->firstWhere('key', 'audits');
        $this->assertSame(0, $input['value']);
        $this->assertSame(1, $input['pending']);
        $this->assertSame($check->findingUrl(), $input['records'][0]['url']);
        $this->decision('propose', null, ['source_type' => 'audit_check', 'source_id' => $check->id, 'await_resolution' => true])->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $item = $this->review->commitments()->sole();
        $this->get($check->findingUrl())->assertInertia(fn (Assert $p) => $p->where('reviewDecisions.0.url', $item->url()));
        $this->decision('implement', $item)->assertRedirect();
        $this->decision('verify', $item)->assertJsonValidationErrors('source_revision');
        $check->forceFill(['followed_up_at' => now()])->save();
        $page = $this->page();
        $this->assertSame(1, collect($page['inputs'])->firstWhere('key', 'audits')['pending']);
        $this->assertTrue($page['commitments'][0]['source']['ready']);
        $this->decision('verify', $item, ['source_revision' => $page['commitments'][0]['source']['revision']])->assertRedirect();
        $check->forceFill(['followed_up_at' => null])->save();
        $this->assertTrue($this->page()['commitments'][0]['outdated']);
    }

    /** @param array<string,mixed> $values */
    private function lot(array $values = []): VAPSampleEntry
    {
        return VAPSampleEntry::factory()->create($values + [
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL', 'name' => 'Material interno reservado',
            'received_at' => now()->subDay(), 'client_submitted_info' => [
                'request_origin' => 'internal', 'qc_release' => ['decision' => 'quarantined'],
            ],
        ]);
    }

    public function test_qc_inputs_use_the_existing_queue_and_permission_checks_apply_before_and_after_signing(): void
    {
        $lot = $this->lot(['received_at' => now()->subYears(2)]);
        $this->lot(['client_submitted_info' => ['request_origin' => 'internal']]);
        $this->lot(['client_submitted_info' => ['request_origin' => 'client']]);
        $foreign = $this->lot(['lab_id' => VAPLab::factory()->create()->id]);
        $topic = fn (): ?array => collect($this->page()['inputs'])->firstWhere('key', 'internal_qc');
        $this->assertSame(1, $topic()['value']);
        $this->assertSame(2, $topic()['pending']);
        $this->assertSame(1, $topic()['attention']);
        $this->assertSame($lot->id, $topic()['records'][0]['id']);
        $this->decision('propose', null, ['source_type' => 'qc_entry', 'source_id' => $foreign->id])->assertJsonValidationErrors('source_id');
        $this->decision('propose', null, ['source_type' => 'qc_entry', 'source_id' => $lot->id, 'input_key' => 'audits'])->assertJsonValidationErrors('source_id');
        $this->decision('propose', null, ['source_type' => 'qc_entry', 'source_id' => $lot->id])->assertRedirect();
        $this->minutes('assess', [
            'input_revision' => $topic()['version'], 'input_key' => 'internal_qc', 'assessment' => 'attention', 'note' => 'Avaliação confidencial de CQ.',
        ])->assertRedirect();
        $this->assertSame('attention', $topic()['assessment']['assessment']);
        $revision = $this->page()['briefing']['fingerprint'];
        $this->lot();
        $this->minutes('submit', ['input_revision' => $revision])->assertJsonValidationErrors('input_revision');
        $this->minutes('submit')->assertJsonValidationErrors('input_revision');
        $this->assertTrue($topic()['changed']);
        $this->minutes('assess', [
            'input_revision' => $topic()['version'], 'input_key' => 'internal_qc', 'assessment' => 'attention', 'note' => 'Avaliação confidencial de CQ.',
        ])->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $this->lot();
        $this->assertSame(2, $topic()['value']);
        $this->get(route('vap_samples.internal_qc', ['sample' => $lot->id]))->assertInertia(fn (Assert $p) => $p
            ->where('reviewDecisions.0.reference', $this->review->commitments()->sole()->reference()));
        $this->actingAs($this->owner);
        $this->assertNull($topic());
        $page = $this->page();
        $this->assertTrue($page['briefing']['restricted']);
        $this->assertNull($page['commitments'][0]['source']);
        $this->assertStringNotContainsString('confidencial', json_encode($page, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Material interno', json_encode($page, JSON_THROW_ON_ERROR));
    }

    public function test_minutes_print_only_permitted_references_from_the_reviewed_inputs(): void
    {
        $this->review->update(['decisions' => 'Manter o plano definido.']);
        $this->lot(['code' => 'CQ-PRIV-67']);
        $topic = collect($this->page()['inputs'])->firstWhere('key', 'internal_qc');
        $this->minutes('assess', [
            'input_revision' => $topic['version'], 'input_key' => 'internal_qc', 'assessment' => 'reviewed', 'note' => 'Acompanhamento <interno>.',
        ])->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $this->lot(['code' => 'CQ-AFTER-67']);

        $copies = [];
        PDF::shouldReceive('loadView')->twice()->withArgs(function (string $view, array $data) use (&$copies): bool {
            $copies[] = view($view, $data)->render();

            return $view === 'PDFs.management-review';
        })->andReturn(new class
        {
            public function output(): string
            {
                return '%PDF-minutes';
            }
        });

        $pdf = route('management-reviews.pdf', $this->review);
        $this->get($pdf)->assertOk();
        $this->actingAs($this->owner)->get($pdf)->assertOk();
        $this->assertStringContainsString('Em destaque · CQ-PRIV-67', $copies[0]);
        $this->assertStringContainsString('Acompanhamento &lt;interno&gt;.', $copies[0]);
        $this->assertStringNotContainsString('CQ-AFTER-67', $copies[0]);
        $this->assertStringNotContainsString('CQ-PRIV-67', $copies[1]);
        $this->assertStringNotContainsString('Acompanhamento', $copies[1]);
        $this->assertStringContainsString('Algumas entradas foram omitidas', $copies[1]);
    }

    public function test_submitting_to_another_approver_locks_the_packet_and_preserves_return_and_reopening_history(): void
    {
        $approver = $this->member(['edit_occurrences', 'view_occurrences', 'view_samples', 'view_control_charts']);
        $this->review->update(['approved_by_id' => $approver->id, 'decisions' => 'Manter o plano actual.']);
        $this->minutes('submit')->assertRedirect();
        $envelope = $this->page();
        $this->assertSame('approval', $envelope['review']['stage']);
        $this->assertTrue($envelope['briefing']['frozen']);
        $this->assertNull($this->review->fresh()->approved_at);
        $alert = Notification::sent($approver, OperationalNotification::class)->sole();
        $this->assertTrue($alert->shouldSend($approver, 'database'));
        $this->minutes('approve')->assertForbidden();
        $this->decision('propose')->assertJsonValidationErrors('operation');
        $this->putJson(route('management-reviews.update', $this->review), [
            'status' => 'in_progress', 'revision' => $envelope['revision'], 'summary' => 'Alteração silenciosa.',
        ])->assertJsonValidationErrors('status');
        $this->actingAs($this->member(['edit_occurrences', 'view_occurrences']));
        $this->assertFalse($this->page()['canReturn']);
        $this->minutes('return', ['reason' => 'Outro responsável.'])->assertForbidden();
        $this->actingAs($approver);
        $this->assertTrue($this->page()['canReturn']);
        $this->minutes('return', ['reason' => ''])->assertJsonValidationErrors('reason');
        $this->minutes('return', ['reason' => 'Confirmar a cobertura.'])->assertRedirect();
        $this->assertFalse($alert->shouldSend($approver, 'database'));
        $this->assertSame('Confirmar a cobertura.', $this->page()['history'][0]['reason']);
        $this->actingAs($this->operator);
        $this->minutes('submit')->assertRedirect();
        $this->actingAs($approver);
        $this->assertFalse($alert->shouldSend($approver, 'database'));
        $this->minutes('approve')->assertRedirect();
        $this->assertSame(1, $this->review->refresh()->issue);
        $this->assertSame($approver->id, $this->review->approved_by_id);
        $this->minutes('approve')->assertJsonValidationErrors('operation');
        $this->minutes('reopen', ['reason' => 'Acrescentar os recursos acordados.'])->assertRedirect();
        $this->assertNull($this->review->refresh()->approved_at);
        $this->assertSame('Manter o plano actual.', $this->page()['history'][0]['prior']['decisions']);
        $this->minutes('submit')->assertRedirect();
        $this->assertSame(2, $this->review->fresh()->issue);
        $pdf = fn (mixed $issue): string => route('management-reviews.pdf', [$this->review, 'issue' => $issue]);
        $this->get($pdf(1))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get($pdf(3))->assertNotFound();
        $this->get($pdf('1x'))->assertNotFound();
        $this->get($pdf([1]))->assertNotFound();
        $this->actingAs($this->member([]))->get($pdf(1))->assertForbidden();
    }

    public function test_private_evidence_is_verified_and_bound_to_the_lab_review_and_decision(): void
    {
        Storage::fake('local');
        $item = ManagementReviewDecision::factory()->forReview($this->review)->active()->create(['owner_id' => $this->owner->id]);
        $this->decision('implement', $item, ['attachment_files' => [UploadedFile::fake()->createWithContent('copia.txt', 'Registo revisto')]])->assertRedirect();
        $row = $this->page()['commitments'][0];
        $file = $row['events'][0]['files'][0];
        $this->assertSame('copia.txt', $file['name']);
        $this->assertArrayNotHasKey('sha256', $file);
        $this->assertSame('Registo revisto', $this->get($file['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->streamedContent());
        $original = $item->getMedia('attachments')->sole();
        $other = ManagementReviewDecision::factory()->create(['lab_id' => $this->lab->id]);
        $this->get(route('management-reviews.decisions.files', [$other->review_id, $item, $original->id]))->assertNotFound();
        $this->get(route('management-reviews.decisions.files', [$other->review_id, $other, $original->id]))->assertNotFound();
        $this->actingAs($this->member([]))->get($file['url'])->assertForbidden();
        $this->actingAs($this->operator);
        Storage::disk('local')->put($original->getPathRelativeToRoot(), 'Alteração');
        $this->get($file['url'])->assertConflict();
        $this->decision('verify', $item, ['attachment_files' => [UploadedFile::fake()->create('script.exe', 1, 'application/x-dosexec')]])->assertUnprocessable();
        $this->assertSame('implemented', $item->fresh()->status);
    }

    public function test_evidence_and_progress_are_rolled_back_if_the_audit_trail_fails(): void
    {
        Storage::fake('local');
        $item = ManagementReviewDecision::factory()->forReview($this->review)->active()->create(['owner_id' => $this->owner->id]);
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === ManagementReviewDecision::LOG && $log->event === 'implement') {
                $log->properties = collect([]);
            }
        });
        $this->decision('implement', $item, ['attachment_files' => [UploadedFile::fake()->createWithContent('copia.txt', 'Registo revisto')]])->assertJsonValidationErrors('history');
        $this->assertSame('open', $item->fresh()->status);
        $this->assertNull($item->fresh()->implemented_at);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        Notification::assertNothingSent();
    }

    public function test_only_the_owner_or_editors_can_add_work_and_assignments_are_locked_to_active_members(): void
    {
        $other = $this->member(['view_occurrences']);
        $outsider = User::factory()->create();
        $this->decision('propose', null, ['owner_id' => $outsider->id])->assertJsonValidationErrors('owner_id');
        $this->decision('propose', null, ['verify_on' => '2026-12-01'])->assertJsonValidationErrors('verify_on');
        $this->decision('propose')->assertRedirect();
        $item = $this->review->commitments()->sole();
        $this->decision('edit', $item, ['category' => 'resources'])->assertRedirect();
        $this->assertSame('resources', $item->fresh()->category);
        $this->minutes('submit')->assertRedirect();
        $handoff = Notification::sent($this->owner, OperationalNotification::class)->sole();
        $old = $item->fresh()->revision();
        $this->actingAs($other)->decision('note', $item)->assertForbidden();
        $this->actingAs($this->owner)->decision('reassign', $item, $this->proposal())->assertForbidden();
        $this->actingAs($this->operator)->decision('reassign', $item, [...$this->proposal(), 'owner_id' => $other->id])->assertRedirect();
        $this->assertFalse($handoff->shouldSend($this->owner, 'database'));
        $this->actingAs($this->owner)->decision('implement', $item)->assertForbidden();
        $this->actingAs($other)->decision('implement', $item, ['revision' => $old])->assertJsonValidationErrors('revision');
        $this->decision('note', $item)->assertRedirect();
        $this->actingAs($this->operator);
        $this->decision('withdraw', $item, ['note' => null])->assertJsonValidationErrors('note');
        $this->decision('withdraw', $item)->assertRedirect();
        $this->decision('implement', $item)->assertJsonValidationErrors('operation');
        $this->decision('reopen', $item)->assertRedirect();
        $this->decision('note', $item, ['context_lab_id' => VAPLab::factory()->create()->id])->assertJsonValidationErrors('context_lab_id');
        $foreign = ManagementReviewDecision::factory()->active()->create();
        $this->decision('note', $foreign)->assertNotFound();
        $local = ManagementReviewDecision::factory()->active()->create(['lab_id' => $this->lab->id]);
        $this->decision('note', $local)->assertNotFound();
        $this->withSession(['impersonate' => true])->decision('note', $item)->assertForbidden();
        $this->minutes('reopen', ['reason' => 'Acrescentar os recursos.'])->assertForbidden();
    }

    public function test_a_proposal_preserves_its_source_and_cannot_be_replaced_by_someone_without_access(): void
    {
        $lot = $this->lot(['code' => 'MR-CLIENT-SECRET']);
        $this->decision('propose', null, ['source_type' => 'qc_entry', 'source_id' => $lot->id])->assertRedirect();
        $item = $this->review->commitments()->sole();
        $limited = $this->member(['edit_occurrences', 'view_occurrences']);
        $this->actingAs($limited);
        $this->assertTrue($this->page()['commitments'][0]['restricted']);
        $this->decision('edit', $item)->assertForbidden();
        $this->decision('discard', $item)->assertForbidden();
        $this->minutes('submit')->assertJsonValidationErrors('decisions');
        $this->actingAs($this->operator);
        $this->minutes('submit')->assertRedirect();
        $source = $this->page()['briefing']['commitments'][0]['source'];
        $this->assertSame('MR-CLIENT-SECRET', $source['reference']);
        $lot->update(['name' => 'Nome actual']);
        $this->assertSame('Material interno reservado', $this->page()['briefing']['commitments'][0]['source']['title']);
        $this->assertSame('Nome actual', $this->page()['commitments'][0]['source']['title']);
        $this->actingAs($limited);
        $page = $this->page();
        $this->assertNull($page['briefing']['commitments'][0]['source']);
        $this->assertStringNotContainsString('MR-CLIENT-SECRET', json_encode($page, JSON_THROW_ON_ERROR));
    }

    public function test_only_current_lab_records_are_searchable_and_individual_results_do_not_reload_the_briefing(): void
    {
        $lot = $this->lot(['code' => 'CQ-IMS-245']);
        $this->lot(['code' => 'CQ-IMS-145', 'lab_id' => VAPLab::factory()->create()->id]);
        $this->lot(['code' => 'CQ-IMS-444', 'client_submitted_info' => ['request_origin' => 'client']]);
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $search = fn (string $origin, string $term): TestResponse => $this->get(route('management-reviews.show', [$this->review, 'origin' => $origin, 'term' => $term]), [
            'X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'ManagementReviews/Show', 'X-Inertia-Partial-Data' => 'sourceChoices',
        ]);
        $search('internal_qc', 'cq-ims-')->assertOk()->assertJsonCount(1, 'props.sourceChoices')
            ->assertJsonPath('props.sourceChoices.0.id', $lot->id)->assertJsonMissingPath('props.inputs')->assertJsonMissingPath('props.commitments');
        $search('non_conformities', $case->nc_number)->assertOk()->assertJsonPath('props.sourceChoices.0.id', $case->id);
        $search('corrective_actions', '#'.$action->id)->assertOk()->assertJsonPath('props.sourceChoices.0.id', $action->id);
        $this->actingAs($this->member(['view_occurrences', 'edit_occurrences']));
        $search('internal_qc', 'CQ-IMS-')->assertOk()->assertJsonPath('props.sourceChoices', []);
        $this->actingAs($this->owner);
        $search('non_conformities', $case->nc_number)->assertForbidden();
    }

    public function test_a_source_can_be_taken_to_the_right_meeting_without_duplicate_entry_or_exposing_other_labs(): void
    {
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $lot = $this->lot();
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $point = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id]);
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'status' => 'closed']);
        $finding = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $audit->id, 'verdict' => 'observation']);
        $foreign = VAPLab::factory()->create();
        ManagementReview::factory()->create(['lab_id' => $foreign->id, 'status' => 'planned']);
        ManagementReview::factory()->create(['lab_id' => $this->lab->id, 'status' => 'completed']);
        $inputs = ['qc_entry' => $lot->id, 'chart_point' => $point->id, 'audit_check' => $finding->id, 'non_conformity' => $case->id, 'corrective_action' => $action->id];
        foreach ($inputs as $type => $id) {
            $params = ['source_type' => $type, 'source_id' => $id];
            $choice = route('management-reviews.prepare', $params);
            $this->get($choice)->assertInertia(fn (Assert $p) => $p->component('ManagementReviews/SelectReview')
                ->where('source.id', $id)->where('source.type', $type)->has('reviews.data', 1)->where('linked', []));
            $this->get(route('management-reviews.show', [$this->review, ...$params]))->assertInertia(fn (Assert $p) => $p
                ->where('proposedSource.type', $type)->where('proposedSource.id', $id));
            $this->decision('propose', null, $params)->assertRedirect();
            $this->get($choice)->assertInertia(fn (Assert $p) => $p->has('linked', 1)->where('linked.0.label', 'Por aprovar'));
        }
        $this->minutes('submit')->assertRedirect();
        $this->get($choice)->assertInertia(fn (Assert $p) => $p->has('reviews.data', 0)->has('linked', 1)->where('linked.0.label', 'Por executar'));
        $this->get(route('control-charts.show', ['chart' => $chart->id, 'point' => $point->id]))
            ->assertInertia(fn (Assert $p) => $p->where('reviewDecisions.0.source_id', $point->id));
        $this->get(route('management-reviews.prepare', ['source_type' => 'qc_entry', 'source_id' => $this->lot(['lab_id' => $foreign->id])->id]))->assertNotFound();
        $this->get(route('management-reviews.prepare', ['source_type' => 'invalid', 'source_id' => $lot->id]))->assertNotFound();
        $this->actingAs($this->owner)->get($choice)->assertForbidden();
        $this->actingAs($this->member(['edit_occurrences', 'view_occurrences']))
            ->get(route('management-reviews.prepare', ['source_type' => 'qc_entry', 'source_id' => $lot->id]))->assertNotFound();
    }

    public function test_scheduling_from_an_origin_carries_the_link_and_respects_the_period_and_approval_freeze(): void
    {
        $params = ['source_type' => 'qc_entry', 'source_id' => $this->lot()->id];
        $url = route('management-reviews.store', $params);
        $input = [
            'review_date' => '2026-12-20', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30',
            'scope' => 'Revisão mensal', 'agenda' => 'Avaliar os desvios.', 'context_lab_id' => $this->lab->id,
            'participant_ids' => [$this->owner->id], 'conducted_by_id' => $this->operator->id,
        ];
        $this->postJson($url, [...$input, 'period_to' => '2026-12-25'])->assertJsonValidationErrors('period_to');
        $this->postJson($url, [...$input, 'period_to' => '2026-10-25'])->assertJsonValidationErrors('period_to');
        $this->postJson($url, [...$input, 'participant_ids' => [$this->owner->id, $this->owner->id]])->assertJsonValidationErrors('participant_ids.0');
        $this->postJson($url, [...$input, 'context_lab_id' => VAPLab::factory()->create()->id])->assertJsonValidationErrors('context_lab_id');
        $stored = $this->postJson($url, $input)->assertRedirect();
        $this->review = ManagementReview::query()->where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
        $stored->assertRedirect(route('management-reviews.show', [$this->review, ...$params]));
        $page = $this->page();
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-30'], $page['period']);
        $this->assertSame(0, collect($page['inputs'])->firstWhere('key', 'internal_qc')['value']);
        $this->assertSame(1, collect($page['inputs'])->firstWhere('key', 'internal_qc')['pending']);
        $this->assertSame([$this->owner->id], $page['review']['participant_ids']);
        $this->assertSame([], $page['commitments']);
        $this->putJson(route('management-reviews.update', $this->review), [
            'revision' => $page['revision'], 'summary' => 'Record', 'decisions' => 'Example', 'status' => 'completed',
            'approved_by_id' => $this->operator->id,
        ])->assertJsonValidationErrors('status');
        $this->minutes('submit')->assertJsonValidationErrors('operation');
        $this->assertFalse($this->review->fresh()->pendingApproval());
    }

    public function test_future_meetings_and_changed_approval_or_execution_rights_cannot_strand_a_proposal(): void
    {
        $this->review->update(['review_date' => '2027-01-03']);
        $this->decision('propose')->assertJsonValidationErrors('due_on');
        $this->decision('propose', null, ['due_on' => '2027-01-04', 'verify_on' => '2027-01-21'])->assertRedirect();
        $this->minutes('submit')->assertJsonValidationErrors('review_date');
        $item = $this->review->commitments()->sole();
        $this->review->update(['review_date' => today()]);
        $this->owner->update(['is_active' => false]);
        $this->assertTrue($this->page()['commitments'][0]['needs_owner']);
        $this->minutes('submit')->assertJsonValidationErrors('owner_id');
        $this->owner->update(['is_active' => true]);
        $signer = $this->member(['edit_occurrences', 'view_occurrences']);
        $this->review->update(['approved_by_id' => $signer->id]);
        $eligible = fn (): bool => collect($this->page()['team'])->firstWhere('id', $signer->id)['approve'];
        $this->assertFalse($eligible());
        $this->minutes('submit')->assertJsonValidationErrors('approved_by_id');
        $signer->givePermissionTo(['view_samples', 'view_control_charts']);
        $this->assertTrue($eligible());
        $this->minutes('submit')->assertRedirect();
        $this->owner->update(['is_active' => false]);
        $this->actingAs($signer)->minutes('approve')->assertJsonValidationErrors('owner_id');
        $this->assertTrue($this->review->fresh()->pendingApproval());
        $this->assertSame('proposed', $item->fresh()->status);
        $this->owner->update(['is_active' => true]);
        $this->minutes('approve')->assertRedirect();
        $this->owner->revokePermissionTo('view_occurrences');
        $this->get(route('management-reviews.index', ['queue' => 'unassigned']))->assertInertia(fn (Assert $p) => $p
            ->where('followUp.total', 1)->where('followUp.items.0.needs_owner', true)->where('followUp.items.0.id', $item->id));
        $this->decision('reassign', $item, [...$this->proposal(), 'owner_id' => $this->operator->id])->assertRedirect();
        $this->get(route('management-reviews.index', ['queue' => 'unassigned']))->assertInertia(fn (Assert $p) => $p->where('followUp.total', 0));
        $this->assertSame($this->owner->name, $this->page()['briefing']['commitments'][0]['owner']);
    }

    public function test_the_previous_review_and_effective_decisions_are_preserved_with_the_new_minutes(): void
    {
        $first = $this->review;
        $first->update(['decisions' => 'Manter o plano inicial.']);
        $this->decision('propose')->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $this->travel(3)->days();
        $item = $first->commitments()->sole();
        $this->decision('implement', $item)->assertRedirect();
        $this->decision('verify', $item)->assertRedirect();
        $this->review = ManagementReview::factory()->create(['lab_id' => $this->lab->id, 'status' => 'in_progress',
            'conducted_by_id' => $this->operator->id, 'approved_by_id' => $this->operator->id, 'summary' => 'Eficácia adequada.', 'decisions' => 'Manter.']);
        $page = $this->page();
        $this->assertSame('2026-12-21', $page['period']['from']);
        $this->assertSame(1, $page['previousDecisions']['verified']);
        $this->assertSame(0, $page['previousDecisions']['value']);
        $this->minutes('submit')->assertRedirect();
        $current = $this->review;
        $this->review = $first;
        $this->minutes('reopen', ['reason' => 'Ajustar as deliberações.'])->assertRedirect();
        $this->decision('reopen', $item)->assertRedirect();
        $first->update(['decisions' => 'Texto alterado na versão seguinte.']);
        $this->review = $current;
        $page = $this->page();
        $this->assertSame(1, $page['previousDecisions']['verified']);
        $this->assertSame('Manter o plano inicial.', $page['previous']['decisions']);
        $this->assertSame(1, $page['previous']['issue']);
        $this->minutes('reopen', ['reason' => 'Rever valores.'])->assertRedirect();
        $this->assertSame(0, $this->page()['previousDecisions']['verified']);
        $this->assertSame(1, $this->page()['previousDecisions']['value']);
    }

    public function test_a_failed_signature_rolls_back_every_proposal_and_keeps_a_discarded_proposal_out_of_the_minutes(): void
    {
        $this->decision('propose')->assertRedirect();
        $old = $this->review->commitments()->sole();
        $this->decision('discard', $old, ['note' => null])->assertJsonValidationErrors('note');
        $this->decision('discard', $old, ['note' => 'Proposta repetida.'])->assertRedirect();
        $this->assertSoftDeleted($old);
        $this->assertTrue($old->history()->where('event', 'discard')->exists());
        $this->minutes('submit')->assertJsonValidationErrors('decisions');
        $this->decision('propose', null, ['decision' => 'Rever a distribuição.'])->assertRedirect();
        $this->decision('propose', null, ['decision' => 'Actualizar o plano de formação.'])->assertRedirect();
        $revision = $this->review->fresh()->revision();
        $block = true;
        ISOActivityLog::creating(function (ISOActivityLog $log) use (&$block): void {
            if ($block && $log->log_name === ManagementReview::LOG && $log->event === 'approve') {
                $log->properties = collect([]);
            }
        });
        $this->minutes('submit')->assertJsonValidationErrors('history');
        $this->assertSame($revision, $this->review->fresh()->revision());
        $this->assertNull($this->review->fresh()->minutes);
        $this->assertSame(2, $this->review->commitments()->where('status', 'proposed')->whereNull('activated_at')->count());
        $this->assertSame(0, $this->review->commitments()->whereHas('history', fn ($query) => $query->where('event', 'activate'))->count());
        Notification::assertNothingSent();
        $block = false;
        $this->minutes('submit')->assertRedirect();
        $this->assertSame(2, $this->review->commitments()->where('status', 'open')->count());
        $this->assertCount(2, $this->review->fresh()->minutes['commitments']);
        $this->assertCount(2, Notification::sent($this->owner, OperationalNotification::class));
    }

    public function test_starting_and_assessing_a_review_record_history_without_obscuring_the_next_input(): void
    {
        $this->review->update(['status' => 'planned', 'participant_ids' => [(string) $this->operator->id, (string) $this->owner->id]]);
        $this->put(route('management-reviews.update', $this->review), [
            'status' => 'planned', 'participant_ids' => [(string) $this->owner->id, (string) $this->operator->id],
            'context_lab_id' => $this->lab->id, 'revision' => $this->review->fresh()->revision(),
        ])->assertRedirect();
        $this->assertSame([$this->owner->id], $this->review->fresh()->participant_ids);
        $this->put(route('management-reviews.update', $this->review), [
            'status' => 'in_progress', 'revision' => $this->review->fresh()->revision(), 'context_lab_id' => $this->lab->id,
        ])->assertRedirect()->assertSessionMissing('success');
        $this->assertSame('started', $this->page()['history'][0]['event']);
        $topic = $this->page()['inputs'][0];
        $this->minutes('assess', ['input_key' => $topic['key'], 'assessment' => 'reviewed', 'input_revision' => $topic['version']])
            ->assertRedirect()->assertSessionMissing('success');
        $this->assertSame('assess', $this->page()['history'][0]['event']);
    }

    public function test_register_and_follow_up_search_keep_their_own_counts_and_ignore_literal_wildcards(): void
    {
        $this->decision('propose')->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $item = $this->review->commitments()->sole();
        ManagementReview::factory()->create(['lab_id' => $this->lab->id, 'scope' => 'Acompanhamento anual', 'review_date' => '2025-01-03']);
        ManagementReview::factory()->create(['scope' => 'Rever os modelos em circulação.']);
        $register = fn (array $filters): TestResponse => $this->get(route('management-reviews.index', $filters));
        $register(['q' => 'REVER OS MODELOS'])->assertInertia(fn (Assert $p) => $p
            ->where('reviews.total', 1)->where('reviews.data.0.id', $this->review->id)->where('stats.completed', 1)->where('stats.planned', 0));
        $register(['q' => '2025'])->assertInertia(fn (Assert $p) => $p->where('stats.total', 1)->where('stats.planned', 1));
        $register(['q' => '%_'])->assertInertia(fn (Assert $p) => $p->where('stats.total', 0)->where('reviews.total', 0));
        $register(['queue' => 'all', 'q' => 'circulacao'])->assertInertia(fn (Assert $p) => $p
            ->where('followUp.total', 1)->where('followUp.items.0.id', $item->id)->where('stats.total', 2));
        $register(['queue' => 'all', 'q' => 'sem ligação'])->assertInertia(fn (Assert $p) => $p->where('followUp.total', 0)->where('followUp.counts.all', 1));
    }

    public function test_a_selected_record_outside_the_suggested_five_is_rechecked_before_submission(): void
    {
        foreach (range(1, 5) as $day) {
            $this->lot(['received_at' => today()->subDays($day)]);
        }
        $linked = $this->lot(['received_at' => now()]);
        $this->decision('propose', null, ['source_type' => 'qc_entry', 'source_id' => $linked->id])->assertRedirect();
        $page = $this->page();
        $suggestions = collect($page['inputs'])->firstWhere('key', 'internal_qc')['records'];
        $this->assertCount(5, $suggestions);
        $this->assertNotContains($linked->id, array_column($suggestions, 'id'));
        $linked->update(['name' => 'Identificação revista no registo.']);
        $this->minutes('submit', ['input_revision' => $page['briefing']['fingerprint']])->assertJsonValidationErrors('input_revision');
        $this->assertSame('proposed', $this->review->commitments()->sole()->status);
        $this->minutes('submit')->assertRedirect();
        $this->assertSame('Identificação revista no registo.', $this->page()['briefing']['commitments'][0]['source']['title']);
    }

    public function test_a_proposal_with_a_retired_source_is_returned_for_relinking_before_activation(): void
    {
        $lot = $this->lot();
        $approver = $this->member(['edit_occurrences', 'view_occurrences', 'view_samples', 'view_control_charts']);
        $this->review->update(['approved_by_id' => $approver->id]);
        $this->decision('propose', null, ['source_type' => 'qc_entry', 'source_id' => $lot->id])->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $item = $this->review->commitments()->sole();
        $lot->update(['client_submitted_info' => ['request_origin' => 'client']]);
        $this->actingAs($approver);
        $page = $this->page();
        $this->assertTrue($page['commitments'][0]['missing_source']);
        $this->assertSame($lot->id, $page['briefing']['commitments'][0]['source']['id']);
        $this->minutes('approve')->assertJsonValidationErrors('decisions');
        $this->assertSame('proposed', $item->fresh()->status);
        $this->minutes('return', ['reason' => 'Confirmar a origem.'])->assertRedirect();
        $this->actingAs($this->operator);
        $this->minutes('submit')->assertJsonValidationErrors('decisions');
        $replacement = $this->lot();
        $this->decision('edit', $item, ['source_type' => 'qc_entry', 'source_id' => $replacement->id])->assertRedirect();
        $this->minutes('submit')->assertRedirect();
        $this->actingAs($approver)->minutes('approve')->assertRedirect();
        $this->assertSame($replacement->id, $item->fresh()->source_id);
        $this->assertSame('open', $item->fresh()->status);
    }

    public function test_the_demonstration_data_is_a_draft_in_its_own_laboratory(): void
    {
        $this->seed(ManagementReviewDecisionSeeder::class);
        $item = ManagementReviewDecision::query()->latest('id')->firstOrFail();
        $this->assertNotSame($this->lab->id, $item->lab_id);
        $this->assertSame($item->lab_id, $item->review->lab_id);
        $this->assertSame('proposed', $item->status);
        $this->assertSame($item->owner_id, $item->review->conducted_by_id);
        $this->get($item->url())->assertNotFound();
        $this->actingAs($item->owner)->withSession(['active_lab_id' => $item->lab_id])->get($item->url())
            ->assertInertia(fn (Assert $p) => $p->where('selectedDecision', $item->id)->where('commitments.0.needs_owner', false));
    }
}
