<?php

namespace Tests\Feature;

use App\Models\AuditCheck;
use App\Models\CompetencePlan;
use App\Models\InternalAudit;
use App\Models\User;
use App\Models\VAPFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesImprovements;
use Tests\TestCase;

final class CompetenceConnectionsTest extends TestCase
{
    use ExercisesImprovements {
        ExercisesImprovements::setUp as protected setupQuality;
    }

    private CompetencePlan $training;

    private VAPFile $procedure;

    protected function setUp(): void
    {
        $this->setupQuality();
        foreach (['view_users', 'edit_users', 'manage_audits'] as $name) {
            $this->operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        Storage::fake(config('filesystems.default'));
    }

    /** @param array<string,mixed> $values */
    private function beginTraining(array $values = []): void
    {
        $this->asMember(null)->postJson(route('competence-plans.store'), $values + [
            'user_ids' => [$this->owner->id], 'context_lab_id' => $this->lab->id, 'priority' => 'high',
            'capability' => 'verify_results', 'need' => 'Reforçar a revisão dos registos.', 'schedule_now' => true,
            'trainer_id' => $this->operator->id, 'assessor_id' => $this->reviewer->id, 'programme' => 'Registos e prazos.',
            'scheduled_on' => '2026-10-04', 'due_on' => '2026-10-12', 'method' => 'observation', 'criteria' => 'Sem omissões.',
        ])->assertRedirect();
        $this->training = CompetencePlan::query()->where('lab_id', $this->lab->id)->sole();
    }

    /** @param array<string,mixed> $values */
    private function move(string $op, array $values = [], ?User $actor = null): TestResponse
    {
        return $this->asMember($actor)->postJson(route('competence-plans.work', $this->training), $values + [
            'context_lab_id' => $this->lab->id, 'revision' => $this->training->refresh()->revision(),
            'operation' => $op, 'reason' => 'Confirmados todos os critérios.', 'trained_on' => today()->toDateString(),
            'training_reference' => 'F-48', 'evidence' => 'Ficha revista em conjunto.', 'assessed_on' => today()->toDateString(),
            'outcome' => 'passed', 'authorized_until' => today()->addYear()->toDateString(),
        ]);
    }

    /** @return array<string,mixed> */
    private function page(string $url, ?User $actor = null): array
    {
        return $this->asMember($actor)->get($url)->assertOk()->viewData('page')['props'];
    }

    /** @return array<string,mixed> */
    private function origin(string $url): array
    {
        $source = $this->page($url)['prefill']['source'];

        return ['source_type' => $source['type'], 'source_id' => $source['id'], 'source_revision' => $source['revision']];
    }

    private function publish(string $content): string
    {
        $file = UploadedFile::fake()->createWithContent('IT-21.txt', $content);
        if (! isset($this->procedure)) {
            $response = $this->asMember(null)->post(route('files.upload'), ['file' => $file, 'document_number' => 'IT-21'])->assertCreated();
            $this->procedure = VAPFile::query()->findOrFail($response->json('data.id'));
        } else {
            $this->asMember(null)->post(route('files.revise', $this->procedure), ['file' => $file, 'change_reason' => 'Nova edição.'])->assertSuccessful();
        }
        $this->postJson(route('files.approve', $this->procedure), ['change_reason' => 'Aprovado.'])->assertSuccessful();

        return $this->procedure->refresh()->versionInForce()->id;
    }

    public function test_a_procedure_must_be_read_by_the_trainee_and_a_replacement_requires_a_new_decision(): void
    {
        $version = $this->publish('Verificar a data.');
        $new = $this->page(route('file-manager.show', $this->procedure))['competence']['new_url'];
        $this->assertSame($version, $this->page($new)['prefill']['documents'][0]['id']);
        $this->beginTraining(['document_version_ids' => [$version]]);
        $this->assertNull($this->page($this->training->url(), $this->owner)['plan']['documents'][0]['current']);
        $this->move('complete')->assertRedirect();
        $this->move('assess', [], $this->reviewer)->assertJsonValidationErrors('document_version_ids');
        $this->move('distribute', ['version_id' => $version, 'due_on' => '2026-10-10'])->assertRedirect();
        $this->move('distribute', ['version_id' => $version, 'due_on' => '2026-10-10'])->assertJsonValidationErrors('recipient_ids');
        $this->assertTrue($this->page($this->training->url(), $this->owner)['plan']['documents'][0]['can_confirm']);
        $this->assertFalse($this->page($this->training->url())['plan']['documents'][0]['can_confirm']);
        $this->asMember($this->owner)->postJson(route('files.acknowledge', $this->procedure), ['version_id' => $version])->assertOk();
        $this->move('assess', [], $this->reviewer)->assertRedirect();
        $this->move('authorize')->assertRedirect();
        $replacement = $this->publish('Verificar a data e o prazo.');
        $doc = $this->page(route('file-manager.show', $this->procedure))['competence'];
        $this->assertTrue($doc['entries'][0]['changed']);
        $this->assertTrue($this->owner->hasActiveQualificationFor('verify_results', null, $this->lab->id));
        $this->move('review', ['document_version_ids' => [$version]])->assertJsonValidationErrors('document_version_ids');
        $this->move('review', ['document_version_ids' => [$replacement]])->assertJsonValidationErrors('document_version_ids');
        $this->move('distribute', ['version_id' => $replacement, 'due_on' => '2026-10-12'])->assertRedirect();
        $this->asMember($this->owner)->postJson(route('files.acknowledge', $this->procedure), ['version_id' => $replacement])->assertOk();
        $this->move('review', ['document_version_ids' => [$replacement]])->assertRedirect();
        $plan = $this->page($this->training->url())['plan'];
        $this->assertFalse($plan['changed']);
        $this->assertSame('R02', $plan['documents'][0]['revision']);
        $authorization = collect($plan['events'])->firstWhere('operation', 'authorize');
        $this->assertSame('IT-21 · R01', $authorization['editions'][0]['name']);
        $this->assertStringStartsWith('2026-10-04', $authorization['editions'][0]['read_at']);
        $this->assertSame('IT-21 · R02', $plan['events'][0]['editions'][0]['name']);
        $this->assertStringStartsWith('2026-10-04', $plan['events'][0]['editions'][0]['read_at']);
    }

    public function test_a_change_during_assessment_invalidates_the_old_result_and_cannot_reuse_an_old_receipt(): void
    {
        $version = $this->publish('Verificar a data.');
        $this->beginTraining(['document_version_ids' => [$version]]);
        $this->move('distribute', ['version_id' => $version, 'due_on' => '2026-10-10'])->assertRedirect();
        $this->asMember($this->owner)->postJson(route('files.acknowledge', $this->procedure), ['version_id' => $version])->assertOk();
        $this->move('complete')->assertRedirect();
        $this->move('assess', [], $this->reviewer)->assertRedirect();
        $next = $this->publish('Conferir a data e o prazo.');
        $this->move('authorize')->assertJsonValidationErrors('document_version_ids');
        $this->move('documents', ['document_version_ids' => [$next]])->assertRedirect();
        $this->assertSame('identified', $this->training->refresh()->status);
        $this->assertNull($this->training->assessed_on);
        $this->assertSame(1, $this->page($this->training->url())['plan']['unread']);
        $this->assertDatabaseMissing('personnel_qualifications', ['user_id' => $this->owner->id]);
    }

    public function test_one_plan_can_resolve_audit_and_nonconformity_requirements_only_after_authorization(): void
    {
        $this->openCase()->forceFill(['plan_started_at' => null])->save();
        $origin = $this->origin($this->dossier()['competence']['new_url']);
        $this->beginTraining($origin);
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'lead_auditor_id' => $this->operator->id, 'status' => InternalAudit::RUNNING, 'started_at' => now()]);
        $check = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $audit->id, 'verdict' => 'observation', 'evidence' => 'Reforçar a revisão.', 'answered_by_id' => $this->operator->id, 'answered_at' => now()])->refresh();
        $finding = fn () => $this->page($check->findingUrl())['findingTraining'][$check->id];
        $link = $this->origin($finding()['new_url']);
        $this->move('link', ['source_revision' => str_repeat('0', 64)] + $link)->assertJsonValidationErrors('source_id');
        $this->move('link', $link + ['reason' => 'Parecer reservado da auditoria.'])->assertRedirect();
        $this->move('link', $link)->assertJsonValidationErrors('source_id');
        $this->assertTrue($finding()['blocked']);
        $this->assertTrue($this->page($check->findingUrl())['checks'][0]['protected']);
        $this->assertTrue($this->dossier()['competence']['blocked']);
        $this->assertCount(2, $this->page($this->training->url())['plan']['sources']);
        $visible = $this->page($this->training->url(), $this->member(['view_users']))['plan'];
        $this->assertEmpty($visible['sources']);
        $this->assertStringNotContainsString('Parecer reservado', $this->training->refresh()->getRawOriginal('events'));
        $this->assertStringNotContainsString('Parecer reservado', json_encode($visible, JSON_THROW_ON_ERROR));
        $this->assertSame('Parecer reservado da auditoria.', $this->page($this->training->url())['plan']['events'][0]['reason']);
        $this->asMember(null);
        $follow = fn () => $this->asMember(null)->postJson(route('internal-audits.checks.follow-up', [$audit, $check]), [
            'context_lab_id' => $this->lab->id, 'operation' => 'complete', 'revision' => $check->fresh()->revision(), 'note' => 'Pessoa autorizada e evidência revista.',
        ]);
        $this->transition('resolve')->assertRedirect();
        $this->move('complete')->assertRedirect();
        $this->move('assess', [], $this->reviewer)->assertRedirect();
        $follow()->assertJsonValidationErrors('operation');
        $this->transition('verify')->assertJsonValidationErrors('transition');
        $this->move('authorize')->assertRedirect();
        $this->assertFalse($finding()['blocked']);
        $this->assertFalse($this->dossier()['competence']['blocked']);
        $this->transition('verify')->assertRedirect();
        $follow()->assertRedirect();
        $this->assertNull($finding()['new_url']);
        $this->move('link', $link)->assertJsonValidationErrors('source_id');
    }

    public function test_unlinking_needs_source_access_and_preserves_a_reason_on_the_original_case(): void
    {
        $this->openCase();
        $this->beginTraining($this->origin($this->dossier()['competence']['new_url']));
        $id = $this->page($this->training->url())['plan']['sources'][0]['id'];
        $onlyStaff = $this->member(['view_users', 'edit_users']);
        $this->move('unlink', ['link_id' => $id], $onlyStaff)->assertForbidden();
        $this->move('cancel', [], $onlyStaff)->assertForbidden();
        $this->move('unlink', ['link_id' => $id, 'reason' => ' '])->assertJsonValidationErrors('reason');
        $this->move('unlink', ['link_id' => $id, 'reason' => 'Pedido duplicado.'])->assertRedirect();
        $panel = $this->dossier()['competence'];
        $this->assertFalse($panel['blocked']);
        $this->assertSame('Pedido duplicado.', $panel['entries'][0]['withdrawal']);
        $this->assertSame('planned', $this->training->refresh()->status);
    }

    public function test_group_readings_are_explicit_atomic_scoped_and_do_not_reissue_a_sent_or_read_copy(): void
    {
        $revision = $this->publish('Verificar a data e os prazos.');
        $this->beginTraining(['document_version_ids' => [$revision]]);
        $copies = fn (): int => DB::table('v_file_distributions')->where('version_id', $revision)->whereNull('withdrawn_at')->count();
        $this->assertSame(0, $copies());
        $group = fn (array $extra = [], ?User $actor = null): TestResponse => $this->asMember($actor)->postJson(route('competence-plans.store'), $extra + [
            'user_ids' => [$this->reviewer->id, $this->owner->id], 'context_lab_id' => $this->lab->id,
            'capability' => 'insert_results', 'priority' => 'normal', 'need' => 'Confirmar a data do pedido.',
            'due_on' => '2026-10-14', 'document_version_ids' => [$revision], 'issue_readings' => true,
        ]);
        $group(['document_version_ids' => []])->assertJsonValidationErrors('document_version_ids');
        $group(['user_ids' => [$this->operator->id]])->assertJsonValidationErrors('issue_readings');
        $group(['capability' => 'verify_results'])->assertJsonValidationErrors('capability');
        $this->assertSame(0, $copies());
        $this->assertSame(1, CompetencePlan::query()->where('lab_id', $this->lab->id)->count());
        $group()->assertRedirectToRoute('competence-matrix.index', ['view' => 'training']);
        $this->assertSame(2, $copies());
        $plans = CompetencePlan::query()->where('lab_id', $this->lab->id)->where('capability', 'insert_results')->get();
        $this->assertCount(2, $plans);
        foreach ($plans as $plan) {
            $this->assertSame(['identify', 'distribute'], collect($plan->events)->pluck('operation')->all());
            $this->assertSame([$revision], $plan->events[1]['editions']);
            $this->assertSame('2026-10-14', $plan->events[1]['due_on']);
        }
        $this->asMember($this->owner)->postJson(route('files.acknowledge', $this->procedure), ['version_id' => $revision])->assertOk();
        $this->assertFalse($this->page($this->training->url(), $this->owner)['plan']['documents'][0]['can_confirm']);
        $group(['capability' => 'approve_results'])->assertRedirect();
        $this->assertSame(2, $copies());
        $this->assertSame(5, CompetencePlan::query()->where('lab_id', $this->lab->id)->count());
        $this->owner->givePermissionTo(['view_users', 'edit_users']);
        $target = $this->member();
        $group(['user_ids' => [$target->id]], $this->owner)->assertJsonValidationErrors('issue_readings');
        $this->assertSame(2, $copies());
        $this->assertDatabaseMissing('competence_plans', ['user_id' => $target->id]);
    }

    public function test_a_reading_confirmed_after_the_session_cannot_be_used_to_backdate_an_assessment(): void
    {
        $revision = $this->publish('Verificar a data da comunicação.');
        $this->beginTraining(['document_version_ids' => [$revision], 'issue_readings' => true]);
        $this->move('complete')->assertRedirect();
        $this->travel(2)->days();
        $this->asMember($this->owner)->postJson(route('files.acknowledge', $this->procedure), ['version_id' => $revision])->assertOk();
        $this->move('assess', ['assessed_on' => '2026-10-04'], $this->reviewer)->assertJsonValidationErrors('assessed_on');
        $this->assertSame('trained', $this->training->refresh()->status);
        $this->move('assess', [], $this->reviewer)->assertRedirect();
        $plan = $this->page($this->training->url())['plan'];
        $this->assertStringStartsWith('2026-10-06', $plan['events'][0]['editions'][0]['read_at']);
        $this->assertNull($plan['events'][1]['editions'][0]['read_at']);
        $this->assertStringStartsWith('%PDF', $this->asMember(null)->get(route('competence-plans.pdf', $this->training))->assertOk()->getContent());
    }
}
