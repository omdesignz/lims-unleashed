<?php

namespace Tests\Feature;

use App\Models\CollectionProduct;
use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\ISOActivityLog;
use App\Models\LabCode;
use App\Models\Parameter;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyPlan;
use App\Models\ProficiencyTest;
use App\Models\Result;
use App\Models\Role;
use App\Models\Sample;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Services\InternalQualityControlReview;
use App\Services\ProficiencyCoverage;
use App\Services\ProficiencyFollowUp;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

final class ProficiencyWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected setupQuality;
    }

    protected function setUp(): void
    {
        $this->setupQuality();
        foreach (['view', 'add', 'edit', 'delete', 'restore'] as $action) {
            $this->operator->givePermissionTo(Permission::findOrCreate("{$action}_proficiency_tests", 'web'));
        }
        $this->operator->givePermissionTo(Permission::findOrCreate('view_results', 'web'));
        Role::findOrCreate('admin', 'web');
    }

    /** @param array<string, float|null> $scores
     * @param array<string, mixed> $attributes */
    private function round(array $scores, array $attributes = [], string $status = 'completed'): ProficiencyTest
    {
        return ProficiencyTest::factory()->scored($scores, $status)->create(['lab_id' => $this->lab->id, ...$attributes]);
    }

    /** @param array<string, mixed> $values */
    private function follow(ProficiencyTest $round, string $operation, array $values = [], string $key = 'ferro'): TestResponse
    {
        return $this->postJson(route('proficiency_tests.follow_up', $round), $values + [
            'operation' => $operation, 'key' => $key, 'reason' => 'Revisto com o responsável do método.',
            'context_lab_id' => $this->lab->id, 'revision' => $round->fresh()->workRevision(),
        ]);
    }

    /** @param list<int> $lots */
    private function assess(ProficiencyTest $round, array $lots = []): TestResponse
    {
        return $this->follow($round, 'assess', [
            'owner_id' => $this->operator->id, 'due_on' => today()->addWeek()->toDateString(), 'impact' => 'Dois relatórios a rever.', 'lot_ids' => $lots,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function investigate(ProficiencyTest $round, array $values = []): TestResponse
    {
        return $this->follow($round, 'investigate', $values + [
            'cause' => 'Curva de calibração fora de prazo.', 'correction' => 'Curva refeita.', 'corrected_on' => today()->toDateString(),
            'rationale' => 'Caso isolado, sem repetição.',
        ]);
    }

    /** @param array<string, mixed> $context */
    private function advance(ProficiencyTest $round, string $status, array $context = []): TestResponse
    {
        return $this->postJson(route('proficiency_tests.advance', $round), ['status' => $status, 'revision' => $round->fresh()->revision(), ...$context]);
    }

    private function lot(): VAPSampleEntry
    {
        return VAPSampleEntry::factory()->create([
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL', 'name' => 'Lote interno de controlo',
            'client_submitted_info' => ['request_origin' => 'internal', 'qc_release' => ['decision' => 'released']],
        ]);
    }

    /** @return array<string, mixed> */
    private function gate(VAPSampleEntry $entry): array
    {
        return app(InternalQualityControlReview::class)->inspect($entry->fresh(), $this->operator->fresh())['gate'];
    }

    /** @return array<string, mixed> */
    private function page(ProficiencyTest $round): array
    {
        return $this->get(route('proficiency_tests.show', $round))->assertOk()->viewData('page')['props'];
    }

    private function finding(ProficiencyTest $round, string $key = 'ferro'): ProficiencyFinding
    {
        return $round->findings()->where('name_key', $key)->sole();
    }

    /** @param list<float> $values */
    private function chart(string $parameter, array $values, ?VAPLab $lab = null): ControlChart
    {
        $chart = ControlChart::factory()->create([
            'lab_id' => ($lab ?? $this->lab)->id,
            'parameter_id' => Parameter::query()->create(['name' => $parameter, 'code' => 'P-'.fake()->unique()->numerify('#####'), 'active' => true])->id,
        ]);
        foreach ($values as $value) {
            ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'measured_at' => now(), 'value' => $value]);
        }

        return $chart;
    }

    /** @param array<string, mixed> $values */
    private function savePlan(array $values = [], ?ProficiencyPlan $plan = null): TestResponse
    {
        $input = $values + [
            'operation' => 'configure', 'parameter' => 'Ferro', 'matrix' => 'Água', 'method' => 'ISO 11885', 'unit' => 'mg/L', 'interval_months' => 12,
            'rationale' => 'Âmbito acreditado.', 'owner_id' => $this->operator->id, 'context_lab_id' => $this->lab->id,
        ];

        return $plan
            ? $this->putJson(route('proficiency_tests.plan.update', $plan), $input + ['revision' => $plan->fresh()->revision(), 'reason' => 'Revisão anual.'])
            : $this->postJson(route('proficiency_tests.plan.store'), $input);
    }

    /** @return array<string, string> */
    private function states(): array
    {
        return app(ProficiencyCoverage::class)->board($this->lab->id)['entries'] === [] ? []
            : array_column(app(ProficiencyCoverage::class)->board($this->lab->id)['entries'], 'state', 'parameter');
    }

    public function test_the_participation_plan_says_which_parameters_still_need_a_round(): void
    {
        foreach (['Ferro', 'Chumbo', 'Zinco', 'Cobre', 'Níquel', 'Cádmio'] as $name) {
            ProficiencyPlan::factory()->create(['lab_id' => $this->lab->id, 'parameter' => $name]);
        }
        ProficiencyPlan::factory()->paused()->create(['lab_id' => $this->lab->id, 'parameter' => 'Crómio']);
        $this->round(['Chumbo' => 0.4], ['date' => today()->subMonths(20)]);
        $this->round(['Zinco' => 0.4], ['date' => today()->subMonths(2)]);
        $this->round(['Cobre' => 0.4], ['date' => today()->subMonths(11)]);
        $this->round(['Níquel' => null], ['date' => today()->addMonth()], 'planned');
        ProficiencyPlan::where('lab_id', $this->lab->id)->where('parameter', 'Cádmio')->update(['alternative' => 'Comparação com material certificado.']);
        $this->round(['Manganês' => 0.1]);
        // Another laboratory's rounds cover nothing here.
        ProficiencyTest::factory()->scored(['Ferro' => 0.1])->create();

        $this->assertEquals([
            'Ferro' => 'missing', 'Chumbo' => 'overdue', 'Cobre' => 'due_soon', 'Níquel' => 'scheduled', 'Zinco' => 'covered', 'Cádmio' => 'alternative', 'Crómio' => 'paused',
        ], $this->states());

        $this->chart('Alumínio', [10.0]);
        $this->get(route('proficiency_tests.index', ['view' => 'plan']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('plan', 7)->where('plan.0.parameter', 'Ferro')->where('query.view', 'plan')
            ->where('planSuggestions.0.name', 'Manganês')->where('planSuggestions.0.rounds', 1)->where('planSuggestions.1.name', 'Alumínio'));

        $agenda = collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->where('note', 'Programar uma ronda deste parâmetro');
        $this->assertEqualsCanonicalizing(['Ferro · Água', 'Chumbo · Água', 'Cobre · Água'], $agenda->pluck('title')->all());
    }

    public function test_two_methods_of_one_parameter_are_only_covered_by_the_round_that_names_them(): void
    {
        $first = ProficiencyPlan::factory()->create(['lab_id' => $this->lab->id, 'parameter' => 'Ferro', 'method' => 'ICP']);
        $second = ProficiencyPlan::factory()->create(['lab_id' => $this->lab->id, 'parameter' => 'Ferro', 'method' => 'AAS']);
        $round = $this->round(['Ferro' => 0.2]);
        $states = fn (): array => array_column(app(ProficiencyCoverage::class)->board($this->lab->id)['entries'], 'state', 'id');
        $this->assertEquals([$first->id => 'missing', $second->id => 'missing'], $states());

        $round->update(['parameters' => [[...$round->parameters[0], 'plan_id' => $second->id]]]);
        $this->assertEquals([$first->id => 'missing', $second->id => 'covered'], $states());
    }

    public function test_plan_lines_are_versioned_unique_and_belong_to_the_laboratory(): void
    {
        $this->savePlan()->assertRedirect()->assertSessionHas('success');
        $plan = ProficiencyPlan::where('lab_id', $this->lab->id)->sole();
        $this->savePlan(['parameter' => ' FERRO '])->assertJsonValidationErrors('parameter');
        $this->savePlan(['owner_id' => User::factory()->create()->id, 'parameter' => 'Zinco'])->assertJsonValidationErrors('owner_id');
        $this->savePlan(['interval_months' => 0, 'rationale' => '', 'parameter' => 'Zinco'])->assertJsonValidationErrors(['interval_months', 'rationale']);

        $this->savePlan(['interval_months' => 24, 'reason' => ''], $plan)->assertJsonValidationErrors('reason');
        $this->savePlan(['interval_months' => 24, 'revision' => str_repeat('0', 64)], $plan)->assertJsonValidationErrors('revision');
        $this->savePlan([], $plan)->assertJsonValidationErrors('reason');
        $this->savePlan(['interval_months' => 24], $plan)->assertRedirect();
        $this->assertSame(24, $plan->refresh()->interval_months);

        $this->round(['Ferro' => 0.1]);
        $this->savePlan(['parameter' => 'Zinco'], $plan)->assertJsonValidationErrors('parameter');
        $this->savePlan(['operation' => 'pause'], $plan)->assertRedirect();
        $this->savePlan(['operation' => 'pause'], $plan)->assertJsonValidationErrors('operation');
        $this->assertFalse($plan->refresh()->active);
        $this->assertSame(['configure', 'configure', 'pause'], ISOActivityLog::withoutGlobalScopes()->where('subject_type', $plan->getMorphClass())
            ->where('subject_id', $plan->id)->orderBy('id')->pluck('event')->all());

        $foreign = ProficiencyPlan::factory()->create();
        $this->savePlan(['interval_months' => 6], $foreign)->assertNotFound();
        $this->actingAs($this->member(['view_proficiency_tests']));
        $this->savePlan(['parameter' => 'Cobre'])->assertForbidden();
    }

    public function test_a_round_is_programmed_from_the_plan_and_keeps_the_link_through_an_import(): void
    {
        $plan = ProficiencyPlan::factory()->create(['lab_id' => $this->lab->id, 'parameter' => 'Ferro']);
        $payload = [
            'name' => 'Metais 2027', 'scheme_type' => 'proficiency', 'role' => 'participant', 'provider_name' => 'Provedor', 'round_reference' => 'MET-27',
            'status' => 'planned', 'date' => today()->toDateString(), 'owner_id' => $this->operator->id,
            'participants' => [['code' => 'N', 'name' => 'Laboratório', 'own' => true]],
            'parameters' => [['code' => 'FE', 'name' => 'Ferro', 'unit' => 'mg/L', 'plan_id' => $plan->id]],
        ];
        $foreign = ProficiencyPlan::factory()->create();
        $this->postJson(route('proficiency_tests.store'), [...$payload, 'parameters' => [['code' => 'FE', 'plan_id' => $foreign->id]]])->assertJsonValidationErrors('parameters.0.plan_id');
        $this->postJson(route('proficiency_tests.store'), [...$payload, 'owner_id' => User::factory()->create()->id])->assertJsonValidationErrors('owner_id');
        $this->postJson(route('proficiency_tests.store'), $payload)->assertRedirect();
        $round = ProficiencyTest::where('lab_id', $this->lab->id)->sole();
        $this->assertSame($this->operator->id, $round->owner_id);
        $this->assertSame('planned', $round->milestones[0]['status']);
        $this->assertSame(['Ferro' => 'scheduled'], $this->states());

        $this->post(route('proficiency_tests.results.import', $round), [
            'revision' => $round->revision(),
            'file' => UploadedFile::fake()->createWithContent('r.csv', "participant_code,parameter_code,value\nN,FE,5.1"),
        ])->assertSessionHasNoErrors();
        $this->assertSame($plan->id, $round->refresh()->parameters[0]['plan_id']);
    }

    public function test_stages_ask_for_what_they_need_and_keep_what_happened(): void
    {
        Storage::fake('local');
        $round = $this->round(['Ferro' => null], [], 'planned');
        $this->advance($round, 'in_progress', ['on' => today()->addDay()->toDateString()])->assertJsonValidationErrors('on');
        $this->advance($round, 'in_progress', ['on' => today()->subDay()->toDateString(), 'condition' => 'restricted', 'note' => 'Frasco sem gelo.',
            'attachment_files' => [UploadedFile::fake()->createWithContent('recepcao.txt', 'Recebida às 10h.')]])->assertRedirect();
        $this->advance($round, 'in_progress')->assertJsonValidationErrors('status');
        $this->advance($round, 'completed')->assertJsonValidationErrors('participant_results');

        $report = fn (?string $value, array $extra = []): TestResponse => $this->putJson(route('proficiency_tests.results.update', $round), [
            'revision' => $round->fresh()->revision(), ...$extra,
            'participant_results' => [['code' => 'NOSSO', 'name' => 'Laboratório', 'results' => [['parameter_code' => 'Ferro', 'parameter' => 'Ferro', 'value' => $value, 'z_score' => null]]]],
        ]);
        $report('10,2')->assertRedirect();
        $this->advance($round, 'completed', ['on' => today()->toDateString()])->assertRedirect();
        $report('10.20')->assertRedirect();
        $report('10,4')->assertJsonValidationErrors('participant_results');
        $report('')->assertJsonValidationErrors('participant_results');

        $this->advance($round, 'in_progress')->assertJsonValidationErrors('reason');
        $this->advance($round, 'in_progress', ['reason' => 'Erro de transcrição avisado ao provedor.'])->assertRedirect();
        $report('10,4')->assertRedirect();
        $this->advance($round, 'completed')->assertRedirect();
        $report('10,4', ['outcome' => 'satisfactory'])->assertRedirect();
        $this->advance($round, 'closed')->assertRedirect();
        $report('10,4')->assertJsonValidationErrors('status');

        $milestones = $this->page($round)['milestones'];
        $this->assertSame(['closed', 'completed', 'in_progress', 'completed', 'in_progress'], array_column($milestones, 'status'));
        $this->assertSame('Com reservas', last($milestones)['condition']);
        $file = last($milestones)['files'][0];
        $this->get(route('proficiency_tests.evidence', [$round, $file['id']]))->assertOk()->assertStreamedContent('Recebida às 10h.');
        $this->get(route('proficiency_tests.evidence', [$round, $file['id'] + 999]))->assertNotFound();
    }

    public function test_the_form_cannot_step_around_the_stages(): void
    {
        $round = $this->round(['Ferro' => 2.4], [], 'reviewed');
        $save = fn (string $status): TestResponse => $this->putJson(route('proficiency_tests.update', $round), [
            'revision' => $round->fresh()->revision(), 'name' => $round->name, 'scheme_type' => 'proficiency', 'provider_name' => 'Provedor',
            'round_reference' => $round->round_reference, 'date' => $round->date->toDateString(), 'status' => $status, 'corrective_actions' => 'Tratado.',
        ]);
        $save('closed')->assertJsonValidationErrors('findings');
        $save('planned')->assertJsonValidationErrors('status');
        $save('reviewed')->assertRedirect();
        $this->assertSame('reviewed', $round->fresh()->status);
    }

    public function test_a_single_warning_is_treated_in_the_round_and_closes_it_once_confirmed(): void
    {
        $round = $this->round(['Ferro' => 2.4, 'Zinco' => 0.3], [], 'reviewed');
        $row = $this->page($round)['followUp']['rows'][0];
        $this->assertSame(['ferro', 'open', false], [$row['key'], $row['state'], $row['must_escalate']]);
        $this->assertCount(1, $this->page($round)['followUp']['rows']);
        $this->advance($round, 'closed')->assertJsonValidationErrors('findings');
        $this->follow($round, 'verify', ['evidence' => 'chart', 'evidence_id' => 1, 'verification' => 'Sem base.'])->assertJsonValidationErrors('operation');
        $this->follow($round, 'assess', key: 'zinco')->assertStatus(422);

        $this->assess($round)->assertRedirect();
        $this->investigate($round, ['corrected_on' => today()->addDay()->toDateString()])->assertJsonValidationErrors('corrected_on');
        $this->investigate($round)->assertRedirect();
        $this->assertSame('verification', $this->finding($round)->state);

        $chart = $this->chart('Ferro', [10.1, 9.9]);
        $check = fn (array $values): TestResponse => $this->follow($round, 'verify', $values + ['verification' => 'Método de novo sob controlo.']);
        $check(['evidence' => 'chart', 'evidence_id' => $chart->id])->assertJsonValidationErrors('evidence_id');
        ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'measured_at' => now(), 'value' => 10.2]);
        $this->assertTrue($this->page($round)['followUp']['rows'][0]['charts'][0]['since']['clear']);
        $check(['evidence' => 'chart', 'evidence_id' => $this->chart('Zinco', [10, 10, 10])->id])->assertJsonValidationErrors('evidence_id');
        $check(['evidence' => 'chart', 'evidence_id' => $this->chart('Ferro', [10, 10, 10], VAPLab::factory()->create())->id])->assertJsonValidationErrors('evidence_id');
        $check(['evidence' => 'document'])->assertJsonValidationErrors('attachment_files');
        $check(['evidence' => 'chart', 'evidence_id' => $chart->id])->assertRedirect();

        $finding = $this->finding($round);
        $this->assertSame(['verified', $this->operator->id], [$finding->state, $finding->verified_by_id]);
        $this->assertSame(['assess', 'investigate', 'verify'], array_column($finding->events, 'operation'));
        $this->assertSame(3, last($finding->events)['details']['points']);
        $this->advance($round, 'closed')->assertRedirect();
        $this->assertSame('closed', $round->fresh()->status);
        $this->follow($round, 'reopen')->assertJsonValidationErrors('operation');
        $this->advance($round, 'reviewed', ['reason' => 'Nova suspeita.'])->assertRedirect();
        $this->follow($round, 'reopen')->assertRedirect();
        $this->assertSame('investigating', $this->finding($round)->state);
        $this->assertNull($this->finding($round)->verified_at);
        $this->assertSame(4, ISOActivityLog::withoutGlobalScopes()->where('log_name', ProficiencyFinding::LOG)->where('subject_id', $finding->id)->count());
    }

    public function test_a_later_satisfactory_round_or_a_document_confirms_the_correction(): void
    {
        Storage::fake('local');
        $round = $this->round(['Ferro' => 2.4], ['date' => today()->subMonth()]);
        $before = $this->round(['Ferro' => 0.1], ['date' => today()->subMonths(4)]);
        $this->assess($round)->assertRedirect();
        $this->investigate($round, ['corrected_on' => today()->subWeek()->toDateString()])->assertRedirect();
        $after = $this->round(['Ferro' => 0.2], ['date' => today()]);
        $this->assertSame([$after->id], array_column($this->page($round)['followUp']['rows'][0]['laterRounds'], 'id'));
        $verify = fn (array $values): TestResponse => $this->follow($round, 'verify', $values + ['verification' => 'Resultado conforme.']);
        $verify(['evidence' => 'round', 'evidence_id' => $before->id])->assertJsonValidationErrors('evidence_id');
        $verify(['evidence' => 'round', 'evidence_id' => ProficiencyTest::factory()->scored(['Ferro' => 0.1])->create(['date' => today()])->id])->assertJsonValidationErrors('evidence_id');
        $verify(['evidence' => 'round', 'evidence_id' => $after->id])->assertRedirect();
        $this->assertTrue(ProficiencyFollowUp::rows($round->fresh())->every('settled', true));

        $this->follow($round, 'reopen')->assertRedirect();
        $this->investigate($round, ['corrected_on' => today()->subDay()->toDateString()])->assertJsonValidationErrors('corrected_on');
        $this->investigate($round)->assertRedirect();
        $verify(['evidence' => 'document', 'attachment_files' => [UploadedFile::fake()->createWithContent('repeticao.txt', 'z = 0,4')]])->assertRedirect();
        $file = last($this->finding($round)->events)['files'][0];
        $this->get(route('proficiency_tests.follow_up.evidence', [$round, $this->finding($round)->id, $file['id']]))->assertOk()->assertStreamedContent('z = 0,4');
        $this->actingAs($this->member())->get(route('proficiency_tests.follow_up.evidence', [$round, $this->finding($round)->id, $file['id']]))->assertForbidden();
    }

    public function test_a_failure_or_a_second_warning_in_a_row_goes_to_a_non_conformity(): void
    {
        $this->round(['Zinco' => 2.2], ['date' => today()->subMonths(6)]);
        $round = $this->round(['Ferro' => 3.4, 'Zinco' => 2.3]);
        $rows = collect($this->page($round)['followUp']['rows'])->keyBy('key');
        $this->assertTrue($rows['ferro']['must_escalate'] && $rows['zinco']['must_escalate'] && $rows['zinco']['repeated']);
        $this->assess($round)->assertRedirect();
        $this->investigate($round)->assertJsonValidationErrors('operation');

        $source = $this->get(route('vap_non_conformities.create', ['proficiency_test' => $round->id]))->assertOk()->viewData('page')['props']['prefill']['source'];
        $this->assertSame(['proficiency_test', $round->id, $round->fresh()->workRevision()], [$source['kind'], $source['id'], $source['revision']]);
        $link = ['source' => ['kind' => $source['kind'], 'id' => $source['id'], 'revision' => $source['revision']]];
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => [...$link['source'], 'revision' => str_repeat('0', 64)]])->assertJsonValidationErrors('source');
        $this->assertSame(0, VAPNonConformity::where('lab_id', $this->lab->id)->count());
        $case = $this->openCase($link);

        $this->assertSame([$case->id, $case->id], $round->findings()->pluck('non_conformity_id')->all());
        $this->assertSame(['case', 'case'], array_column($this->page($round)['followUp']['rows'], 'state'));
        $this->assertCount(2, $this->dossier()['proficiency']['results']);
        $this->follow($round, 'investigate', ['cause' => 'x'])->assertStatus(422);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => [...$link['source'], 'revision' => $round->fresh()->workRevision()]])->assertJsonValidationErrors('source');
        $this->get(route('vap_non_conformities.create', ['proficiency_test' => $round->id]))->assertInertia(fn (Assert $page) => $page->where('prefill.source.existing.number', $case->nc_number));
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->assertNull($case->fresh()->deleted_at);
    }

    public function test_the_effectiveness_confirmed_in_the_non_conformity_settles_the_round_and_a_reopening_brings_it_back(): void
    {
        $lot = $this->lot();
        $round = $this->round(['Ferro' => 3.4], [], 'reviewed');
        $this->assess($round, [$lot->id])->assertRedirect();
        $this->assertNotNull($lot->fresh()->qc_recheck_required_at);
        $gate = $this->gate($lot);
        $this->assertSame([1, 'Ensaio de proficiência em avaliação'], [$gate['pending_proficiency'], $gate['label']]);
        $this->assertNotContains('released', $gate['allowed_decisions']);
        $this->assertSame($round->round_reference, $gate['proficiency'][0]['reference']);
        $this->get(route('vap_samples.internal_qc', ['stage' => 'deviations']))->assertInertia(fn (Assert $page) => $page->has('samples.data', 1)->where('samples.data.0.pending_proficiency', 1));

        $case = $this->openCase(['source' => ['kind' => 'proficiency_test', 'id' => $round->id, 'revision' => $round->fresh()->workRevision()]]);
        $this->investigateCase();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->advance($round, 'closed')->assertJsonValidationErrors('findings');
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->assertNotNull($case->fresh()->verified_at);

        $this->assertSame('treated', $this->page($round)['followUp']['rows'][0]['state']);
        $this->assertSame(0, $this->gate($lot)['pending_proficiency']);
        $this->advance($round, 'closed')->assertRedirect();

        DB::table('sample_entries')->where('id', $lot->id)->update(['qc_recheck_required_at' => null]);
        if ($case->fresh()->status !== 'closed') {
            $this->transition('close')->assertRedirect();
        }
        $this->transition('reopen')->assertRedirect();
        $this->assertNotNull($lot->fresh()->qc_recheck_required_at);
        $this->assertTrue(ProficiencyFollowUp::isPending($round->fresh()));
        $this->get(route('proficiency_tests.index'))->assertInertia(fn (Assert $page) => $page->where('board.closed.records.0.needs_action', true)->where('summary.attention', 1));
    }

    private function investigateCase(): void
    {
        $this->work('investigate', [
            'containment' => 'Suspensão da emissão.', 'impact_assessment' => 'Dois relatórios a rever.',
            'root_cause' => 'Padrão degradado.', 'preventive_actions' => 'Controlar a validade do padrão.',
        ])->assertRedirect();
    }

    public function test_lots_are_flagged_once_released_with_a_reason_and_kept_from_the_archive(): void
    {
        $lot = $this->lot();
        $round = $this->round(['Ferro' => 2.4]);
        $foreign = VAPSampleEntry::factory()->create(['sample_type' => 'RAW_MATERIAL', 'client_submitted_info' => ['request_origin' => 'internal']]);
        $this->follow($round, 'impact', ['lot_ids' => [$foreign->id]])->assertJsonValidationErrors('lot_ids');
        $this->assertSame(0, $round->findings()->count());
        $this->follow($round, 'impact', ['lot_ids' => [$lot->id]])->assertRedirect();
        $this->follow($round, 'impact', ['lot_ids' => [$lot->id]])->assertJsonValidationErrors('lot_ids');
        $this->deleteJson(route('vap_samples.samples.destroy', $lot))->assertJsonValidationErrors('sample');

        $flagged = $this->page($round)['followUp']['rows'][0]['lots'][0];
        $this->assertSame([$lot->id, 'review_due'], [$flagged['lot_id'], $flagged['decision']]);
        $impact = $flagged['id'];
        $this->follow($round, 'exclude', ['impact_id' => $impact])->assertRedirect();
        $this->assertSame(0, $this->gate($lot)['pending_proficiency']);
        $this->follow($round, 'exclude', ['impact_id' => $impact])->assertJsonValidationErrors('impact_id');

        $this->operator->revokePermissionTo('edit_samples');
        $this->follow($round, 'impact', ['lot_ids' => [$lot->id]])->assertForbidden();
    }

    public function test_a_corrected_score_settles_the_result_but_the_parameter_under_follow_up_stays(): void
    {
        $round = $this->round(['Ferro' => 2.4]);
        $this->assess($round)->assertRedirect();
        $results = fn (array $input): TestResponse => $this->putJson(route('proficiency_tests.results.update', $round), ['revision' => $round->fresh()->revision(), ...$input]);
        $results(['parameters' => [], 'participant_results' => []])->assertStatus(422);
        $cell = $round->participant_results[0];
        $cell['results'][0] = [...$cell['results'][0], 'z_score' => 1.1, 'outcome' => 'satisfactory'];
        $results(['participant_results' => [$cell], 'outcome' => 'satisfactory'])->assertRedirect();
        $row = $this->page($round)['followUp']['rows'][0];
        $this->assertSame(['corrected', 'Resultado corrigido', []], [$row['state'], $row['label'], $row['steps']]);
        $this->advance($round, 'closed')->assertRedirect();
    }

    public function test_a_round_without_results_by_parameter_is_followed_as_a_whole_and_old_closed_rounds_stay_settled(): void
    {
        $round = ProficiencyTest::factory()->create(['lab_id' => $this->lab->id, 'status' => 'reviewed', 'outcome' => 'questionable', 'z_score' => 2.5]);
        $this->assertSame('Resultado global', $this->page($round)['followUp']['rows'][0]['name']);
        $this->follow($round, 'assess', ['owner_id' => $this->operator->id, 'due_on' => today()->toDateString(), 'impact' => 'Sem efeito.'], ProficiencyFinding::ROUND)->assertRedirect();

        $old = ProficiencyTest::factory()->scored(['Ferro' => 3.4], 'closed')->create(['lab_id' => $this->lab->id, 'corrective_actions' => 'Padrão substituído.']);
        $this->assertFalse(ProficiencyFollowUp::isPending($old));
        $this->assertSame(0, $this->page($old)['followUp']['pending']);
        $this->post(route('proficiency_tests.destroy'), ['recordIds' => [$round->id]])->assertSessionHasErrors('recordIds');
        $this->post(route('proficiency_tests.destroy'), ['recordIds' => [$old->id]])->assertSessionHasNoErrors();
        $this->assertNotNull($old->fresh()->deleted_at);
    }

    public function test_an_open_non_conformity_can_take_a_result(): void
    {
        $case = $this->openCase();
        $round = $this->round(['Ferro' => 3.1]);
        $choice = $this->getJson(route('proficiency_tests.choices', ['kind' => 'case', 'q' => $case->nc_number]))->assertOk()->json('0');
        $this->assertSame($case->id, $choice['id']);
        $this->follow($round, 'link', ['non_conformity_id' => $case->id, 'case_revision' => $choice['revision'] + 1])->assertJsonValidationErrors('non_conformity_id');
        $other = VAPLab::factory()->create();
        $foreign = VAPNonConformity::withoutEvents(fn () => VAPNonConformity::query()->forceCreate([...$case->only(['title', 'description', 'severity', 'category', 'reported_by', 'reported_at', 'status']), 'nc_number' => 'NC-X-'.uniqid(), 'lab_id' => $other->id]));
        $this->follow($round, 'link', ['non_conformity_id' => $foreign->id, 'case_revision' => 0])->assertNotFound();
        $this->follow($round, 'link', ['non_conformity_id' => $case->id, 'case_revision' => $choice['revision']])->assertRedirect();
        $this->assertSame($case->id, $this->finding($round)->non_conformity_id);

        $agenda = collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->filter(fn (array $item): bool => str_contains($item['note'], 'Tratar o resultado'));
        $this->assertCount(0, $agenda);
    }

    public function test_the_sample_of_the_round_brings_its_approved_results(): void
    {
        $names = ['Ferro', 'Zinco', 'Cobre', 'Chumbo'];
        $product = CollectionProduct::query()->create();
        $code = LabCode::query()->create(['collection_id' => $product->id, 'cl_month' => now()->format('y/m')]);
        $sample = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $entry = VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'collection_product_id' => $product->id, 'sample_type' => 'INTERLABORATORIAL', 'name' => 'Amostra PT']);
        $result = fn (string $name, array $fields): bool => (new Result)->forceFill(['sample_id' => $sample->id, 'code_id' => $code->id, 'parameter_label' => $name, 'unit_label' => 'mg/L',
            'approved_date' => now(), ...$fields])->saveQuietly();
        $result('Ferro', ['approved_value' => '10,4', 'uncertainty_value' => 0.9, 'uncertainty_coverage_factor' => 3]);
        $result('Zinco', ['approved_value' => '4', 'unit_label' => 'µg/L']);
        $result('Cobre', ['approved_value' => null, 'approved_date' => null]);
        $round = $this->round(array_fill_keys($names, null), [], 'in_progress');
        $attach = fn (?int $id): TestResponse => $this->putJson(route('proficiency_tests.sample', $round), ['sample_entry_id' => $id, 'revision' => $round->fresh()->revision()]);

        $attach($this->lot()->id)->assertJsonValidationErrors('sample_entry_id');
        $attach(VAPSampleEntry::factory()->create(['sample_type' => 'INTERLABORATORIAL'])->id)->assertJsonValidationErrors('sample_entry_id');
        $this->getJson(route('proficiency_tests.choices', ['kind' => 'sample', 'q' => 'PT']))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $entry->id);
        $attach($entry->id)->assertRedirect();
        $offered = collect($this->page($round)['sample']['results'])->keyBy('name');
        $this->assertNull($offered['Ferro']['issue']);
        $this->assertSame(['Por aprovar', 'Sem ensaio nesta amostra'], [$offered['Cobre']['issue'], $offered['Chumbo']['issue']]);
        $this->assertStringContainsString('µg/L', $offered['Zinco']['issue']);

        $this->postJson(route('proficiency_tests.sample.results', $round), ['revision' => $round->fresh()->revision()])->assertRedirect();
        $cells = collect($round->fresh()->ownResults())->keyBy('name');
        $this->assertSame(['10,4', 0.6, 0.4], [$cells['Ferro']['reported'], $cells['Ferro']['uncertainty'], $cells['Ferro']['score']]);
        $this->assertNull($cells['Zinco']['reported']);

        $round->fresh()->forceFill(['status' => 'completed'])->save();
        $this->postJson(route('proficiency_tests.sample.results', $round), ['revision' => $round->fresh()->revision()])->assertJsonValidationErrors('sample_entry_id');
    }

    public function test_the_follow_up_belongs_to_the_laboratory_the_current_version_and_whoever_may_edit(): void
    {
        $foreign = ProficiencyTest::factory()->scored(['Ferro' => 2.4])->create();
        $this->assess($foreign)->assertNotFound();
        $round = $this->round(['Ferro' => 2.4]);
        $this->follow($round, 'assess', ['revision' => str_repeat('0', 64), 'owner_id' => $this->operator->id, 'due_on' => today()->toDateString(), 'impact' => 'Efeito.'])->assertJsonValidationErrors('revision');
        $this->follow($round, 'assess', ['owner_id' => User::factory()->create()->id, 'due_on' => today()->toDateString(), 'impact' => 'Efeito.'])->assertJsonValidationErrors('owner_id');
        $this->assertSame(0, $round->findings()->count());
        $this->withSession(['impersonate' => 1]);
        $this->assess($round)->assertForbidden();
        session()->forget('impersonate');

        $this->assess($round, [$this->lot()->id])->assertRedirect();
        $this->actingAs($this->member(['view_proficiency_tests']));
        $this->assess($round)->assertForbidden();
        $follow = $this->page($round)['followUp'];
        $this->assertSame([false, [], [], null], [$follow['can']['manage'], $follow['team'], $follow['rows'][0]['lots'], $follow['rows'][0]['exposure']['results']]);
        $this->assertArrayNotHasKey('lot_count', $follow['rows'][0]['events'][0]['details']);
    }

    public function test_a_control_chart_shows_the_rounds_of_its_parameter_to_whoever_may_see_them(): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('view_control_charts', 'web'));
        $round = $this->round(['Ferro' => 2.4], status: 'reviewed');
        $this->round(['Zinco' => 0.3], status: 'reviewed');
        $chart = $this->chart('Ferro', [10.0]);
        $this->get(route('control-charts.show', $chart))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proficiency.name', 'Ferro')->where('proficiency.alert', 'questionable')->has('proficiency.rounds', 1)->where('proficiency.rounds.0.id', $round->id));
        $this->get(route('control-charts.show', $this->chart('Cobre', [10.0])))->assertOk()->assertInertia(fn (Assert $page) => $page->where('proficiency', null));

        $this->operator->revokePermissionTo('view_proficiency_tests');
        $this->get(route('control-charts.show', $chart))->assertOk()->assertInertia(fn (Assert $page) => $page->where('proficiency', null));
    }

    public function test_the_list_gives_the_plan_view_what_a_new_round_needs(): void
    {
        ProficiencyPlan::factory()->create(['lab_id' => $this->lab->id, 'parameter' => 'Ferro']);
        ProficiencyPlan::factory()->create();
        $this->get(route('proficiency_tests.index', ['view' => 'plan']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('query.view', 'plan')->where('laboratory', $this->lab->name)->where('contextLabId', $this->lab->id)
            ->has('plan', 1)->where('plan.0.state', 'missing')->where('permissions.plan', true)->where('team', fn ($team): bool => collect($team)->contains('id', $this->operator->id)));
    }
}
