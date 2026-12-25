<?php

namespace Tests\Feature;

use App\Models\VAPLab;
use App\Notifications\OperationalNotification;
use App\Services\LaboratoryApprovalChain;
use App\Support\QualityAgenda;
use App\Support\QualityModuleNotifier;
use App\Support\Reports\QualityReport;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportScope;
use App\Support\Reports\ReportSheet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class CorrectiveActionPlanTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions;

    public function test_a_case_requires_an_investigation_an_implemented_plan_and_evidence_for_every_action(): void
    {
        $case = $this->openCase();
        $this->transition('resolve')->assertJsonValidationErrors('transition');
        $this->investigate();
        $this->assertSame('in_progress', $case->fresh()->status);
        $one = $this->implement();
        $this->work('plan', [...$this->planFields(), 'corrective_action' => 'Rever a lista de verificação.'])->assertRedirect();
        $two = $case->actions()->whereKeyNot($one->id)->sole();
        $this->transition('resolve')->assertJsonValidationErrors('transition');
        $page = $this->dossier();
        $this->assertSame(1, $page['plan']['implemented']);
        $this->assertFalse($page['plan']['ready']);
        $this->work('implement', ['action_id' => $two->id, 'evidence' => 'Lista n.º 3.'])->assertRedirect();
        $this->assertTrue($this->dossier()['plan']['ready']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify')->assertJsonValidationErrors('checks');
        $this->transition('verify', ['checks' => [$this->assessment($one)]])->assertJsonValidationErrors('checks');
        $this->transition('verify', ['checks' => [$this->assessment($one), $this->assessment($one)]])->assertUnprocessable();
        $this->transition('verify', ['checks' => [$this->assessment($one), [...$this->assessment($two), 'evidence' => '  ']]])->assertUnprocessable();
        $this->assertNull($one->fresh()->checked_at);
        $this->transition('verify', ['checks' => [$this->assessment($one), $this->assessment($two)]])->assertRedirect();
        $this->assertSame('resolved', $case->fresh()->status);
        $this->assertTrue($case->fresh()->was_effective);
        $this->assertTrue($one->fresh()->was_effective);
        $this->assertSame($this->operator->id, $two->fresh()->checked_by_id);
        $this->transition('close')->assertRedirect();
        $this->assertSame('closed', $case->fresh()->status);
        $this->work('withdraw', ['action_id' => $one->id, 'evidence' => 'Não se aplica.'])->assertUnprocessable();
        $history = $this->dossier()['nonConformity']['workflow_history'];
        $this->assertSame(['investigate', 'plan', 'implement', 'plan', 'implement', 'resolve', 'verify', 'close'], array_column($history, 'action'));
        $this->assertArrayNotHasKey('snapshot', $history[6]);
        $this->assertArrayNotHasKey('fingerprint', $history[6]);
        $this->assertArrayNotHasKey('before', $history[2]);
    }

    public function test_one_ineffective_action_prevents_automatic_closure_until_rework_and_verification(): void
    {
        $this->lab->forceFill(['non_conformity_closure_steps' => 2])->save();
        app(LaboratoryApprovalChain::class)->forget($this->lab->id);
        $case = $this->openCase();
        $this->investigate();
        $one = $this->implement();
        $two = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $input = ['request_id' => (string) Str::uuid(), 'checks' => [$this->assessment($one), $this->assessment($two, false)]];
        $this->transition('verify', $input)->assertRedirect()->assertSessionHas('warning', 'Eficácia insuficiente. O dossier voltou a tratamento.');
        $this->transition('verify', $input)->assertRedirect();
        $this->transition('verify', [...$input, 'checks' => [$this->assessment($one), $this->assessment($two)]])->assertConflict();
        $this->assertSame('in_progress', $case->fresh()->status);
        $this->assertFalse($case->fresh()->was_effective);
        $this->assertNull($case->fresh()->verified_at);
        $this->assertNull($case->fresh()->closed_at);
        $this->assertTrue($one->fresh()->was_effective);
        $this->assertFalse($two->fresh()->was_effective);
        $this->transition('resolve')->assertUnprocessable();
        $this->work('implement', ['action_id' => $two->id, 'evidence' => 'Sem novo plano'])->assertUnprocessable();
        $this->work('plan', [...$this->planFields(), 'action_id' => $two->id])->assertJsonValidationErrors('reason');
        $this->implement(['action_id' => $two->id, 'reason' => 'Eliminar a cópia anterior e repetir a verificação.']);
        $this->assertNull($two->fresh()->checked_at);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($one), $this->assessment($two)]])->assertRedirect();
        $this->assertSame('closed', $case->fresh()->status);
        $this->assertSame('ineffective', $case->fresh()->workflow_history[6]['outcome']);
        $this->assertSame('Nova divergência na revisão.', $case->fresh()->workflow_history[6]['checks'][1]['evidence']);
        $this->transition('reopen')->assertRedirect();
        $this->transition('resolve')->assertUnprocessable();
    }

    public function test_action_owners_and_permissions_are_rechecked_for_every_write(): void
    {
        $case = $this->openCase();
        $reader = $this->member(['view_occurrences']);
        $executor = $this->member(['view_occurrences', 'resolve_non_conformities']);
        $other = $this->member(['view_occurrences', 'resolve_non_conformities']);
        $foreign = $this->member(['view_occurrences', 'edit_occurrences'], VAPLab::factory()->create());
        foreach ([$foreign, $reader] as $invalid) {
            $this->work('plan', [...$this->planFields(), 'assigned_to_id' => $invalid->id])->assertJsonValidationErrors('assigned_to_id');
        }
        $this->work('plan', [...$this->planFields(), 'verification_due_on' => today()->toDateString()])->assertJsonValidationErrors('verification_due_on');
        $this->work('plan', [...$this->planFields(), 'assigned_to_id' => $executor->id, 'approved_at' => now(), 'was_effective' => true])->assertRedirect();
        $action = $case->actions()->sole();
        $this->assertNull($action->approved_at);
        $this->assertNull($action->was_effective);
        $input = ['action_id' => $action->id, 'evidence' => 'Lista corrigida.', 'implemented_by_id' => $reader->id];
        $this->actingAs($reader);
        $this->work('implement', $input)->assertForbidden();
        $this->actingAs($other);
        $this->work('implement', $input)->assertForbidden();
        $this->actingAs($executor);
        $this->work('plan', $this->planFields())->assertForbidden();
        $this->work('implement', $input)->assertRedirect();
        $this->assertSame($executor->id, $action->fresh()->implemented_by_id);
        $this->actingAs($this->operator)->withSession(['impersonate' => 1]);
        $this->work('withdraw', $input)->assertForbidden();
        $this->assertFalse($action->fresh()->trashed());
    }

    public function test_retries_stale_forms_and_different_dossiers_cannot_overwrite_the_plan(): void
    {
        $first = $this->openCase();
        $this->work('plan', $this->planFields())->assertRedirect();
        $foreign = $first->actions()->sole();
        $case = $this->openCase();
        $this->work('plan', [...$this->planFields(), 'action_id' => $foreign->id])->assertNotFound();
        $this->work('withdraw', ['action_id' => $foreign->id, 'evidence' => 'Retirada'])->assertNotFound();
        $plan = [...$this->planFields(), 'request_id' => (string) Str::uuid(), 'workflow_revision' => 0];
        $this->work('plan', $plan)->assertRedirect();
        $this->work('plan', $plan)->assertRedirect();
        $action = $case->actions()->sole();
        $this->assertSame(1, $case->fresh()->workflow_revision);
        $this->work('plan', [...$plan, 'corrective_action' => 'Substituição.'])->assertConflict();
        $this->work('plan', [...$plan, 'request_id' => (string) Str::uuid()])->assertJsonValidationErrors('workflow_revision');
        $edit = [...$this->payload(), 'nc_number' => $case->nc_number, 'actions' => []];
        $this->putJson(route('vap_non_conformities.update', $case), [...$edit, 'workflow_revision' => 0])->assertJsonValidationErrors('workflow_revision');
        $this->putJson(route('vap_non_conformities.update', $case), [...$edit, 'workflow_revision' => 1])->assertJsonValidationErrors('actions');
        $this->assertSame($action->id, $case->actions()->sole()->id);
        $this->work('withdraw', ['action_id' => $action->id, 'evidence' => 'Plano duplicado.'])->assertRedirect();
        $this->assertTrue($action->fresh()->trashed());
        $this->work('implement', ['action_id' => $action->id, 'evidence' => 'Não se aplica'])->assertNotFound();
        $this->transition('resolve')->assertUnprocessable();
        $this->assertSame('withdrawn', $this->dossier()['nonConformity']['actions'][0]['stage']);
    }

    public function test_implementation_and_verification_files_are_private_and_replays_do_not_attach_twice(): void
    {
        Storage::fake('local');
        $case = $this->openCase();
        $this->investigate();
        $this->work('plan', $this->planFields())->assertRedirect();
        $action = $case->actions()->sole();
        $input = ['action_id' => $action->id, 'evidence' => 'BO nº 24', 'request_id' => (string) Str::uuid()];
        foreach ([1, 2] as $attempt) {
            $this->work('implement', [...$input, 'attachment_files' => [UploadedFile::fake()->createWithContent('boletim.txt', 'BO 24')]])->assertRedirect();
        }
        $this->work('implement', [...$input, 'attachment_files' => [UploadedFile::fake()->createWithContent('boletim.txt', 'Substituição')]])->assertConflict();
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)],
            'attachment_files' => [UploadedFile::fake()->createWithContent('controlo.txt', 'CQ aprovado')]])->assertRedirect();
        $this->assertCount(2, $case->fresh()->getMedia('attachments'));
        $history = $this->dossier()['nonConformity']['workflow_history'];
        $this->assertSame($case->fresh()->getMedia('attachments')->pluck('id')->all(), [...$history[2]['attachment_ids'], ...$history[4]['attachment_ids']]);
        $attachment = $case->fresh()->getMedia('attachments')->last();
        $this->assertSame('local', $attachment->disk);
        $this->actingAs($this->member())->get(route('vap_non_conformities.attachments.show', [$case, $attachment]))->assertForbidden();
    }

    public function test_containment_can_be_logged_immediately_while_impact_and_cause_are_still_pending(): void
    {
        $case = $this->openCase();
        $this->work('investigate', ['containment' => 'Emissão suspensa.'])->assertRedirect();
        $this->assertSame('Emissão suspensa.', $case->fresh()->containment);
        $this->assertFalse($this->dossier()['plan']['ready']);
        $this->implement();
        $this->transition('resolve')->assertJsonValidationErrors('transition');
        $this->investigate();
        $this->work('investigate', ['containment' => 'Retenção confirmada.'])->assertRedirect();
        $this->assertSame('Dois relatórios a rever.', $case->fresh()->impact_assessment);
        $this->assertSame('Contenção · Emissão suspensa.', $case->fresh()->workflow_history[0]['evidence']);
        $this->transition('resolve')->assertRedirect();
    }

    public function test_quality_agenda_and_period_report_follow_the_work_and_retain_failed_assessments_after_rework(): void
    {
        $this->travelTo(today()->setDate(2026, 9, 3)->setTime(8, 0));
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->travel(8)->days();
        $agenda = app(QualityAgenda::class);
        $items = $agenda->items($this->operator, $this->lab->id);
        $this->assertCount(1, $items);
        $this->assertStringContainsString('Verificar a eficácia', $items[0]['note']);
        $this->assertSame('2026-09-10', $items[0]['due']);
        $this->assertSame(route('vap_non_conformities.show', [$case, 'action' => $action->id]), $items[0]['url']);
        $this->assertEmpty($agenda->items($this->member([]), $this->lab->id));
        $report = function (): array {
            $sheet = new ReportSheet;
            $range = ReportPeriod::between('2026-09-01', '2026-09-30');
            app(QualityReport::class)->write($sheet, new ReportScope($this->operator, $this->lab->id, $range));

            return collect($sheet->toArray()['figures'])->pluck('value', 'label')->all();
        };
        $this->assertSame(1, $report()['Acções em atraso hoje']);
        $this->transition('verify', ['checks' => [$this->assessment($action, false)]])->assertRedirect();
        $this->assertSame(0.0, $report()['Avaliações eficazes']);
        $this->implement(['action_id' => $action->id, 'reason' => 'Segunda intervenção.']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertRedirect();
        $this->assertEmpty($agenda->items($this->operator, $this->lab->id));
        $this->assertSame(50.0, $report()['Avaliações eficazes']);
        $this->assertSame(0, $report()['Acções em atraso hoje']);
    }

    public function test_reassignment_and_action_handoffs_only_notify_current_recipients_once(): void
    {
        $case = $this->openCase();
        $owner = $this->member(['view_occurrences', 'edit_occurrences']);
        $executor = $this->member(['view_occurrences', 'resolve_non_conformities']);
        $observer = $this->member(['view_occurrences']);
        Notification::fake();
        $this->putJson(route('vap_non_conformities.triage', $case), [
            'assigned_to_id' => $owner->id, 'due_date' => today()->addWeek()->toDateString(),
            'severity' => 'high', 'status' => 'opened', 'workflow_revision' => 0,
        ])->assertRedirect();
        Notification::assertSentToTimes($owner, OperationalNotification::class, 1);
        Notification::assertNotSentTo([$this->operator, $executor, $observer], OperationalNotification::class);
        $assignment = Notification::sent($owner, OperationalNotification::class)->sole();
        $this->assertTrue($assignment->shouldSend($owner, 'database'));
        $this->assertFalse($assignment->shouldSend($observer, 'database'));

        Notification::fake();
        $notifier = app(QualityModuleNotifier::class);
        $this->work('plan', [...$this->planFields(), 'assigned_to_id' => $executor->id])->assertRedirect();
        $action = $case->actions()->sole();
        $plan = collect($case->fresh()->workflow_history)->last();
        $url = route('vap_non_conformities.show', [$case, 'action' => $action->id]);
        $notifier->notifyActionHandoff($case, $plan);
        $notifier->notifyActionHandoff($case, $plan);
        Notification::assertSentToTimes($executor, OperationalNotification::class, 1);
        Notification::assertSentTo($executor, OperationalNotification::class, fn ($notice): bool => $notice->payload['action_url'] === $url);
        Notification::assertNotSentTo([$owner, $this->operator, $observer], OperationalNotification::class);
        $planNotice = Notification::sent($executor, OperationalNotification::class)->sole();
        $this->assertTrue($planNotice->shouldSend($executor, 'database'));
        $this->assertFalse($planNotice->shouldSend($this->operator, 'database'));

        $this->actingAs($executor);
        $this->work('implement', ['action_id' => $action->id, 'evidence' => 'Versão actualizada.'])->assertRedirect();
        $execution = collect($case->fresh()->workflow_history)->last();
        $notifier->notifyActionHandoff($case, $execution);
        $notifier->notifyActionHandoff($case, $execution);
        Notification::assertSentToTimes($owner, OperationalNotification::class, 1);
        Notification::assertSentTo($owner, OperationalNotification::class, fn ($notice): bool => $notice->payload['action_url'] === $url);
        Notification::assertNotSentTo([$this->operator, $observer], OperationalNotification::class);
        $executionNotice = Notification::sent($owner, OperationalNotification::class)->sole();
        $this->assertFalse($planNotice->shouldSend($executor, 'database'));
        $this->assertTrue($executionNotice->shouldSend($owner, 'database'));
        $this->assertTrue($assignment->shouldSend($owner, 'database'));
        $this->actingAs($this->operator);
        $this->putJson(route('vap_non_conformities.triage', $case), [
            'assigned_to_id' => $this->operator->id, 'due_date' => today()->addWeek()->toDateString(),
            'severity' => 'high', 'status' => 'in_progress', 'workflow_revision' => $case->fresh()->workflow_revision,
        ])->assertRedirect();
        $this->assertFalse($assignment->shouldSend($owner, 'database'));
        $this->assertFalse($executionNotice->shouldSend($owner, 'database'));
    }

    public function test_a_superseded_withdrawn_or_no_longer_authorised_assignment_is_never_delivered(): void
    {
        $case = $this->openCase();
        $owner = $this->member(['view_occurrences', 'edit_occurrences']);
        $notifier = app(QualityModuleNotifier::class);
        $this->work('plan', [...$this->planFields(), 'assigned_to_id' => $owner->id])->assertRedirect();
        $action = $case->actions()->sole();
        $initial = collect($case->fresh()->workflow_history)->last();
        $this->work('plan', [...$this->planFields(), 'action_id' => $action->id, 'assigned_to_id' => $owner->id,
            'due_at' => today()->addDays(3)->toDateTimeString()])->assertRedirect();
        $revised = collect($case->fresh()->workflow_history)->last();
        $this->work('plan', $this->planFields())->assertRedirect();
        $latest = collect($case->fresh()->workflow_history)->last();
        $this->work('withdraw', ['action_id' => $latest['action_id'], 'evidence' => 'Plano duplicado.'])->assertRedirect();
        $owner->revokePermissionTo('view_occurrences');
        $this->travel(7)->hours();
        Notification::fake();
        foreach ([$initial, $revised, $latest] as $prior) {
            $notifier->notifyActionHandoff($case, $prior);
        }
        Notification::assertNothingSent();
    }
}
