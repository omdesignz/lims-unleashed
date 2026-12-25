<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use App\Models\QualityImprovement;
use App\Models\User;
use App\Models\VAPLab;
use App\Notifications\OperationalNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ExercisesImprovements;
use Tests\TestCase;

class QualityImprovementWorkflowTest extends TestCase
{
    use ExercisesImprovements;

    public function test_a_proposal_becomes_assigned_work_and_only_an_independent_review_can_confirm_the_measured_gain(): void
    {
        $this->propose([], $this->owner)->assertRedirect();
        $this->item = QualityImprovement::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame('proposed', $this->details()['stage']);
        $this->assertSame('2026-10-11', $this->details()['deadline']);
        $this->work('plan', $this->plan(), $this->owner)->assertForbidden();
        $before = $this->item->revision();
        $this->work('plan', $this->plan())->assertRedirect();
        $this->work('note', ['revision' => $before, 'note' => 'Antiga'])->assertJsonValidationErrors('revision');
        $row = $this->details();
        $this->assertSame('implementing', $row['stage']);
        $this->assertSame(18.5, $row['baseline']);
        $this->assertCount(2, $row['actions']);
        $this->assertTrue($row['mine']);
        $step = $row['actions'][0]['id'];
        $this->work('complete', ['action_id' => $step, 'note' => 'Tentativa'])->assertForbidden();
        $this->work('complete', ['action_id' => $step, 'note' => 'Registo instalado.'], $this->owner)->assertRedirect();
        $this->work('complete', ['action_id' => $step, 'note' => 'Repetição.'], $this->owner)->assertJsonValidationErrors('action_id');
        $this->assertSame(1, $this->details()['done']);
        $fields = [...$this->checkFields(), 'result' => '9,25'];
        $this->work('verify', $fields, $this->reviewer)->assertJsonValidationErrors('operation');
        $this->work('complete', ['action_id' => $row['actions'][1]['id'], 'note' => 'Cliente contactado.'])->assertRedirect();
        $this->assertSame('verifying', $this->details()['stage']);
        $this->work('verify', $fields, $this->reviewer)->assertJsonValidationErrors('operation');
        $this->travel(7)->days();
        $this->work('verify', $fields)->assertForbidden();
        $this->work('verify', [...$fields, 'result' => 11], $this->reviewer)->assertJsonValidationErrors('outcome');
        $this->work('verify', $fields, $this->reviewer)->assertRedirect();
        $closed = $this->details();
        $this->assertSame('effective', $closed['stage']);
        $this->assertSame(9.25, $closed['result']);
        $this->assertSame('Incorporar na instrução de trabalho.', $closed['events'][0]['next_steps']);
        $this->assertSame(5, $this->item->history()->count());
        $report = $this->get(route('improvements.report', $this->item))->assertOk()->assertDownload($this->item->reference().'-v5.pdf');
        $this->assertStringStartsWith('%PDF-', $report->getContent());
        $this->assertTrue($report->headers->hasCacheControlDirective('private'));
        $this->assertTrue($report->headers->hasCacheControlDirective('no-store'));
        $this->work('verify', $fields, $this->reviewer)->assertJsonValidationErrors('operation');
        $this->get(route('improvements.index', ['queue' => 'effective']))->assertOk()->assertInertia(fn ($p) => $p
            ->where('improvements.total', 1)->where('results.effective', 1)->where('counts.open', 0));
    }

    public function test_a_missed_target_keeps_history_and_the_next_cycle_cannot_reuse_completed_steps(): void
    {
        $this->start();
        $this->work('plan', $this->plan())->assertRedirect();
        $this->completeAll();
        $first = $this->item->actions()->firstOrFail();
        $this->travel(8)->days();
        $fields = $this->checkFields();
        $this->work('verify', $fields, $this->reviewer)->assertJsonValidationErrors('result');
        $this->work('verify', [...$fields, 'result' => 12, 'outcome' => 'ineffective'], $this->reviewer)->assertRedirect();
        $this->assertSame('rework', $this->details()['stage']);
        $this->assertSame(12.0, $this->item->refresh()->result);
        $this->assertSame('2026-10-19', $this->details()['decide_by']);
        $this->work('plan', [...$this->plan(), 'baseline' => 12])->assertRedirect();
        $this->work('complete', ['action_id' => $first->id, 'note' => 'Repetida.'], $this->owner)->assertJsonValidationErrors('action_id');
        $this->assertNull($this->details()['result']);
        $this->assertSame(0, $this->details()['done']);
        $this->assertCount(4, $this->details()['actions']);
        $this->completeAll();
        $this->travel(7)->days();
        $this->work('verify', [...$this->checkFields(), 'result' => 0], $this->reviewer)->assertRedirect();
        $this->assertSame(0.0, $this->item->refresh()->result);
        $events = collect($this->details()['events'])->where('operation', 'verify');
        $this->assertSame(['effective', 'ineffective'], $events->pluck('outcome')->all());
        $this->assertSame([2, 1], $events->pluck('cycle')->all());
        $this->work('reopen', [])->assertJsonValidationErrors('note');
        $this->work('reopen', ['note' => 'Novos dados.'])->assertRedirect();
        $this->assertSame('rework', $this->details()['stage']);
        $this->work('dismiss', ['note' => 'O serviço deixou de existir.'])->assertRedirect();
        $this->assertSame('dismissed', $this->details()['stage']);
        $this->work('edit', [])->assertJsonValidationErrors('title');
        $this->work('plan', $this->plan())->assertJsonValidationErrors('operation');
        $this->work('reopen', ['note' => 'O serviço voltou a ser pedido.'])->assertRedirect();
        $this->assertSame(2, $this->details()['cycle']);
    }

    public function test_invalid_targets_timing_owners_and_forgeries_cannot_leave_partial_plans(): void
    {
        $this->start();
        $plan = $this->plan();
        $elsewhere = $this->member(['view_occurrences'], VAPLab::factory()->create());
        $disabled = $this->member(['view_occurrences']);
        $disabled->update(['is_active' => false]);
        foreach ([
            ['baseline', ['baseline' => '1,23456']],
            ['baseline', ['baseline' => -5, 'unit' => '%']],
            ['target', ['target' => 18.5]],
            ['target', ['target' => 101, 'unit' => '%', 'direction' => 'at_least']],
            ['reviewer_id', ['reviewer_id' => $this->owner->id]],
            ['reviewer_id', ['reviewer_id' => $disabled->id]],
            ['owner_id', ['owner_id' => $elsewhere->id]],
            ['actions.1.due_on', ['verify_on' => '2026-10-06']],
            ['actions.1.owner_id', ['actions' => [$plan['actions'][0], [...$plan['actions'][1], 'owner_id' => $elsewhere->id]]]],
            ['actions.1.owner_id', ['reviewer_id' => $this->operator->id]],
            ['actions.0', ['actions' => [[...$plan['actions'][0], 'implementation' => 'Forjada']]]],
            ['actions', ['actions' => []]],
            ['required_links', ['required_links' => [999]]],
            ['status', ['status' => 'effective']],
            ['evidence_stamp', ['evidence_stamp' => str_repeat('0', 64)]],
        ] as [$field, $overrides]) {
            $this->work('plan', [...$plan, ...$overrides])->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, $this->item->actions()->count());
        $this->assertSame(1, $this->item->history()->count());
        $this->work('plan', $plan)->assertRedirect();
        $this->work('dismiss', ['note' => 'Não deve saltar a execução.'])->assertJsonValidationErrors('operation');
        $this->work('revise', ['note' => 'Mudar a abordagem.'])->assertRedirect();
        $this->assertSame('rework', $this->details()['stage']);
    }

    public function test_proposals_and_evidence_are_scoped_to_the_active_lab_reader_and_revision(): void
    {
        Storage::fake('local');
        $peer = VAPLab::factory()->create();
        $member = $this->member([QualityImprovement::MANAGE], $peer);
        $this->propose(['lab_id' => $peer->id])->assertJsonValidationErrors('lab_id');
        $this->propose(['context_lab_id' => $peer->id])->assertJsonValidationErrors('context_lab_id');
        $this->propose([], $this->member([]))->assertForbidden();
        $this->start();
        $this->work('note', ['note' => 'Origem identificada.', 'attachment_files' => [UploadedFile::fake()->createWithContent('prova.txt', 'evidência do ensaio')]], $this->owner)->assertRedirect();
        $url = $this->details()['events'][0]['files'][0]['url'];
        $this->get($url)->assertOk()->assertDownload();
        $this->get($this->item->url())->assertOk();
        $this->actingAs($member)->withSession(['active_lab_id' => $peer->id]);
        $this->get($this->item->url())->assertNotFound();
        $this->get($url)->assertNotFound();
        $this->get(route('improvements.index'))->assertOk()->assertInertia(fn ($p) => $p->where('counts.all', 0));
        $this->postJson(route('improvements.work', $this->item), [
            'operation' => 'note', 'context_lab_id' => $peer->id, 'revision' => $this->item->refresh()->revision(), 'note' => 'De fora.',
        ])->assertNotFound();
        $this->asMember($this->member([]))->get($this->item->url())->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->asMember($this->operator)->withSession(['impersonate' => true]);
        $this->work('note', ['note' => 'Proibido'])->assertForbidden();
        $this->propose()->assertForbidden();
        session()->forget('impersonate');
        $file = $this->item->getFirstMedia('attachments');
        Storage::disk('local')->put($file->getPathRelativeToRoot(), 'alterada');
        $this->get($url)->assertStatus(409);
        $this->assertSame(2, $this->item->refresh()->workflow_revision);
    }

    public function test_handover_preserves_completed_work_and_rechecks_assignees_when_the_notice_is_delivered(): void
    {
        $this->start();
        $this->work('plan', $this->plan())->assertRedirect();
        $notice = fn (User $person, string $role) => Notification::sent($person, OperationalNotification::class)
            ->first(fn ($notice): bool => $notice->payload['key'] === 'quality.improvement.assigned' && $notice->payload['context']['role'] === $role);
        $sent = $notice($this->owner, 'execute');
        $this->assertNotNull($sent);
        $this->assertTrue($sent->shouldSend($this->owner, 'database'));
        $step = $this->item->actions()->firstOrFail();
        $new = $this->member(['view_occurrences']);
        $move = ['owner_id' => $new->id, 'action_id' => $step->id, 'due_on' => '2026-10-07', 'note' => 'Mudança de turno.'];
        $this->work('reassign', [...$move, 'owner_id' => $this->reviewer->id])->assertJsonValidationErrors('owner_id');
        $this->work('reassign', [...$move, 'due_on' => '2026-10-18'])->assertJsonValidationErrors('due_on');
        $this->work('reassign', $move)->assertRedirect();
        $this->assertFalse($sent->shouldSend($this->owner, 'database'));
        $this->assertTrue($notice($new, 'execute')->shouldSend($new, 'database'));
        $this->work('complete', ['note' => 'Anterior', 'action_id' => $step->id], $this->owner)->assertForbidden();
        $this->completeAll();
        $this->assertFalse($notice($new, 'execute')->shouldSend($new, 'database'));
        $review = $notice($this->reviewer, 'review');
        $this->assertTrue($review->shouldSend($this->reviewer, 'database'));
        $this->reviewer->update(['is_active' => false]);
        $this->assertFalse($review->shouldSend($this->reviewer, 'database'));
        $this->assertTrue($this->details()['unavailable']);
        $replacement = $this->member(['view_occurrences']);
        $dates = ['owner_id' => $this->owner->id, 'reviewer_id' => $replacement->id, 'verify_on' => '2026-10-12', 'note' => 'Substituição.'];
        $this->work('reschedule', [...$dates, 'reviewer_id' => $new->id])->assertJsonValidationErrors('reviewer_id');
        $this->work('reschedule', $dates)->assertRedirect();
        $this->assertFalse($this->details()['unavailable']);
        $this->assertSame(2, $this->details()['done']);
        $this->assertTrue($notice($replacement, 'review')->shouldSend($replacement, 'database'));
    }

    public function test_a_proposal_can_be_redirected_and_declined_with_a_recoverable_reason_but_not_silently_removed(): void
    {
        $this->start();
        $row = $this->details();
        $change = [
            'owner_id' => $this->owner->id, 'title' => 'Antecipar a confirmação', 'area' => 'customers', 'priority' => 'normal',
            'opportunity' => $row['opportunity'], 'benefit' => $row['benefit'], 'decide_by' => '2026-10-12',
        ];
        $this->work('edit', $change)->assertJsonValidationErrors('note');
        $this->work('edit', [...$change, 'note' => 'Atribuição à equipa de atendimento.'])->assertRedirect();
        $this->assertSame('2026-10-12', $this->details()['deadline']);
        $this->assertSame('Antecipar a confirmação', $this->details()['title']);
        $this->assertSame($row['title'], $this->details()['events'][0]['before']['title']);
        $this->work('dismiss', ['note' => 'Sem decisão.'], $this->owner)->assertForbidden();
        $this->work('dismiss')->assertJsonValidationErrors('note');
        $this->work('dismiss', ['note' => 'A alteração ficou sem objecto.'])->assertRedirect();
        $this->assertSame('dismissed', $this->details()['stage']);
        $this->work('reopen', ['note' => 'Os novos pedidos justificam reavaliar.'])->assertRedirect();
        $this->assertSame('proposed', $this->details()['stage']);
        $this->assertSame(0, $this->item->refresh()->cycle);
        $this->assertCount(4, $this->details()['events']);
    }

    public function test_a_history_failure_rolls_back_the_plan_and_private_evidence_with_its_parent_change(): void
    {
        Storage::fake('local');
        $this->start();
        $revision = $this->item->revision();
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === QualityImprovement::LOG && in_array($log->event, ['plan', 'note'], true)) {
                $log->properties = collect([]);
            }
        });
        $this->work('plan', $this->plan())->assertJsonValidationErrors('history');
        $this->assertSame(0, $this->item->actions()->count());
        $this->work('note', ['note' => 'Prova.', 'attachment_files' => [UploadedFile::fake()->createWithContent('registo.txt', 'evidência')]])->assertJsonValidationErrors('history');
        $this->assertSame($revision, $this->item->refresh()->revision());
        $this->assertSame(1, $this->item->history()->count());
        $this->assertCount(0, $this->item->getMedia('attachments'));
        $this->assertSame([], Storage::disk('local')->allFiles('quality-evidence'));
    }

    public function test_loss_of_access_by_a_coordinator_requires_a_handover_before_confirmation(): void
    {
        $this->start();
        $this->work('plan', $this->plan())->assertRedirect();
        $this->completeAll();
        $this->travel(8)->days();
        $this->owner->revokePermissionTo('view_occurrences');
        $this->assertTrue($this->details()['blocked']);
        $this->work('verify', [...$this->checkFields(), 'result' => 6], $this->reviewer)->assertJsonValidationErrors('outcome');
        $this->work('reschedule', [
            'owner_id' => $this->operator->id, 'reviewer_id' => $this->reviewer->id,
            'verify_on' => today()->toDateString(), 'note' => 'Nova coordenação.',
        ])->assertRedirect();
        $this->work('verify', [...$this->checkFields(), 'result' => 6], $this->reviewer)->assertRedirect();
        $this->assertSame('effective', $this->details()['stage']);
    }
}
