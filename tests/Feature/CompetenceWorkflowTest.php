<?php

namespace Tests\Feature;

use App\Models\CompetencePlan;
use App\Models\Department;
use App\Models\ISOActivityLog;
use App\Models\PersonnelQualification;
use App\Models\User;
use App\Models\VAPLab;
use App\Notifications\OperationalNotification;
use App\Support\PersonnelQualificationGate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

final class CompetenceWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepareLab;
    }

    private User $trainee;

    private User $trainer;

    private User $assessor;

    private CompetencePlan $plan;

    private Department $department;

    protected function setUp(): void
    {
        $this->prepareLab();
        $this->travelTo(Carbon::parse('2026-10-04 10:00'));
        foreach (['view_users', 'edit_users', 'view_activity_log'] as $name) {
            $this->operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->trainee = $this->member();
        $this->trainer = $this->member();
        $this->assessor = $this->member();
        $this->department = Department::factory()->create();
        Storage::fake('local');
    }

    private function as(User $user): static
    {
        inertia()->flushShared();

        return $this->actingAs($user)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @return array<string,mixed> */
    private function schedule(): array
    {
        return [
            'trainer_id' => $this->trainer->id, 'assessor_id' => $this->assessor->id, 'method' => 'test',
            'minimum_score' => 80, 'criteria' => 'Regista correctamente os dados e identifica as excepções.',
            'programme' => 'Sessão orientada sobre o registo de resultados.', 'scheduled_on' => today()->toDateString(),
            'due_on' => today()->addWeek()->toDateString(),
        ];
    }

    /** @return array<string,mixed> */
    private function need(): array
    {
        return [
            'context_lab_id' => $this->lab->id, 'user_ids' => [$this->trainee->id], 'capability' => 'insert_results',
            'need' => 'Falta uma segunda pessoa para o registo.', 'priority' => 'normal', 'department_id' => $this->department->id,
            'due_on' => today()->addWeek()->toDateString(),
        ];
    }

    /** @param array<string,mixed> $values */
    private function startPlan(array $values = []): void
    {
        $response = $this->as($this->operator)->postJson(route('competence-plans.store'), $values + $this->need());
        $response->assertRedirect();
        $this->plan = CompetencePlan::query()->where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
        $response->assertRedirectToRoute('competence-plans.show', $this->plan);
    }

    /** @param array<string,mixed> $values */
    private function act(string $operation, array $values = [], ?User $actor = null): TestResponse
    {
        $this->plan->refresh();

        return $this->as($actor ?? $this->operator)->postJson(route('competence-plans.work', $this->plan), $values + [
            'operation' => $operation, 'context_lab_id' => $this->lab->id, 'revision' => $this->plan->revision(),
        ]);
    }

    /** @return array<string,mixed> */
    private function training(): array
    {
        return ['trained_on' => today()->toDateString(), 'training_reference' => 'CERT-2026-001', 'evidence' => 'Registos concluídos sob supervisão.'];
    }

    /** @return array<string,mixed> */
    private function assessment(): array
    {
        return ['assessed_on' => today()->toDateString(), 'evidence' => 'Conferidos todos os campos.', 'outcome' => 'passed', 'score' => 85];
    }

    /** @return array<string,mixed> */
    private function decision(): array
    {
        return ['reason' => 'Critérios cumpridos com evidência suficiente.', 'authorized_until' => today()->addYear()->toDateString()];
    }

    private function pass(): void
    {
        $this->act('plan', $this->schedule())->assertRedirect();
        $this->act('complete', $this->training(), $this->trainer)->assertRedirect();
        $this->act('assess', $this->assessment(), $this->assessor)->assertRedirect();
    }

    private function allowed(): bool
    {
        return app(PersonnelQualificationGate::class)->allows($this->trainee, 'insert_results', $this->department->id, $this->lab->id);
    }

    /** @return array<string,mixed> */
    private function details(User $user): array
    {
        return $this->as($user)->get($this->plan->url())->assertOk()->viewData('page')['props'];
    }

    public function test_only_an_independent_decision_grants_the_assessed_scope_and_each_person_has_a_private_queue(): void
    {
        $this->startPlan();
        $this->assertFalse($this->allowed());
        $this->act('authorize', $this->decision())->assertJsonValidationErrors('operation');
        $this->act('plan', $this->schedule())->assertRedirect();
        $task = $this->details($this->trainer);
        $this->assertEquals(['complete'], $task['plan']['actions']);
        $this->assertEmpty($task['people']);
        $this->assertEmpty($this->details($this->trainee)['plan']['actions']);
        $this->as($this->trainee)->get(route('competence-matrix.index'))->assertForbidden();
        $this->get(route('competence-plans.mine'))->assertInertia(fn ($page) => $page->has('plans', 1)->has('people', 0));
        $this->as($this->member())->get($this->plan->url())->assertNotFound();
        $this->act('complete', $this->training(), $this->trainee)->assertForbidden();
        $this->act('complete', $this->training())->assertForbidden();
        $this->act('complete', $this->training(), $this->trainer)->assertRedirect();
        $this->assertFalse($this->allowed());
        $this->act('assess', $this->assessment(), $this->trainer)->assertForbidden();
        $this->act('assess', $this->assessment(), $this->assessor)->assertRedirect();
        $this->assertFalse($this->allowed());
        $this->act('authorize', $this->decision(), $this->assessor)->assertForbidden();
        $this->act('authorize', $this->decision())->assertRedirect();
        $this->assertTrue($this->allowed());
        $this->assertFalse($this->trainee->hasActiveQualificationFor('verify_results', $this->department->id, $this->lab->id));
        $this->assertFalse($this->trainee->hasActiveQualificationFor('insert_results', $this->department->id + 1, $this->lab->id));
        $this->assertFalse($this->trainee->hasActiveQualificationFor('insert_results', null, VAPLab::factory()->create()->id));
        $this->assertFalse($this->trainee->can('insert_results'));
        $this->assertDatabaseHas('personnel_qualifications', ['user_id' => $this->trainee->id, 'qualified_by_id' => $this->operator->id, 'training_reference' => 'CERT-2026-001']);
        $this->act('authorize', $this->decision())->assertJsonValidationErrors('operation');
        $this->assertSame(1, $this->trainee->personnelQualifications()->count());
        $this->get(route('competence-matrix.index'))->assertInertia(fn ($page) => $page->where('capabilities.0.able', 1)->where('plans.0.status', 'authorized'));
        $this->assertCount(5, $this->details($this->operator)['plan']['events']);
        $this->assertSame(5, $this->plan->history()->withoutGlobalScopes()->count());
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'personnel_qualifications')->where('properties->plan_id', $this->plan->id)->count());
    }

    public function test_a_failed_assessment_keeps_the_attempt_and_requires_fresh_training(): void
    {
        $this->startPlan(['schedule_now' => true] + $this->schedule());
        $this->assertSame('planned', $this->plan->status);
        $this->act('complete', ['trained_on' => '2026-10-03'] + $this->training(), $this->trainer)->assertJsonValidationErrors('trained_on');
        $this->act('complete', $this->training(), $this->trainer)->assertRedirect();
        $this->act('assess', ['assessed_on' => '2026-10-03'] + $this->assessment(), $this->assessor)->assertJsonValidationErrors('assessed_on');
        $this->act('assess', ['score' => null] + $this->assessment(), $this->assessor)->assertJsonValidationErrors('score');
        $this->act('assess', ['score' => 77] + $this->assessment(), $this->assessor)->assertJsonValidationErrors('score');
        $failed = ['outcome' => 'retrain', 'score' => 68] + $this->assessment();
        $this->act('assess', $failed, $this->assessor)->assertJsonValidationErrors('next_steps');
        $this->act('assess', $failed + ['next_steps' => 'Repetir com supervisão.'], $this->assessor)->assertRedirect();
        $this->assertSame('identified', $this->plan->refresh()->status);
        $this->assertNull($this->plan->trained_on);
        $this->act('authorize', $this->decision())->assertJsonValidationErrors('operation');
        $this->pass();
        $this->assertSame(2, $this->plan->refresh()->cycle);
        $this->assertSame([68, 85], collect($this->plan->events)->where('operation', 'assess')->pluck('score')->all());
        $this->act('return', ['reason' => 'Repetir a verificação de dados.'])->assertRedirect();
        $this->assertFalse($this->allowed());
        $this->act('cancel', ['reason' => 'A função deixou de existir.'])->assertRedirect();
        $this->act('plan', $this->schedule())->assertJsonValidationErrors('operation');
    }

    public function test_authorization_suspension_reinstatement_and_expiry_control_live_access_without_changing_roles(): void
    {
        $this->startPlan();
        $this->pass();
        $this->act('authorize', ['authorized_until' => today()->toDateString()] + $this->decision())->assertJsonValidationErrors('authorized_until');
        $this->act('authorize', $this->decision())->assertRedirect();
        $this->act('suspend', ['reason' => 'Rever acompanhamento.'])->assertRedirect();
        $this->assertFalse($this->allowed());
        $this->act('resume', ['reason' => 'Evidência confirmada.'])->assertRedirect();
        $this->assertTrue($this->allowed());
        $this->travel(365)->days();
        $this->assertTrue($this->allowed());
        $this->travel(1)->days();
        $this->assertFalse($this->allowed());
        $this->act('suspend', ['reason' => 'Confirmar limites de trabalho.'])->assertRedirect();
        $this->act('resume', ['reason' => 'Expirou.'])->assertJsonValidationErrors('reason');
        $this->act('withdraw', ['reason' => 'Mudança definitiva de função.'])->assertRedirect();
        $this->act('resume', ['reason' => 'Nova tentativa.'])->assertJsonValidationErrors('operation');
        $this->assertFalse($this->allowed());
    }

    public function test_multiple_trainees_are_independent_and_conflicting_assignments_roll_back_the_whole_group(): void
    {
        $extra = $this->member();
        $this->startPlan();
        $batch = ['user_ids' => [$extra->id, $this->trainee->id]] + $this->need();
        $blocked = $this->postJson(route('competence-plans.store'), $batch)->assertJsonValidationErrors('capability');
        $this->assertStringContainsString($this->trainee->name, $blocked->json('errors.capability.0'));
        $this->assertStringContainsString($this->plan->reference(), $blocked->json('errors.capability.0'));
        $this->assertSame(1, CompetencePlan::query()->where('lab_id', $this->lab->id)->count());
        $this->postJson(route('competence-plans.store'), ['capability' => 'verify_results', 'schedule_now' => true] + $batch + $this->schedule())->assertRedirect();
        $this->assertSame(3, CompetencePlan::query()->where('lab_id', $this->lab->id)->count());
        $this->as($extra)->get(route('competence-plans.mine'))->assertInertia(fn ($page) => $page->has('plans', 1)->where('plans.0.person_id', $extra->id));
        $this->as($this->trainer)->get(route('competence-plans.mine'))->assertInertia(fn ($page) => $page->has('plans', 2));
        $this->as($this->operator)->get(route('qms.index'))->assertInertia(fn ($page) => $page
            ->where('agenda', fn ($rows): bool => collect($rows)->where('tool', 'competence')->count() === 3));
    }

    public function test_a_renewal_keeps_the_current_grant_until_approval_and_staff_edits_cannot_bypass_it(): void
    {
        $this->startPlan();
        $this->pass();
        $this->act('authorize', $this->decision())->assertRedirect();
        $original = $this->plan->refresh();
        $id = $original->qualification_id;
        $update = route('users.update', $this->trainee);
        $this->putJson($update, ['personnel_qualifications' => []])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($this->allowed());
        $this->putJson($update, ['personnel_qualifications' => [['capability' => '*']]])->assertJsonValidationErrors('personnel_qualifications');
        $this->get(route('users.edit', $this->trainee))->assertInertia(fn ($page) => $page->where('record.personnel_qualifications.0.plan_id', $original->id));
        $this->get(route('users.edit', $this->trainee))->assertInertia(fn ($page) => $page->where('training.can_plan', true)->has('training.plans', 0));
        $this->get(route('competence-matrix.index', ['renew' => $id]))->assertInertia(fn ($page) => $page->where('prefill.renewal_of_id', $id));
        $this->postJson(route('competence-plans.store'), $this->need())->assertJsonValidationErrors('capability');
        $this->startPlan(['renewal_of_id' => $id]);
        $this->get(route('users.edit', $this->trainee))->assertInertia(fn ($page) => $page->where('training.plans.0.url', $this->plan->url()));
        $this->pass();
        $this->assertTrue($this->allowed());
        $this->act('authorize', ['authorized_until' => '2028-10-04'] + $this->decision())->assertRedirect();
        $this->assertSame('replaced', $original->refresh()->status);
        $this->assertFalse($original->qualification->is_active);
        $this->assertSame(1, $this->trainee->personnelQualifications()->where('is_active', true)->count());
        $this->assertTrue($this->allowed());
        $this->act('suspend', ['reason' => 'Verificar a entrega.'])->assertRedirect();
        $this->putJson($update, ['personnel_qualifications' => [['capability' => 'insert_results', 'department_id' => $this->department->id]]])->assertJsonValidationErrors('personnel_qualifications');
        $this->assertFalse($this->allowed());
    }

    public function test_stale_cross_laboratory_inactive_self_and_impersonated_writes_do_not_advance_a_plan(): void
    {
        $foreign = VAPLab::factory()->create();
        $outsider = $this->member(['edit_users', 'view_users'], $foreign);
        $this->postJson(route('competence-plans.store'), ['user_ids' => [$outsider->id]] + $this->need())->assertJsonValidationErrors('user_ids');
        $this->postJson(route('competence-plans.store'), ['capability' => '*'] + $this->need())->assertJsonValidationErrors('capability');
        $this->startPlan();
        $old = $this->plan->revision();
        $this->act('plan', ['assessor_id' => $this->trainee->id] + $this->schedule())->assertJsonValidationErrors('assessor_id');
        $this->act('plan', ['trainer_id' => $outsider->id] + $this->schedule())->assertJsonValidationErrors('trainer_id');
        $this->act('plan', ['context_lab_id' => $foreign->id] + $this->schedule())->assertJsonValidationErrors('context_lab_id');
        $this->act('plan', $this->schedule())->assertRedirect();
        $this->act('plan', ['revision' => $old] + $this->schedule())->assertJsonValidationErrors('revision');
        $this->actingAs($outsider)->withSession(['active_lab_id' => $foreign->id])->get($this->plan->url())->assertNotFound();
        $this->act('complete', $this->training(), $this->trainer)->assertRedirect();
        $this->assessor->forceFill(['is_active' => false])->save();
        $this->act('assess', $this->assessment(), $this->assessor)->assertUnauthorized();
        $this->assertSame('assessor', $this->details($this->operator)['plan']['unavailable']);
        $this->get(route('competence-matrix.index'))->assertInertia(fn ($page) => $page->where('plans.0.unavailable', 'assessor')->where('plans.0.mine', true));
        $this->act('reschedule', ['assessor_id' => $this->operator->id, 'due_on' => '2026-10-26', 'reason' => 'Substituição.'])->assertRedirect();
        $this->assertNull($this->details($this->operator)['plan']['unavailable']);
        $this->act('assess', $this->assessment())->assertRedirect();
        foreach (['view_users', 'edit_users'] as $name) {
            $this->trainee->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->act('authorize', $this->decision(), $this->trainee)->assertForbidden();
        $this->withSession(['impersonate' => 1]);
        $this->act('authorize', $this->decision())->assertForbidden();
        $this->assertSame('passed', $this->plan->refresh()->status);
        $this->assertFalse($this->allowed());
    }

    public function test_evidence_is_private_and_an_audit_failure_cannot_leave_a_grant_or_orphaned_file(): void
    {
        $this->startPlan(['schedule_now' => true] + $this->schedule());
        $file = fn () => UploadedFile::fake()->createWithContent('presenças.txt', 'Participou na sessão.');
        $reject = 'complete';
        ISOActivityLog::creating(function (ISOActivityLog $log) use (&$reject): void {
            if ($log->log_name === CompetencePlan::LOG && $log->event === $reject) {
                $log->properties = collect([]);
            }
        });
        $this->act('complete', ['attachment_files' => [$file()]] + $this->training(), $this->trainer)->assertJsonValidationErrors('history');
        $this->assertSame('planned', $this->plan->refresh()->status);
        $this->assertCount(0, $this->plan->getMedia('attachments'));
        $this->assertSame([], Storage::disk('local')->allFiles('quality-evidence'));
        $reject = 'authorize';
        $this->act('complete', ['attachment_files' => [$file()]] + $this->training(), $this->trainer)->assertRedirect();
        $uri = $this->details($this->assessor)['plan']['events'][0]['files'][0]['url'];
        $this->assertSame('Participou na sessão.', $this->get($uri)->assertOk()->streamedContent());
        $this->as($this->member())->get($uri)->assertNotFound();
        $this->act('assess', $this->assessment(), $this->assessor)->assertRedirect();
        $this->act('authorize', $this->decision())->assertJsonValidationErrors('history');
        $this->assertFalse($this->allowed());
        $this->assertSame('passed', $this->plan->refresh()->status);
        $this->assertNull($this->plan->qualification_id);
        $this->assertDatabaseMissing('personnel_qualifications', ['user_id' => $this->trainee->id]);
    }

    public function test_private_reports_search_and_renewal_links_follow_the_plan_and_department(): void
    {
        $this->startPlan();
        $pdf = route('competence-plans.pdf', $this->plan);
        $this->as($this->member())->get($pdf)->assertNotFound();
        $copy = $this->as($this->trainee)->get($pdf)->assertOk();
        $this->assertStringStartsWith('%PDF', $copy->getContent());
        $this->assertStringContainsString('no-store', $copy->headers->get('Cache-Control'));
        $this->pass();
        $this->act('authorize', ['authorized_until' => today()->addDays(18)->toDateString()] + $this->decision())->assertRedirect();
        $this->plan->refresh();
        $this->assertStringStartsWith('%PDF', $this->get($pdf)->assertOk()->getContent());
        $lookup = fn (string $term): string => route('competence-plans.choices', [
            'context_lab_id' => $this->lab->id, 'type' => 'plan', 'term' => $term,
        ]);
        foreach ([$this->trainee->name, $this->department->name, $this->plan->reference(), 'insert_results', 'Registo de resultados'] as $term) {
            $this->getJson($lookup($term))->assertOk()->assertJsonCount(1)
                ->assertJsonPath('0.department', $this->department->name)
                ->assertJsonPath('0.revision', $this->plan->revision())->assertJsonPath('0.id', $this->plan->id);
        }
        $this->getJson($lookup('%_'))->assertOk()->assertJsonCount(0);
        $this->get(route('qms.index'))->assertInertia(fn ($page) => $page->where('expiringQualifications.0.plan_id', $this->plan->id));
        $this->as($this->member(['view_activity_log']))->get(route('qms.index'))->assertOk()->assertInertia(fn ($page) => $page->has('expiringQualifications', 0));
        $viewer = $this->member(['view_users']);
        $this->assertEmpty($this->details($viewer)['plan']['actions']);
        $this->getJson($lookup(''))->assertForbidden();
        $this->act('suspend', ['reason' => 'Sem autorização.'], $viewer)->assertForbidden();
        $second = Department::factory()->create();
        PersonnelQualification::query()->create([
            'lab_id' => $this->lab->id, 'user_id' => $this->trainer->id, 'department_id' => $second->id,
            'capability' => 'insert_results', 'authorized_from' => today()->addDay(), 'is_active' => true,
        ]);
        $matrix = $this->as($viewer)->get(route('competence-matrix.index'))->assertOk()->viewData('page')['props'];
        $rows = collect($matrix['capabilities'])->keyBy('department_id');
        $this->assertCount(2, $rows);
        $this->assertSame(1, $rows[$this->department->id]['able']);
        $this->assertSame(0, $rows[$second->id]['able']);
        $this->assertStringStartsWith('%PDF', $this->get(route('competence-matrix.pdf'))->assertOk()->getContent());
    }

    public function test_assignment_notices_follow_the_latest_schedule_and_stop_after_reassignment_or_loss_of_access(): void
    {
        $this->startPlan(['schedule_now' => true] + $this->schedule());
        $notice = fn (User $user): OperationalNotification => Notification::sent($user, OperationalNotification::class)
            ->first(fn (OperationalNotification $entry): bool => $entry->payload['key'] === 'quality.competence.assigned');
        $invitation = $notice($this->trainer);
        $this->assertTrue($invitation->shouldSend($this->trainer, 'database'));
        $this->assertSame($this->plan->url(), $invitation->payload['action_url']);
        $this->assertTrue($notice($this->trainee)->shouldSend($this->trainee, 'database'));
        Notification::assertNotSentTo($this->assessor, OperationalNotification::class);
        $this->act('plan', ['scheduled_on' => '2026-10-05'] + $this->schedule())->assertRedirect();
        $this->assertFalse($invitation->shouldSend($this->trainer, 'database'));
        $this->act('plan', ['trainer_id' => $this->operator->id] + $this->schedule())->assertRedirect();
        $this->as($this->trainer)->get($this->plan->url())->assertNotFound();
        $this->act('complete', $this->training())->assertRedirect();
        $request = $notice($this->assessor);
        $this->assertTrue($request->shouldSend($this->assessor, 'database'));
        $this->act('reschedule', ['assessor_id' => $this->trainer->id, 'due_on' => '2026-10-09', 'reason' => 'Substituição.'])->assertRedirect();
        $this->assertFalse($request->shouldSend($this->assessor, 'database'));
        $new = Notification::sent($this->trainer, OperationalNotification::class)->last();
        $this->assertTrue($new->shouldSend($this->trainer, 'database'));
        $this->trainer->forceFill(['is_active' => false])->save();
        $this->assertFalse($new->shouldSend($this->trainer, 'database'));
    }

    public function test_the_matrix_retains_a_gap_during_training_or_suspension_and_counts_broader_grants_once(): void
    {
        $this->startPlan();
        $row = fn (): array => collect($this->as($this->operator)->get(route('competence-matrix.index'))
            ->assertOk()->viewData('page')['props']['capabilities'])->firstWhere('department_id', $this->department->id);
        $this->assertSame(0, $row()['able']);
        $this->assertSame(1, $row()['training']);
        $this->assertSame('training', $row()['holders'][$this->trainee->id]['monitoring_status']);
        $this->assertStringStartsWith('%PDF', $this->get(route('competence-matrix.pdf'))->assertOk()->getContent());
        $this->pass();
        $this->act('authorize', $this->decision())->assertRedirect();
        $this->assertSame(1, $row()['able']);
        $this->act('suspend', ['reason' => 'Aguardar verificação adicional.'])->assertRedirect();
        $this->assertSame('suspended', $row()['holders'][$this->trainee->id]['monitoring_status']);
        $this->assertSame(0, $row()['able']);
        $this->assertSame(0, $row()['training']);
        $this->assertStringStartsWith('%PDF', $this->get(route('competence-matrix.pdf'))->assertOk()->getContent());
        foreach ([[$this->trainer, '*'], [$this->trainer, 'insert_results'], [$this->assessor, 'insert_results']] as [$person, $activity]) {
            PersonnelQualification::query()->create([
                'lab_id' => $this->lab->id, 'user_id' => $person->id, 'capability' => $activity,
                'authorized_from' => today(), 'is_active' => true,
            ]);
        }
        $this->assertSame(2, $row()['able']);
        $this->assertSame('active', $row()['holders'][$this->trainer->id]['monitoring_status']);
        $this->assertSame('active', $row()['holders'][$this->assessor->id]['monitoring_status']);
        $this->act('resume', ['reason' => 'Revisão favorável.'])->assertRedirect();
        $this->assertSame(3, $row()['able']);
    }

    public function test_my_authorizations_include_legacy_evidence_and_suspensions_without_disclosing_other_staff_or_lab_notes(): void
    {
        $this->startPlan();
        $this->pass();
        $this->act('authorize', $this->decision())->assertRedirect();
        foreach ([$this->trainee, $this->assessor] as $user) {
            PersonnelQualification::query()->create([
                'lab_id' => $this->lab->id, 'user_id' => $user->id, 'capability' => 'Arquivo',
                'notes' => 'Nota interna da gestão.', 'training_reference' => 'H-'.$user->id,
                'authorized_from' => today(), 'is_active' => true,
            ]);
        }
        $this->as($this->assessor)->get(route('competence-plans.mine'))->assertInertia(fn ($page) => $page->has('authorizations', 1)
            ->where('authorizations.0.user_id', $this->assessor->id)->missing('authorizations.0.notes')->has('people', 0));
        $this->act('suspend', ['reason' => 'Rever âmbito antes da renovação.'])->assertRedirect();
        $this->as($this->trainee)->get(route('competence-plans.mine'))->assertInertia(fn ($page) => $page->has('authorizations', 2)
            ->where('authorizations.0.plan_id', $this->plan->id)->where('authorizations.0.monitoring_status', 'suspended')
            ->where('authorizations.1.training_reference', 'H-'.$this->trainee->id)->missing('authorizations.1.notes')->has('people', 0));
        $this->as($this->operator)->postJson(route('competence-plans.store'), $this->need())->assertJsonValidationErrors('capability');
        $previous = $this->plan->refresh();
        $this->startPlan(['renewal_of_id' => $previous->qualification_id]);
        $renewal = $this->plan;
        $this->plan = $previous;
        $this->act('resume', ['reason' => 'Acompanhamento favorável.'])->assertRedirect();
        $this->assertTrue($this->allowed());
        $this->plan = $renewal;
        $this->act('cancel', ['reason' => 'Renovação adiada.'])->assertRedirect();
        $this->assertTrue($this->allowed());
        $this->assertNull($this->plan->refresh()->renewal_of_id);
        $this->plan = $previous;
        $this->assertNull($this->details($this->operator)['plan']['next']);
        $this->startPlan(['renewal_of_id' => $previous->qualification_id]);
        $this->assertSame($previous->url(), $this->details($this->operator)['plan']['previous']);
    }

    public function test_a_legacy_label_renews_its_original_scope_without_turning_into_an_operational_permission(): void
    {
        $legacy = PersonnelQualification::query()->create([
            'lab_id' => $this->lab->id, 'user_id' => $this->trainee->id, 'department_id' => $this->department->id,
            'capability' => 'Registo de resultados', 'authorized_from' => today()->subYear(), 'is_active' => true,
        ]);
        $this->startPlan(['capability' => $legacy->capability, 'renewal_of_id' => $legacy->id]);
        $this->pass();
        $this->act('authorize', $this->decision())->assertRedirect();
        $this->assertSame('Registo de resultados', $this->plan->refresh()->qualification->capability);
        $this->assertFalse($legacy->refresh()->is_active);
        $this->assertFalse($this->allowed());
    }
}
