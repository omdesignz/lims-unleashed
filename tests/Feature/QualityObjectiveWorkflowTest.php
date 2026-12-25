<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Notifications\OperationalNotification;
use App\Services\ObjectiveRegister;
use App\Services\RiskConnections;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class QualityObjectiveWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private User $owner;

    private QualityObjective $objective;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-12-20 11:00:00'));
        Role::findOrCreate('admin', 'web');
        $this->operator->givePermissionTo(Permission::findOrCreate(QualityObjective::MANAGE, 'web'), Permission::findOrCreate(QualityRisk::MANAGE, 'web'));
        $this->owner = $this->member(['view_occurrences']);
    }

    /** @return array<string,mixed> */
    private function fields(): array
    {
        return [
            'title' => 'Entregas no prazo', 'definition' => 'Entregas no prazo sobre o total do período.', 'source' => 'manual',
            'target' => '95,25', 'baseline' => '83,7', 'direction' => 'at_least', 'unit' => '%', 'frequency' => 'monthly',
            'owner_id' => $this->owner->id, 'starts_on' => '2026-10-12', 'plan' => 'Rever atrasos a cada sexta-feira.',
        ];
    }

    /** @param  array<string,mixed>  $data */
    private function createObjective(array $data = []): QualityObjective
    {
        $this->postJson(route('quality-objectives.store'), [
            'context_lab_id' => $this->lab->id, ...$this->fields(), ...$data,
        ])->assertRedirect();

        return $this->objective = QualityObjective::query()->where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function page(): array
    {
        return data_get($this->get($this->objective->url())->assertOk()->viewData('page'), 'props');
    }

    /** @return array<string,mixed> */
    private function row(): array
    {
        return app(ObjectiveRegister::class)->one(auth()->user(), $this->objective->fresh());
    }

    /** @param  array<string,mixed>  $extra */
    private function reading(string $start, mixed $value, array $extra = []): TestResponse
    {
        return $this->postJson(route('quality-objectives.measure', $this->objective), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->objective->fresh()->revision(),
            'period_start' => $start, 'value' => $value, ...$extra,
        ]);
    }

    /** @param  array<string,mixed>  $extra */
    private function follow(string $operation, array $extra = []): TestResponse
    {
        $row = $this->row();

        return $this->postJson(route('quality-objectives.follow-up', $this->objective), [
            'context_lab_id' => $this->lab->id, 'revision' => $row['revision'], 'operation' => $operation,
            'period_start' => $row['track'][0]['start'], 'period_revision' => $row['track'][0]['period_revision'],
            'note' => 'Resultados conferidos com a equipa.', ...$extra,
        ]);
    }

    /** @return array<string,mixed> */
    private function plan(): array
    {
        return [
            'analysis' => 'Atrasos na revisão dos relatórios.', 'action_plan' => 'Distribuir a revisão diária por dois turnos.',
            'criterion' => 'Pelo menos 95,25 % das entregas dentro do prazo.', 'owner_id' => $this->owner->id,
            'reviewer_id' => $this->operator->id, 'due_on' => '2026-12-22', 'verify_on' => '2026-12-30',
        ];
    }

    private function executed(): void
    {
        $this->follow('plan', $this->plan())->assertRedirect();
        $this->actingAs($this->owner);
        $this->follow('implement')->assertRedirect();
        $this->actingAs($this->operator);
    }

    /** @param  array<string,mixed>  $extra */
    private function finish(array $extra = []): TestResponse
    {
        return $this->postJson(route('quality-objectives.close', $this->objective), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->objective->fresh()->revision(),
            'progress_revision' => $this->row()['progress_revision'], 'conclusion' => 'A meta foi recuperada.', ...$extra,
        ]);
    }

    public function test_targets_units_progress_and_revisions_protect_the_measurement_basis(): void
    {
        $store = fn (array $data): TestResponse => $this->postJson(route('quality-objectives.store'), [
            'context_lab_id' => $this->lab->id, ...$this->fields(), ...$data,
        ]);
        $store(['target' => '52,12345'])->assertJsonValidationErrors('target');
        $store(['target' => '100,1'])->assertJsonValidationErrors('target');
        $store(['source' => 'complaints', 'target' => '1,5'])->assertJsonValidationErrors('target');
        $store(['baseline' => '-1'])->assertJsonValidationErrors('baseline');
        $store(['owner_id' => $this->member()->id])->assertJsonValidationErrors('owner_id');
        $store(['owner_id' => $this->member(['view_occurrences'], VAPLab::factory()->create())->id])->assertJsonValidationErrors('owner_id');
        $this->createObjective();
        $this->assertSame(83.7, $this->objective->baseline);
        $revision = $this->objective->revision();
        $this->actingAs($this->member(['view_occurrences']));
        $this->reading('2026-10-01', 75)->assertForbidden();
        $this->actingAs($this->owner);
        $this->reading('2026-10-01', '101')->assertJsonValidationErrors('value');
        $this->reading('2026-10-01', 0)->assertRedirect();
        $this->reading('2026-11-01', '97', ['revision' => $revision])->assertJsonValidationErrors('revision');
        $this->reading('2026-10-01', null, ['note' => 'Sem valor'])->assertJsonValidationErrors('value');
        $this->reading('2026-10-01', 95)->assertJsonValidationErrors('reason');
        $this->reading('2026-10-01', '95,2499', ['reason' => 'Recontagem dos registos.'])->assertRedirect();
        $this->assertSame(1, $this->objective->measurements()->count());
        $page = $this->page();
        $this->assertSame(0, $page['objective']['events'][0]['previous']);
        $this->assertSame('Recontagem dos registos.', $page['objective']['events'][0]['reason']);
        $this->assertSame(-0.0001, $page['track'][0]['distance']);
        $this->assertSame('2026-10-12', $page['track'][0]['from']);
        $this->assertSame(1, $page['objective']['missing']);
        $this->actingAs($this->operator);
        foreach (['target' => '96', 'unit' => 'dias', 'baseline' => 80, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-12', 'direction' => 'at_most'] as $field => $value) {
            $this->putJson(route('quality-objectives.update', $this->objective), [
                ...$this->fields(), 'context_lab_id' => $this->lab->id, 'revision' => $this->objective->fresh()->revision(), $field => $value,
            ])->assertJsonValidationErrors($field);
        }
        $this->putJson(route('quality-objectives.update', $this->objective), [
            ...$this->fields(), 'context_lab_id' => $this->lab->id, 'revision' => $this->objective->fresh()->revision(), 'title' => 'Prazo de emissão',
        ])->assertRedirect();
        $this->deleteJson(route('quality-objectives.destroy', $this->objective), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->objective->fresh()->revision(),
        ])->assertJsonValidationErrors('revision');
    }

    public function test_a_better_result_never_hides_an_unresolved_shortfall_and_bad_evidence_reopens_it(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', '79,2', ['note' => 'Atrasos na revisão.'])->assertRedirect();
        $this->reading('2026-11-01', '95,25')->assertRedirect();
        $this->reading('2026-12-01', 98)->assertRedirect();
        $this->assertSame('plan', $this->row()['stage']);
        $this->get(route('quality-objectives.index', ['queue' => 'shortfalls', 'q' => $this->objective->reference()]))->assertInertia(fn (Assert $p) => $p
            ->where('summary.met', 1)->where('summary.pending', 1)->where('objectives.0.focus', '2026-10-01'));
        $this->finish()->assertJsonValidationErrors('conclusion');
        $this->follow('implement')->assertJsonValidationErrors('operation');
        $this->follow('plan', [...$this->plan(), 'reviewer_id' => $this->owner->id])->assertJsonValidationErrors('reviewer_id');
        $this->follow('plan', [...$this->plan(), 'verify_on' => '2026-12-21'])->assertJsonValidationErrors('verify_on');
        $this->follow('plan', $this->plan())->assertRedirect();
        $this->follow('implement')->assertForbidden();
        $this->actingAs($this->member(['view_occurrences']));
        $this->follow('implement')->assertForbidden();
        $this->actingAs($this->owner);
        $this->follow('implement')->assertRedirect();
        $this->follow('verify')->assertForbidden();
        $this->actingAs($this->operator);
        $this->follow('verify')->assertJsonValidationErrors('confirmation_start');
        $this->follow('verify', ['confirmation_start' => '2026-12-01', 'confirmation_revision' => $this->row()['track'][2]['period_revision']])->assertJsonValidationErrors('confirmation_start');
        $this->follow('rework')->assertRedirect();
        $this->assertSame('rework', $this->row()['stage']);
        $this->executed();
        $this->follow('verify', ['confirmation_start' => '2026-11-01', 'confirmation_revision' => $this->row()['track'][1]['period_revision']])->assertJsonValidationErrors('confirmation_start');
        $this->travelTo(Carbon::parse('2027-01-03 08:00:00'));
        $this->reading('2026-12-01', 98, ['note' => 'Confirmado no fecho.'])->assertRedirect();
        $this->follow('verify', ['confirmation_start' => '2026-12-01', 'confirmation_revision' => $this->row()['track'][2]['period_revision']])->assertRedirect();
        $row = $this->row();
        $this->assertSame([1, 0, 'verified'], [$row['missed'], $row['pending'], $row['track'][0]['stage']]);
        $this->reading('2026-12-01', 90, ['reason' => 'Dados em duplicado.'])->assertRedirect();
        $this->assertSame('recheck', $this->row()['track'][0]['stage']);
        $this->assertSame(2, $this->row()['pending']);
        $this->finish()->assertJsonValidationErrors('conclusion');
        $this->reading('2026-12-01', 98, ['reason' => 'Nova contagem validada.'])->assertRedirect();
        $this->assertSame('recheck', $this->row()['track'][0]['stage']);
        $this->follow('verify', ['confirmation_start' => '2026-12-01', 'confirmation_revision' => $row['track'][2]['period_revision']])->assertJsonValidationErrors('confirmation_start');
        $this->follow('verify', ['confirmation_start' => '2026-12-01', 'confirmation_revision' => $this->row()['track'][2]['period_revision']])->assertRedirect();
        $this->finish()->assertRedirect();
        $this->assertSame('closed', $this->row()['stage']);
    }

    public function test_the_calendar_is_clipped_to_active_dates_and_a_closed_snapshot_cannot_silently_change(): void
    {
        $this->createObjective(['source' => 'complaints', 'target' => '1', 'baseline' => 3, 'direction' => 'at_most', 'ends_on' => '2026-11-18']);
        $add = fn (string $day, string $ref): Complaint => Complaint::query()->create([
            'lab_id' => $this->lab->id, 'reference' => $ref, 'title' => 'Espera', 'description' => 'Atraso na entrega',
            'reported_by_name' => 'Cliente', 'severity' => 'low', 'status' => 'open', 'received_at' => $day.' 19:00:00',
        ]);
        $add('2026-10-11', 'R-1');
        $add('2026-10-12', 'R-2');
        $add('2026-11-19', 'R-3');
        $this->assertNull($this->objective->unit);
        $row = $this->row();
        $this->assertSame([1.0, 0.0], array_column($row['track'], 'value'));
        $this->assertSame('2026-11-18', $row['track'][1]['end']);
        $this->assertSame(2, $row['met']);
        $this->reading('2026-11-01', 300, ['note' => 'Nenhuma reclamação.'])->assertRedirect();
        $this->assertNull($this->objective->measurements()->sole()->value);
        $revision = $this->row()['progress_revision'];
        $add('2026-11-18', 'R-4');
        $this->finish(['progress_revision' => $revision])->assertJsonValidationErrors('progress_revision');
        $this->finish()->assertRedirect();
        $this->assertSame('closed', $this->row()['stage']);
        $this->finish()->assertJsonValidationErrors('revision');
        $this->reading('2026-11-01', null, ['note' => 'Tarde.'])->assertJsonValidationErrors('revision');
        $add('2026-10-23', 'R-5');
        $row = $this->row();
        $this->assertSame('reopen', $row['stage']);
        $this->assertEquals(1, $row['track'][0]['value']);
        $this->assertEquals(2, $row['track'][0]['live']['value']);
        $this->assertFalse($row['ready']);
        $this->postJson(route('quality-objectives.reopen', $this->objective), [
            'context_lab_id' => $this->lab->id, 'revision' => $row['revision'], 'reason' => 'Recebido um registo antigo.',
        ])->assertRedirect();
        $this->assertSame('plan', $this->row()['stage']);
        $this->assertSame('A meta foi recuperada.', $this->row()['events'][1]['note']);
        $this->assertSame(-1.0, $this->row()['track'][0]['distance']);
    }

    public function test_future_partial_periods_and_an_old_gap_have_distinct_statuses_and_no_truncation(): void
    {
        $this->createObjective(['starts_on' => '2026-12-29']);
        $this->assertSame('scheduled', $this->row()['stage']);
        $this->reading('2026-12-01', 100)->assertJsonValidationErrors('period_start');
        $this->finish()->assertJsonValidationErrors('conclusion');
        $this->createObjective(['starts_on' => '2022-10-31']);
        $this->reading('2026-12-01', 5)->assertRedirect();
        $this->assertSame(0, $this->row()['pending']);
        $this->assertSame('2022-10-01', $this->row()['focus']);
        $this->follow('plan', $this->plan())->assertJsonValidationErrors('period_start');
        $this->reading('2022-10-01', 55)->assertRedirect();
        $this->reading('2026-11-01', 96)->assertRedirect();
        $this->get(route('quality-objectives.index', ['queue' => 'shortfalls']))->assertInertia(fn (Assert $p) => $p
            ->has('objectives', 1)->where('objectives.0.pending', 1)->where('objectives.0.missing', 48)->has('objectives.0.track', 12));
        $item = collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->firstWhere('tool', 'objectives');
        $this->assertSame($this->objective->url('2022-10-01'), $item['url']);
        $this->assertSame('2022-10-31', $item['due']);
        $this->createObjective(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-03', 'frequency' => 'quarterly']);
        $this->assertTrue($this->row()['track'][0]['closed']);
        $this->assertSame('2026-10-01', $this->row()['focus']);
    }

    public function test_evidence_and_assignments_are_scoped_and_access_is_rechecked_before_notifications(): void
    {
        Storage::fake('local');
        $this->createObjective();
        $this->reading('2026-10-01', 88)->assertRedirect();
        $this->follow('plan', $this->plan())->assertRedirect();
        $notice = Notification::sent($this->owner, OperationalNotification::class)->last();
        $this->assertTrue($notice->shouldSend($this->owner, 'database'));
        $this->actingAs($this->owner);
        $this->follow('implement', ['attachment_files' => [UploadedFile::fake()->createWithContent('plano.txt', 'Trabalho executado')]])->assertRedirect();
        $this->assertFalse($notice->shouldSend($this->owner, 'database'));
        $verify = Notification::sent($this->operator, OperationalNotification::class)->last();
        $this->assertTrue($verify->shouldSend($this->operator, 'database'));
        $file = $this->page()['objective']['events'][0]['files'][0];
        $this->assertSame('plano.txt', $file['name']);
        $this->assertArrayNotHasKey('sha256', $file);
        $this->assertSame('Trabalho executado', $this->get($file['url'])->assertOk()->streamedContent());
        $original = $this->objective->getMedia('attachments')->sole();
        $other = QualityObjective::factory()->create(['lab_id' => $this->lab->id]);
        $this->get(route('quality-objectives.files', [$other, $original->id]))->assertNotFound();
        $this->actingAs($this->member())->get($file['url'])->assertForbidden();
        $this->actingAs($this->operator);
        Storage::disk('local')->put($original->getPathRelativeToRoot(), 'Alteração');
        $this->get($file['url'])->assertConflict();
        $this->follow('verify', ['attachment_files' => [UploadedFile::fake()->create('script.exe', 1, 'application/x-dosexec')]])->assertUnprocessable();
        $this->follow('verify', ['attachment_files' => [UploadedFile::fake()->createWithContent('resultado.txt', 'Conferência independente')]])->assertRedirect();
        $this->assertFalse($verify->shouldSend($this->operator, 'database'));
        $this->assertSame('verified', $this->row()['track'][0]['stage']);
        $this->withSession(['impersonate' => 1]);
        $this->reading('2026-11-01', 88)->assertForbidden();
        $this->follow('plan', $this->plan())->assertForbidden();
    }

    public function test_an_objective_can_create_a_case_and_link_its_action_and_detect_a_reopened_case(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', '78,5')->assertRedirect();
        $this->reading('2026-11-01', '97')->assertRedirect();
        $open = route('vap_non_conformities.create', ['quality_objective' => $this->objective->id, 'period_start' => '2026-10-01']);
        $draft = fn (): array => data_get($this->get($open)->assertOk()->viewData('page'), 'props.prefill');
        $source = fn (): array => Arr::only($draft()['source'], ['kind', 'id', 'period_start', 'revision']);
        $this->assertStringContainsString('78,5 %', $draft()['description']);
        $stale = $source();
        $this->follow('plan', $this->plan())->assertRedirect();
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $stale])->assertJsonValidationErrors('source');
        $this->assertFalse(VAPNonConformity::query()->where('lab_id', $this->lab->id)->exists());
        $case = $this->openCase(['source' => $source()]);
        $this->assertSame($this->objective->id, $this->dossier()['linkedObjectives'][0]['id']);
        $this->assertSame($case->nc_number, $draft()['source']['existing']['number']);
        $this->assertTrue($this->row()['track'][0]['blocked']);
        $this->investigate();
        $action = $this->implement();
        $link = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'corrective_action', $action->id);
        $data = ['source_type' => 'corrective_action', 'source_id' => $action->id, 'source_stamp' => $link['stamp']];
        $this->follow('link', $data)->assertRedirect();
        $this->follow('link', $data)->assertJsonValidationErrors('source_id');
        $this->assertCount(2, $this->dossier()['linkedObjectives']);
        $this->work('withdraw', ['action_id' => $action->id, 'evidence' => 'Tentativa de retirada.'])->assertJsonValidationErrors('action_id');
        $this->assertFalse($action->fresh()->trashed());
        $this->actingAs($this->owner);
        $this->follow('implement')->assertRedirect();
        $this->actingAs($this->operator);
        $this->follow('verify')->assertJsonValidationErrors('source_id');
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->follow('verify')->assertJsonValidationErrors('source_id');
        $this->transition('close')->assertRedirect();
        $this->follow('verify')->assertRedirect();
        $this->finish()->assertRedirect();
        $this->assertSame('2026-11-30', $this->objective->fresh()->ends_on->toDateString());
        $closure = Notification::sent($this->owner, OperationalNotification::class)->last();
        $this->assertTrue($closure->shouldSend($this->owner, 'database'));
        $this->actingAs($this->member([QualityObjective::MANAGE]));
        $this->assertSame('closed', $this->row()['stage']);
        $this->assertSame([['restricted' => true], ['restricted' => true]], $this->page()['track'][0]['sources']);
        $this->actingAs($this->operator);
        $this->transition('reopen')->assertRedirect();
        $this->assertSame('reopen', $this->row()['stage']);
        $this->assertFalse($closure->shouldSend($this->owner, 'database'));
        $this->assertSame('recheck', $this->row()['track'][0]['stage']);
        $this->actingAs($this->member([QualityObjective::MANAGE]));
        $this->assertSame([['restricted' => true], ['restricted' => true]], $this->page()['track'][0]['sources']);
        $this->assertStringNotContainsString($case->nc_number, json_encode($this->page()['objective']['events']));
        $this->get($open)->assertForbidden();
    }

    public function test_both_risks_and_opportunities_can_use_the_objective_without_circular_prerequisites(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', 82)->assertRedirect();
        $source = fn (): array => app(RiskConnections::class)->source($this->operator, $this->lab->id, 'quality_objective', $this->objective->id);
        $url = route('risks.index', ['source_type' => 'quality_objective', 'source_id' => $this->objective->id]);
        $this->get($url)->assertInertia(fn (Assert $p) => $p->where('draft.source.reference', $this->objective->reference())->where('draft.source.ready', false));
        $payload = [
            'kind' => 'opportunity', 'title' => 'Alargar os horários', 'area' => 'management', 'assess_later' => true,
            'source_type' => 'quality_objective', 'source_id' => $this->objective->id,
            'source_stamp' => $source()['stamp'], 'context_lab_id' => $this->lab->id,
        ];
        $this->reading('2026-11-01', 96)->assertRedirect();
        $this->postJson(route('risks.store'), $payload)->assertJsonValidationErrors('source_id');
        $payload['source_stamp'] = $source()['stamp'];
        $this->postJson(route('risks.store'), [...$payload, 'await_resolution' => true])->assertJsonValidationErrors('await_resolution');
        $this->postJson(route('risks.store'), $payload)->assertRedirect();
        $risk = QualityRisk::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame('opportunity', $this->page()['linkedRisks'][0]['kind']);
        $this->get(route('risks.show', $risk))->assertInertia(fn (Assert $p) => $p->where('risk.connections.0.url', $this->objective->url()));
        $other = QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'kind' => 'risk'])->refresh();
        $this->postJson(route('risks.treatment', $other), [
            ...$payload, 'operation' => 'link', 'revision' => $other->revision(),
        ])->assertRedirect();
        $this->assertCount(2, $this->page()['linkedRisks']);
        $this->actingAs($this->member([QualityRisk::MANAGE]))->get($url)->assertNotFound();
        $this->actingAs($this->member([QualityObjective::MANAGE]));
        $this->assertSame([], $this->page()['linkedRisks']);
        $this->assertSame([], $this->page()['reviewDecisions']);
    }

    public function test_a_review_captures_period_results_but_checks_live_action_evidence_before_a_decision_can_be_verified(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', 82)->assertRedirect();
        $this->reading('2026-11-01', 96)->assertRedirect();
        $review = ManagementReview::factory()->create([
            'review_date' => today(), 'lab_id' => $this->lab->id, 'status' => 'in_progress', 'summary' => 'Avaliar os prazos.',
            'conducted_by_id' => $this->operator->id, 'approved_by_id' => $this->operator->id,
        ])->refresh();
        $page = fn (): array => data_get($this->get(route('management-reviews.show', $review))->assertOk()->viewData('page'), 'props');
        $topic = fn (): array => collect($page()['inputs'])->firstWhere('key', 'objectives');
        $before = $topic();
        $this->assertSame([2, 1, 1, 1, true], [$before['measured'], $before['met'], $before['missed'], $before['pending'], $before['alert']]);
        $this->get(route('management-reviews.prepare', ['source_type' => 'quality_objective', 'source_id' => $this->objective->id]))
            ->assertInertia(fn (Assert $p) => $p->where('source.ready', false)->where('source.reference', $this->objective->reference()));
        $this->postJson(route('management-reviews.decisions.record', $review), [
            'operation' => 'propose', 'context_lab_id' => $this->lab->id, 'revision' => $review->revision(),
            'decision' => 'Distribuir a revisão diária.', 'criterion' => 'Confirmar eficácia.', 'owner_id' => $this->operator->id,
            'category' => 'change', 'due_on' => '2026-12-27', 'verify_on' => '2027-01-03',
            'source_type' => 'quality_objective', 'source_id' => $this->objective->id, 'await_resolution' => true,
        ])->assertRedirect();
        $proposals = $this->page()['reviewDecisions'];
        $this->assertCount(1, $proposals);
        $this->assertSame('Por aprovar', $proposals[0]['label']);
        $this->assertFalse($proposals[0]['pending']);
        $this->assertTrue($proposals[0]['blocked']);
        $this->actingAs($this->member([QualityObjective::MANAGE]));
        $this->assertSame([], $this->page()['reviewDecisions']);
        $this->actingAs($this->operator);
        $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $link = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'corrective_action', $action->id);
        $this->follow('link', ['source_type' => 'corrective_action', 'source_id' => $action->id, 'source_stamp' => $link['stamp']])->assertRedirect();
        $this->executed();
        $this->assertNotSame($before['version'], $topic()['version']);
        $this->postJson(route('management-reviews.minutes', $review), [
            'operation' => 'submit', 'context_lab_id' => $this->lab->id, 'revision' => $review->fresh()->revision(),
            'input_revision' => $page()['briefing']['fingerprint'],
        ])->assertRedirect();
        $item = $review->commitments()->sole();
        $this->assertSame('objectives', $item->input_key);
        $this->assertSame($item->id, $this->page()['reviewDecisions'][0]['id']);
        $decision = fn (string $operation): TestResponse => $this->postJson(route('management-reviews.decisions.record', [$review, $item]), [
            'operation' => $operation, 'note' => 'Conferência das entregas.', 'context_lab_id' => $this->lab->id,
            'revision' => $item->fresh()->revision(), 'source_revision' => $page()['commitments'][0]['source']['revision'],
        ]);
        $decision('implement')->assertRedirect();
        $decision('verify')->assertJsonValidationErrors('source_revision');
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->follow('verify')->assertRedirect();
        $this->assertFalse($topic()['records'][0]['ready']);
        $this->assertTrue($page()['commitments'][0]['source']['ready']);
        $decision('verify')->assertRedirect();
        $this->assertFalse($page()['commitments'][0]['outdated']);
        $this->transition('close')->assertRedirect();
        $this->finish()->assertRedirect();
        $this->assertFalse($page()['commitments'][0]['outdated']);
        $this->transition('reopen')->assertRedirect();
        $this->assertTrue($page()['commitments'][0]['outdated']);
        $this->assertTrue($this->page()['reviewDecisions'][0]['outdated']);
        $this->assertTrue($this->row()['track'][0]['blocked']);
        $this->get(route('management-reviews.index', ['queue' => 'blocked']))->assertInertia(fn (Assert $p) => $p->where('followUp.total', 1));
    }

    public function test_links_must_be_current_local_and_justified_when_removed(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', 72)->assertRedirect();
        $this->openCase();
        $source = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'non_conformity', $this->record->id);
        $link = ['source_type' => 'non_conformity', 'source_id' => $source['id'], 'source_stamp' => $source['stamp']];
        $this->follow('link', [...$link, 'source_id' => $source['id'] + 100000])->assertJsonValidationErrors('source_id');
        $this->follow('link', [...$link, 'source_stamp' => str_repeat('a', 64)])->assertJsonValidationErrors('source_id');
        $this->follow('link', [...$link, 'context_lab_id' => VAPLab::factory()->create()->id])->assertJsonValidationErrors('context_lab_id');
        $this->follow('link', $link)->assertRedirect();
        $this->deleteJson(route('vap_non_conformities.destroy', $this->record))->assertConflict();
        $this->assertFalse($this->record->fresh()->trashed());
        $old = $this->row()['track'][0]['period_revision'];
        $this->investigate();
        $this->follow('unlink', [...$link, 'period_revision' => $old])->assertJsonValidationErrors('period_revision');
        $this->follow('unlink', [...$link, 'note' => null])->assertJsonValidationErrors('note');
        $this->follow('unlink', $link)->assertRedirect();
        $this->assertSame([], $this->dossier()['linkedObjectives']);
        $this->assertSame('plan', $this->row()['stage']);
    }

    public function test_the_private_report_contains_the_journey_and_rejects_another_laboratory(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', 82)->assertRedirect();
        $this->reading('2026-11-01', 98)->assertRedirect();
        $this->executed();
        $url = route('quality-objectives.report', $this->objective);
        $pdf = $this->get($url)->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->actingAs($this->member([]))->get($url)->assertForbidden();
        $lab = VAPLab::factory()->create();
        $this->actingAs($this->member([QualityObjective::MANAGE], $lab))->withSession(['active_lab_id' => $lab->id])->get($url)->assertNotFound();
    }

    public function test_deadline_indicators_use_due_dates_and_exclude_withdrawn_drafts_foreign_and_future_items(): void
    {
        $case = $this->openCase();
        $due = ['lab_id' => $this->lab->id, 'due_on' => '2026-10-25'];
        foreach (['2026-10-25 23:59:59', '2026-10-26 00:01:00', null] as $at) {
            $case->actions()->create(['lab_id' => $this->lab->id, 'due_at' => $due['due_on'].' 23:59:59', 'corrective_action' => 'Rever a lista.'])
                ->forceFill(['implemented_at' => $at])->save();
            QualityRiskMeasure::factory()->create([...$due, 'completed_at' => $at]);
            ManagementReviewDecision::factory()->active()->create([...$due, 'activated_at' => '2026-10-14', 'implemented_at' => $at]);
        }
        $case->actions()->create(['lab_id' => $this->lab->id, 'due_at' => $due['due_on'], 'corrective_action' => 'Retirada.'])->delete();
        QualityRiskMeasure::factory()->create(['due_on' => $due['due_on']]);
        QualityRiskMeasure::factory()->create([...$due, 'due_on' => '2026-12-21']);
        ManagementReviewDecision::factory()->create($due);
        ManagementReviewDecision::factory()->active()->create([...$due, 'status' => 'withdrawn']);
        foreach (['corrective_actions_on_time', 'risk_measures_on_time', 'review_decisions_on_time'] as $indicator) {
            $this->createObjective(['source' => $indicator, 'target' => '33,3334']);
            $row = $this->row();
            $this->assertSame([33.3333, null, null], array_column($row['track'], 'value'), $indicator);
            $this->assertSame('1 de 3', $row['track'][0]['detail']);
            $response = $this->getJson(route('quality-objectives.deadlines', [$this->objective, '2026-10-01']))->assertOk()
                ->assertJsonCount(3, 'rows')->assertJsonPath('more', false)->assertJsonPath('page', 1);
            $this->assertSame([false, false, true], array_column($response->json('rows'), 'on_time'));
            $this->assertSame([null, '2026-10-26', '2026-10-25'], array_map(fn (array $item): ?string => $item['completed'] ? substr($item['completed'], 0, 10) : null, $response->json('rows')));
            $this->assertFalse(in_array(null, array_column($response->json('rows'), 'url'), true));
            $this->assertSame('plan', $row['stage']);
            $this->assertSame(1, $row['missed']);
            $this->assertSame(0, $row['missing']);
        }
    }

    public function test_justified_gaps_are_never_zero_results_and_require_explicit_acknowledgment(): void
    {
        $this->createObjective(['ends_on' => '2026-10-31']);
        $this->actingAs($this->owner);
        $this->follow('document_gap')->assertForbidden();
        $this->actingAs($this->operator);
        $this->follow('document_gap', ['note' => null])->assertJsonValidationErrors('note');
        $this->follow('document_gap', ['note' => 'Os dados de Outubro não estão disponíveis.'])->assertRedirect();
        $row = $this->row();
        $this->assertSame('absent', $row['track'][0]['stage']);
        $this->assertSame('Os dados de Outubro não estão disponíveis.', $row['track'][0]['absence_reason']);
        $this->assertNull($row['track'][0]['value']);
        $this->assertSame(1, $row['absent']);
        $this->assertSame(0, $row['measured'] + $row['met'] + $row['missed'] + $row['missing']);
        $this->assertFalse($row['ready']);
        $this->follow('document_gap')->assertJsonValidationErrors('period_start');
        $this->finish()->assertJsonValidationErrors('acknowledge_absence');
        $this->finish(['acknowledge_absence' => true, 'conclusion' => 'Sem avaliação por falta de dados.'])->assertRedirect();
        $this->assertFalse($this->row()['ready']);
        $this->postJson(route('quality-objectives.reopen', $this->objective), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->row()['revision'], 'reason' => 'Dados recuperados.',
        ])->assertRedirect();
        $this->reading('2026-10-01', 0)->assertRedirect();
        $row = $this->row();
        $this->assertSame(0, $row['absent']);
        $this->assertNull($row['track'][0]['absence_reason']);
        $this->assertSame(1, $row['missed']);
        $this->follow('document_gap')->assertJsonValidationErrors('period_start');
    }

    public function test_cycle_link_requires_one_current_closed_predecessor_and_keeps_dates_separate(): void
    {
        $prior = $this->createObjective(['ends_on' => '2026-10-31']);
        $this->reading('2026-10-01', 98)->assertRedirect();
        $new = fn (array $values): TestResponse => $this->postJson(route('quality-objectives.store'), [
            'context_lab_id' => $this->lab->id, ...$this->fields(), 'previous_id' => $prior->id,
            'starts_on' => '2026-11-01', 'baseline' => 98, ...$values,
        ]);
        $stale = ['previous_revision' => $this->row()['progress_revision']];
        $new($stale)->assertJsonValidationErrors('previous_id');
        $this->finish()->assertRedirect();
        $new($stale)->assertJsonValidationErrors('previous_id');
        $valid = ['previous_revision' => $this->row()['progress_revision']];
        $new([...$valid, 'starts_on' => '2026-10-31'])->assertJsonValidationErrors('starts_on');
        $new($valid)->assertRedirect();
        $next = QualityObjective::query()->where('previous_id', $prior->id)->sole();
        $this->assertSame($next->url(), $this->row()['next_cycle']['url']);
        $new($valid)->assertJsonValidationErrors('previous_id');
        $this->objective = $next;
        $this->assertSame($prior->url(), $this->row()['previous_cycle']['url']);
        $this->assertSame(98.0, $next->baseline);
        $this->assertSame(0, $this->row()['measured']);
        $this->putJson(route('quality-objectives.update', $next), [
            'context_lab_id' => $this->lab->id, 'revision' => $next->revision(), ...$this->fields(),
        ])->assertJsonValidationErrors('starts_on');
    }

    public function test_a_lost_review_assignment_can_be_replaced_without_losing_execution_or_exposing_case_details(): void
    {
        $restricted = $this->member([QualityObjective::MANAGE]);
        $relief = $this->member([QualityObjective::MANAGE, 'view_occurrences']);
        $this->createObjective(['ends_on' => '2026-10-22']);
        $this->actingAs($this->owner);
        $this->reading('2026-10-01', 88)->assertRedirect();
        $notice = Notification::sent($this->operator, OperationalNotification::class)->last();
        $this->assertTrue($notice->shouldSend($this->operator, 'database'));
        $this->actingAs($this->operator);
        $case = $this->openCase();
        $link = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'non_conformity', $case->id);
        $this->follow('link', ['source_type' => 'non_conformity', 'source_id' => $case->id, 'source_stamp' => $link['stamp']])->assertRedirect();
        $this->follow('plan', [...$this->plan(), 'reviewer_id' => $restricted->id])->assertJsonValidationErrors('reviewer_id');
        $this->follow('plan', [...$this->plan(), 'reviewer_id' => $relief->id])->assertRedirect();
        $this->assertFalse($notice->shouldSend($this->operator, 'database'));
        $this->actingAs($this->owner);
        $this->follow('implement', ['note' => 'As duas equipas já estão em funções.'])->assertRedirect();
        $invitation = Notification::sent($relief, OperationalNotification::class)->last();
        $this->assertTrue($invitation->shouldSend($relief, 'database'));
        $relief->revokePermissionTo('view_occurrences');
        $this->assertFalse($invitation->shouldSend($relief, 'database'));
        $this->actingAs($relief);
        $this->assertTrue($this->row()['track'][0]['unavailable']);
        $this->assertStringNotContainsString($case->nc_number, json_encode($this->page()['track']));
        $this->follow('verify')->assertForbidden();
        $this->actingAs($this->operator);
        $reassign = ['verify_on' => '2026-12-29', 'reviewer_id' => $this->operator->id, 'note' => 'Alteração da equipa de verificação.'];
        $this->follow('reassign', [...$reassign, 'reviewer_id' => $this->owner->id])->assertJsonValidationErrors('reviewer_id');
        $this->follow('reassign', [...$reassign, 'reviewer_id' => $restricted->id])->assertJsonValidationErrors('reviewer_id');
        $this->follow('reassign', $reassign)->assertRedirect();
        $this->assertTrue(Notification::sent($this->operator, OperationalNotification::class)->last()->shouldSend($this->operator, 'database'));
        $period = $this->row()['track'][0];
        $this->assertSame('verify', $period['stage']);
        $this->assertSame('2026-12-29', $period['deadline']);
        $this->assertTrue($period['can_verify']);
        $this->assertSame('As duas equipas já estão em funções.', $period['follow_up']['implementation']);
        $this->assertSame($this->owner->id, $period['follow_up']['implemented_by_id']);
        $this->follow('verify')->assertJsonValidationErrors('source_id');
    }

    public function test_deadline_details_are_paged_scoped_and_clipped_to_the_objective_and_its_source_permissions(): void
    {
        $case = $this->openCase();
        $case->update(['due_date' => '2026-10-19 18:00', 'resolved_at' => '2026-10-20 07:00']);
        $this->createObjective(['source' => 'non_conformities_on_time', 'ends_on' => '2026-10-26']);
        $url = fn (string $start = '2026-10-01'): string => route('quality-objectives.deadlines', [$this->objective, $start]);
        $this->getJson($url())->assertOk()->assertJsonPath('rows.0.reference', $case->nc_number)->assertJsonPath('rows.0.on_time', false);
        $this->getJson($url('2026-11-01'))->assertNotFound();
        $risk = QualityRisk::factory()->create(['lab_id' => $this->lab->id]);
        QualityRiskMeasure::factory()->forRisk($risk)->count(9)->create(['due_on' => '2026-10-19']);
        QualityRiskMeasure::factory()->forRisk($risk)->create(['due_on' => '2026-10-27']);
        QualityRiskMeasure::factory()->forRisk($risk)->create(['due_on' => '2026-10-11']);
        $this->createObjective(['source' => 'risk_measures_on_time', 'ends_on' => '2026-10-26']);
        $this->assertSame('0 de 9', $this->row()['track'][0]['detail']);
        $this->getJson($url())->assertOk()->assertJsonCount(8, 'rows')->assertJsonPath('more', true)
            ->assertJsonPath('rows.0.url', route('risks.show', $risk));
        $this->getJson($url().'?page=2')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('more', false);
        $this->actingAs($this->member([QualityObjective::MANAGE]));
        $this->assertFalse($this->page()['objective']['can_view_deadlines']);
        $this->getJson($url())->assertForbidden();
        $this->actingAs($this->member());
        $this->getJson($url())->assertForbidden();
        $this->actingAs($this->operator);
        $foreign = QualityObjective::factory()->create(['source' => 'risk_measures_on_time']);
        $this->getJson(route('quality-objectives.deadlines', [$foreign, '2026-10-01']))->assertNotFound();
        $this->createObjective();
        $this->getJson($url())->assertForbidden();
    }

    public function test_register_entry_uses_oldest_missing_period_even_outside_the_plot_and_respects_assignments(): void
    {
        $this->createObjective(['starts_on' => '2025-01-15', 'title' => 'Satisfação dos clientes']);
        $register = fn (): array => data_get($this->get(route('quality-objectives.index', ['queue' => 'missing', 'q' => 'satisfacao']))->assertOk()->viewData('page'), 'props.objectives.0');
        $this->actingAs($this->member(['view_occurrences']));
        $this->assertNull($register()['next_reading']);
        $this->actingAs($this->owner);
        $row = $register();
        $this->assertSame('2025-01-01', $row['next_reading']['start']);
        $this->assertSame('2025-01-15', $row['next_reading']['from']);
        $this->assertSame($this->objective->definition, $row['next_reading']['definition']);
        $this->assertNotContains('2025-01-01', array_column($row['track'], 'start'));
        $this->from(route('quality-objectives.index'))->reading('2025-01-01', '71,5', [
            'revision' => $row['revision'], 'period_revision' => $row['next_reading']['period_revision'],
        ])->assertRedirect(route('quality-objectives.index'));
        $refreshed = $register();
        $this->assertSame('2025-02-01', $refreshed['next_reading']['start']);
        $this->assertNotSame($row['revision'], $refreshed['revision']);
        $this->assertSame(1, $refreshed['pending']);
        $this->assertSame('2025-01-01', $refreshed['focus']);
        $this->actingAs($this->operator)->withSession(['impersonate' => 1]);
        $this->assertNull($register()['next_reading']);
    }

    public function test_corrective_actions_respect_the_exact_deadline_in_the_register_and_its_breakdown(): void
    {
        $case = $this->openCase();
        foreach (['2026-10-14 08:15:00', '2026-10-14 08:16:00'] as $time) {
            $case->actions()->create(['lab_id' => $this->lab->id, 'due_at' => '2026-10-14 08:15:00', 'corrective_action' => 'Confirmar a divulgação.'])
                ->forceFill(['implemented_at' => $time])->save();
        }
        $this->createObjective(['source' => 'corrective_actions_on_time', 'target' => 80]);
        $this->assertSame(50.0, $this->row()['track'][0]['value']);
        $items = $this->getJson(route('quality-objectives.deadlines', [$this->objective, '2026-10-01']))->assertOk()->json('rows');
        $this->assertSame([false, true], array_column($items, 'on_time'));
        $this->assertTrue($items[0]['timed']);
        $this->assertStringContainsString('08:15', $items[0]['due']);
        $this->assertStringContainsString('08:16', $items[0]['completed']);
    }

    public function test_a_linked_draft_action_cannot_disappear_through_case_editing_or_archival(): void
    {
        $this->createObjective();
        $this->reading('2026-10-01', 76)->assertRedirect();
        $case = $this->openCase(['actions' => [['corrective_action' => 'Rever a distribuição.']]]);
        $action = $case->actions()->sole();
        $source = app(RiskConnections::class)->source($this->operator, $this->lab->id, 'corrective_action', $action->id);
        $link = ['source_type' => 'corrective_action', 'source_id' => $action->id, 'source_stamp' => $source['stamp']];
        $this->follow('link', $link)->assertRedirect();
        $update = fn (): TestResponse => $this->putJson(route('vap_non_conformities.update', $case), [
            ...$this->payload(), 'nc_number' => $case->nc_number, 'workflow_revision' => $case->fresh()->workflow_revision, 'actions' => [],
        ]);
        $update()->assertJsonValidationErrors('actions');
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->assertFalse($action->fresh()->trashed());
        $this->follow('unlink', $link)->assertRedirect();
        $update()->assertRedirect();
        $this->assertTrue($action->fresh()->trashed());
        $this->follow('link', $link)->assertJsonValidationErrors('source_id');
    }

    public function test_a_new_automatic_target_is_editable_until_its_first_result_or_first_period_end(): void
    {
        $base = [...$this->fields(), 'source' => 'risk_measures_on_time', 'starts_on' => '2026-12-01'];
        $this->createObjective($base);
        $this->assertFalse($this->row()['locked']);
        $edit = fn (int $target): TestResponse => $this->putJson(route('quality-objectives.update', $this->objective), [
            ...$base, 'target' => $target, 'context_lab_id' => $this->lab->id, 'revision' => $this->objective->fresh()->revision(),
        ]);
        $edit(98)->assertRedirect();
        QualityRiskMeasure::factory()->create(['lab_id' => $this->lab->id, 'due_on' => '2026-12-09']);
        $this->assertTrue($this->row()['locked']);
        $this->assertSame(0.0, $this->row()['track'][0]['value']);
        $edit(75)->assertJsonValidationErrors('target');
        $this->createObjective(['starts_on' => '2026-11-18', 'source' => 'review_decisions_on_time']);
        $this->assertTrue($this->row()['locked']);
        $this->assertSame(0, $this->row()['measured']);
    }
}
