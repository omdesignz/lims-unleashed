<?php

namespace Tests\Feature;

use App\Models\AuditCheck;
use App\Models\Complaint;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\Parameter;
use App\Models\PersonnelQualification;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Support\QualityIndicators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class QualitySystemToolsTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $manager;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-16 10:00:00');
        $this->lab = VAPLab::factory()->create();
        $this->manager = $this->member('manage_audits', 'manage_risks', 'manage_quality_objectives', 'manage_method_validations', 'view_occurrences', 'add_occurrences', 'view_users');
        $this->colleague = $this->member();
        $this->actingAs($this->manager)->withSession(['active_lab_id' => $this->lab->id]);
    }

    public function test_an_audit_goes_from_the_programme_to_its_report(): void
    {
        $this->send('post', 'internal-audits.store', [], [
            'title' => 'Relatórios e amostras', 'kind' => 'internal', 'criteria' => 'ISO/IEC 17025:2017', 'lead_auditor_id' => $this->manager->id, 'auditee_id' => $this->colleague->id,
            'planned_from' => '2026-11-20', 'planned_until' => '2026-11-21', 'clauses' => ['7.8', '4.2'],
        ])->assertSessionHasNoErrors();
        $audit = InternalAudit::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame(['4.2', '4.2', '7.8', '7.8', '7.8'], $audit->checks()->pluck('clause')->all());

        // The first answer starts it; a finding needs what was seen.
        $checks = $audit->checks()->get();
        $answer = fn (AuditCheck $check, string $verdict, ?string $evidence = null): TestResponse => $this->send('put', 'internal-audits.checks.update', [$audit->id, $check->id], [
            'clause' => $check->clause, 'question' => $check->question, 'verdict' => $verdict, 'evidence' => $evidence,
        ], $check);
        $answer($checks[0], 'nonconform')->assertSessionHasErrors('evidence');
        $answer($checks[0], 'nonconform', 'Dois estagiários sem compromisso assinado.')->assertSessionHasNoErrors();
        $audit->refresh();
        $this->assertSame(InternalAudit::RUNNING, $audit->status);
        $this->assertSame($this->manager->id, $checks[0]->fresh()->answered_by_id);

        $close = fn (): TestResponse => $this->send('post', 'internal-audits.close', $audit->id, ['conclusion' => 'O sistema cumpre, com uma falha.'], $audit);
        $this->assertStringContainsString('4 questões', $close()->assertSessionHasErrors('audit')->getSession()->get('errors')->first('audit'));
        foreach ($checks->slice(1) as $check) {
            $answer($check, 'conform')->assertSessionHasNoErrors();
        }
        $this->assertStringContainsString($checks[0]->reference(), $close()->assertSessionHasErrors('audit')->getSession()->get('errors')->first('audit'));

        // The non-conformity opened from the finding is recognised by the reference it quotes.
        $this->get(route('vap_non_conformities.create', ['audit_check' => $checks[0]->id]))->assertInertia(fn (Assert $page) => $page
            ->where('prefill.description', fn (string $text): bool => str_contains($text, $checks[0]->reference())));
        $record = $this->nonConformity("Constatação {$checks[0]->reference()} da auditoria.");
        $this->get(route('internal-audits.show', $audit))->assertInertia(fn (Assert $page) => $page->component('QMS/Audit')->where('checks.0.non_conformity.id', $record->id)->where('audit.answered', 5));

        $close()->assertSessionHasNoErrors();
        $this->assertSame(InternalAudit::CLOSED, $audit->fresh()->status);
        $answer($checks[1]->fresh(), 'observation', 'Tarde de mais')->assertSessionHasErrors('audit');
        $this->assertStringStartsWith('%PDF', $this->get(route('internal-audits.pdf', $audit))->assertOk()->getContent());

        $this->get(route('internal-audits.index'))->assertInertia(fn (Assert $page) => $page->component('QMS/Audits')
            ->where('coverage', fn ($clauses): bool => collect($clauses)->firstWhere('clause', '===', '4.2')['state'] === 'finding'
                && collect($clauses)->firstWhere('clause', '===', '7.8')['state'] === 'audited' && collect($clauses)->firstWhere('clause', '===', '7.1')['state'] === 'missing')
            ->where('counts.findings', 1)->where('findings.0.non_conformity.id', $record->id));
        $record->forceFill(['status' => 'closed'])->save();
        $this->get(route('internal-audits.index', ['year' => 2025]))->assertInertia(fn (Assert $page) => $page->has('audits', 0)->where('counts.findings', 0));
        $this->assertSame(['closed', 'started', 'created'], ISOActivityLog::withoutGlobalScopes()->where('log_name', InternalAudit::LOG)->where('subject_id', $audit->id)->latest('id')->pluck('event')->all());
    }

    public function test_nobody_audits_the_work_they_answer_for(): void
    {
        $plan = fn (array $values): TestResponse => $this->send('post', 'internal-audits.store', [], ['title' => 'A', 'kind' => 'internal', 'planned_from' => '2026-12-01', 'planned_until' => '2026-12-02', 'auditee_id' => $this->colleague->id, ...$values]);
        $plan(['lead_auditor_id' => $this->colleague->id])->assertSessionHasErrors('auditee_id');
        $plan(['lead_auditor_id' => $this->manager->id, 'auditor_ids' => [$this->colleague->id]])->assertSessionHasErrors('auditee_id');
        $plan(['lead_auditor_id' => User::factory()->create()->id])->assertSessionHasErrors('lead_auditor_id');
        $plan(['kind' => 'external'])->assertSessionHasErrors('external_auditor');
        $plan(['planned_until' => '2026-11-30'])->assertSessionHasErrors('planned_until');
        $plan(['lead_auditor_id' => $this->manager->id])->assertSessionHasNoErrors();
    }

    public function test_an_audit_that_began_is_cancelled_and_not_removed(): void
    {
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'planned_from' => '2026-11-01', 'planned_until' => '2026-11-02'])->refresh();
        $this->assertTrue($audit->isLate());
        $this->send('post', 'internal-audits.start', $audit->id, [], $audit)->assertSessionHasErrors('audit');
        $audit->update(['lead_auditor_id' => $this->manager->id]);
        $this->send('post', 'internal-audits.start', $audit->id, [], $audit->refresh())->assertSessionHasNoErrors();
        $this->send('delete', 'internal-audits.destroy', $audit->id, [], $audit->refresh())->assertSessionHasErrors('audit');
        $this->send('post', 'internal-audits.cancel', $audit->id, ['reason' => 'Mudança de instalações'], $audit)->assertSessionHasNoErrors();
        $this->send('post', 'internal-audits.reopen', $audit->id, [], $audit->refresh())->assertSessionHasNoErrors();
        $this->assertSame(InternalAudit::RUNNING, $audit->fresh()->status);

        // A number is never given to another question.
        $checks = array_map(fn () => AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $audit->id]), range(1, 2));
        $this->send('delete', 'internal-audits.checks.destroy', [$audit->id, $checks[1]->id], [], $checks[1]->refresh())->assertSessionHasNoErrors();
        $this->send('post', 'internal-audits.checks.store', $audit->id, ['question' => 'Outra?'])->assertSessionHasNoErrors();
        $this->assertSame([1, 3], $audit->checks()->pluck('position')->all());
        $this->send('post', 'internal-audits.checks.starter', $audit->id, ['clauses' => ['8.8']])->assertSessionHasNoErrors();
        $this->send('post', 'internal-audits.checks.starter', $audit->id, ['clauses' => ['8.8']])->assertSessionHasNoErrors();
        $this->assertSame(4, $audit->checks()->count());
    }

    public function test_a_risk_keeps_every_rating_it_had(): void
    {
        $this->send('post', 'risks.store', [], [
            'kind' => 'risk', 'area' => 'equipment', 'title' => 'ICP-MS sem alternativa', 'likelihood' => 4, 'impact' => 5, 'review_interval_months' => 6, 'owner_id' => $this->manager->id,
            'target_likelihood' => 2, 'target_impact' => 3, 'treatment' => 'mitigate',
        ])->assertSessionHasNoErrors();
        $risk = QualityRisk::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame(['2027-05-16', ['no_plan']], [$risk->next_review_at->toDateString(), $risk->issues()]);

        $this->get(route('risks.index'))->assertInertia(fn (Assert $page) => $page->component('QMS/Risks')->where('risks.0.level', 'critical')->where('risks.0.score', 20)->where('risks.0.before', null));
        $this->send('put', 'risks.update', $risk->id, ['kind' => 'risk', 'area' => 'equipment', 'title' => $risk->title, 'likelihood' => 1, 'impact' => 1, 'plan' => 'Contrato de assistência', 'due_at' => '2026-11-01', 'review_interval_months' => 6, 'owner_id' => null], $risk)->assertSessionHasNoErrors();
        $risk->refresh();
        $this->assertSame([4, 5], [$risk->likelihood, $risk->impact], 'a rating only changes by rating again');
        $this->assertSame(['plan_late', 'no_owner'], $risk->issues());

        $this->send('post', 'risks.rate', $risk->id, ['likelihood' => 2, 'impact' => 5], $risk)->assertSessionHasErrors('note');
        $this->send('post', 'risks.rate', $risk->id, ['likelihood' => 2, 'impact' => 5, 'note' => 'Contrato assinado', 'plan_done' => true], $risk)->assertSessionHasErrors('plan_done');
        $this->send('put', 'risks.update', $risk->id, [
            'kind' => 'risk', 'area' => 'equipment', 'title' => $risk->title, 'owner_id' => $this->manager->id,
            'target_likelihood' => 2, 'target_impact' => 5, 'criterion' => 'Assistência confirmada em 24 horas.', 'verify_on' => '2026-11-18',
        ], $risk)->assertSessionHasNoErrors();
        $this->send('post', 'risks.treatment', $risk->id, ['operation' => 'implement', 'note' => 'Contrato assinado'], $risk->refresh())->assertSessionHasNoErrors();
        $this->send('post', 'risks.rate', $risk->id, ['likelihood' => 2, 'impact' => 5, 'note' => 'Assistência disponível'], $risk->refresh())->assertSessionHasNoErrors();
        $risk->refresh();
        $this->assertSame([20, 10], $risk->ratings()->get()->map(fn ($rating): int => $rating->likelihood * $rating->impact)->all());
        $this->assertNotNull($risk->plan_done_at);

        // Looking at it again and leaving it the same still counts.
        $this->travel(1)->days();
        $this->send('post', 'risks.rate', $risk->id, ['likelihood' => 2, 'impact' => 5, 'note' => 'Sem mudanças', 'close' => true], $risk)->assertSessionHasErrors('close');
        $this->send('post', 'risks.treatment', $risk->id, [
            'operation' => 'verify', 'likelihood' => 2, 'impact' => 5, 'note' => 'Resposta confirmada em 12 horas.', 'close' => true,
        ], $risk)->assertSessionHasNoErrors();
        $this->assertSame([3, 'closed'], [$risk->ratings()->count(), $risk->fresh()->status]);
        $this->send('post', 'risks.rate', $risk->id, ['likelihood' => 1, 'impact' => 1, 'note' => 'x'], $risk->refresh())->assertSessionHasErrors('revision');
        $this->get(route('risks.show', $risk))->assertInertia(fn (Assert $page) => $page->component('QMS/Risk')->has('ratings', 3)->where('risk.before', 10));
        $this->assertStringStartsWith('%PDF', $this->get(route('risks.pdf'))->assertOk()->getContent());
    }

    public function test_an_improvement_found_in_an_audit_becomes_an_opportunity(): void
    {
        $check = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'verdict' => 'opportunity', 'evidence' => 'Registar as leituras no tablet.']);
        $this->get(route('risks.index', ['audit_check' => $check->id]))->assertInertia(fn (Assert $page) => $page->where('draft.kind', 'opportunity')->where('draft.title', 'Registar as leituras no tablet.'));
        $other = AuditCheck::factory()->create();
        $this->get(route('risks.index', ['audit_check' => $other->id]))->assertNotFound();
        $this->send('post', 'risks.store', [], ['kind' => 'opportunity', 'area' => 'data', 'title' => 'x', 'likelihood' => 1, 'impact' => 1, 'audit_check_id' => $other->id])->assertSessionHasErrors('audit_check_id');
        $this->send('post', 'risks.store', [], ['kind' => 'opportunity', 'area' => 'data', 'title' => 'Tablets', 'likelihood' => 3, 'impact' => 3, 'treatment' => 'mitigate'])->assertSessionHasErrors('treatment');
    }

    public function test_an_objective_is_measured_period_by_period(): void
    {
        $this->send('post', 'quality-objectives.store', [], ['title' => 'Satisfação dos clientes', 'source' => 'manual', 'unit' => '%', 'direction' => 'at_least', 'target' => '92,5', 'frequency' => 'quarterly', 'starts_on' => '2026-02-10'])->assertSessionHasNoErrors();
        $objective = QualityObjective::query()->where('lab_id', $this->lab->id)->sole();
        $measure = fn (string $start, ?string $value, ?string $note = null, ?string $reason = null): TestResponse => $this->send('post', 'quality-objectives.measure', $objective->id, ['period_start' => $start, 'value' => $value, 'note' => $note, 'reason' => $reason], $objective->refresh());

        $measure('2026-02-01', '95')->assertSessionHasErrors('period_start');
        $measure('2026-01-01', null)->assertSessionHasErrors('value');
        $measure('2026-01-01', '95,5')->assertSessionHasNoErrors();
        $measure('2026-04-01', '90', 'Atrasos em Maio')->assertSessionHasNoErrors();
        $measure('2026-04-01', '91')->assertSessionHasErrors('reason');
        $measure('2026-04-01', '91', null, 'Recontagem dos inquéritos.')->assertSessionHasNoErrors();

        $this->get(route('quality-objectives.show', $objective))->assertInertia(fn (Assert $page) => $page->component('QMS/Objective')->has('track', 4)
            ->where('track.0.value', 95.5)->where('track.0.met', true)->where('track.1.value', 91)->where('track.1.met', false)
            ->where('track.2.value', null)->where('track.2.closed', true)->where('track.3.closed', false));
        $this->send('put', 'quality-objectives.update', $objective->id, ['title' => 'x', 'source' => 'manual', 'direction' => 'at_least', 'target' => 1, 'frequency' => 'monthly', 'starts_on' => '2026-01-01'], $objective->refresh())->assertSessionHasErrors('frequency');
        $close = fn (): TestResponse => $this->send('post', 'quality-objectives.close', $objective->id, [
            'conclusion' => 'Mantém-se para 2027.',
            'progress_revision' => data_get($this->get(route('quality-objectives.show', $objective))->viewData('page'), 'props.objective.progress_revision'),
        ], $objective->refresh());
        $close()->assertSessionHasErrors('conclusion');
        $measure('2026-04-01', '93', null, 'Recontagem após eliminação dos duplicados.')->assertSessionHasNoErrors();
        $measure('2026-07-01', '95')->assertSessionHasNoErrors();
        $measure('2026-10-01', '98')->assertSessionHasNoErrors();
        $close()->assertSessionHasNoErrors();
        $this->assertSame(['closed', '2026-11-16'], [$objective->fresh()->status, $objective->fresh()->ends_on->toDateString()]);
    }

    public function test_an_objective_may_follow_the_records_of_the_laboratory(): void
    {
        $sample = fn (string $due, ?string $done, array $more = []) => VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'client_submitted_info' => ['report_due_on' => $due], 'analysis_end_date' => $done, 'status' => 'COMPLETADO', ...$more]);
        $sample('2026-10-10', '2026-10-10 18:00:00');
        $sample('2026-10-12', '2026-10-09 09:00:00');
        $sample('2026-10-15', '2026-10-16 08:00:00');
        $sample('2026-10-20', null, ['status' => 'EN_PROGRESO']);
        $sample('2026-10-21', null, ['status' => 'CANCELADO']);
        $sample('2026-10-10', '2026-10-01 18:00:00', ['lab_id' => VAPLab::factory()->create()->id]);
        foreach (['R-1', 'R-2'] as $reference) {
            Complaint::query()->create(['lab_id' => $this->lab->id, 'reference' => $reference, 'title' => 'Atraso', 'description' => 'Atraso', 'reported_by_name' => 'Cliente', 'severity' => 'low', 'status' => 'open', 'received_at' => '2026-10-31 23:30:00']);
        }

        $this->send('post', 'quality-objectives.store', [], ['title' => 'Prazos', 'source' => 'samples_on_time', 'unit' => 'dias', 'direction' => 'at_least', 'target' => 90, 'frequency' => 'monthly', 'starts_on' => '2026-09-01'])->assertSessionHasNoErrors();
        $objective = QualityObjective::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame('%', $objective->unit);
        $this->send('post', 'quality-objectives.measure', $objective->id, ['period_start' => '2026-10-01', 'value' => 100, 'note' => 'Avaria do ICP-MS'], $objective)->assertSessionHasNoErrors();
        QualityObjective::factory()->create(['lab_id' => $this->lab->id, 'title' => 'Reclamações', 'source' => 'complaints', 'direction' => 'at_most', 'target' => 2, 'starts_on' => '2026-10-01']);

        $this->get(route('quality-objectives.index'))->assertInertia(fn (Assert $page) => $page->component('QMS/Objectives')
            ->where('objectives.0.track.0.value', null)->where('objectives.0.track.1.value', 50)->where('objectives.0.track.1.detail', '2 de 4')
            ->where('objectives.0.track.1.note', 'Avaria do ICP-MS')->where('objectives.0.track.1.met', false)
            ->where('objectives.1.track.0.value', 2)->where('objectives.1.track.0.met', true));
    }

    #[DataProvider('indicators')]
    public function test_every_indicator_can_be_read_on_an_empty_laboratory(string $key): void
    {
        $value = app(QualityIndicators::class)->value($key, $this->lab->id, today()->toImmutable()->startOfMonth(), today()->toImmutable()->endOfMonth());
        $this->assertSame($key === 'complaints' ? 0.0 : null, $value['value']);
    }

    /** @return iterable<string, array{string}> */
    public static function indicators(): iterable
    {
        foreach (array_keys(QualityIndicators::CATALOGUE) as $key) {
            yield $key => [$key];
        }
    }

    public function test_a_method_is_approved_only_when_every_characteristic_holds(): void
    {
        $this->send('post', 'method-validations.store', [], [
            'title' => 'Chumbo em água', 'kind' => 'verification', 'method' => 'ISO 17294-2', 'unit' => 'µg/L', 'range_min' => '1,0', 'range_max' => '50',
            'requirements' => 'Confirmar o âmbito para água de consumo.', 'responsible_id' => $this->manager->id, 'plan_due_at' => '2026-12-01',
        ])->assertSessionHasNoErrors();
        $validation = MethodValidation::query()->where('lab_id', $this->lab->id)->sole();
        $transition = fn (string $event, array $values = []): TestResponse => $this->send('post', 'method-validations.'.$event, $validation->id, $values, $validation->refresh());
        $approve = fn (): TestResponse => $transition('approve', ['review_note' => 'Avaliação conferida.', 'confirmed' => true, 'review_due_at' => '2028-11-16']);
        $submit = fn (): TestResponse => $transition('submit', ['conclusion' => 'Serve para água de consumo.']);
        $study = fn (array $values): TestResponse => $this->send('post', 'method-validations.studies.store', $validation->id, ['parent_revision' => $validation->refresh()->revision(), ...$values]);
        $record = fn (MethodValidationStudy $row, array $values): TestResponse => $this->send('put', 'method-validations.studies.record', [$validation->id, $row->id], [
            'parent_revision' => $validation->refresh()->revision(), 'performed_at' => '2026-11-16', 'performed_by_id' => $this->manager->id, ...$values,
        ], $row->refresh());

        $approve()->assertSessionHasErrors('workflow');
        $transition('start')->assertSessionHasErrors('plan');
        $study(['characteristic' => 'repeatability', 'limit_max' => '1,0'])->assertSessionHasNoErrors();
        $study(['characteristic' => 'selectivity', 'criterion' => 'Não se observam interferências.'])->assertSessionHasNoErrors();
        $transition('start')->assertSessionHasNoErrors();
        [$repeatability, $selectivity] = $validation->studies()->get()->all();
        $record($repeatability, ['readings' => [[10.1, 9.9, 10, 10.2, 9.8]]])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Selectividade', $submit()->assertSessionHasErrors('approval')->getSession()->get('errors')->first('approval'));
        $record($selectivity, ['judged' => 'pass', 'notes' => 'Interferências ausentes.'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Repetibilidade', $submit()->assertSessionHasErrors('approval')->getSession()->get('errors')->first('approval'));
        $record($repeatability, ['readings' => [[10.1, 9.9, 10, 10, 10]], 'change_reason' => 'Nova série após investigação.'])->assertSessionHasNoErrors();
        $submit()->assertSessionHasNoErrors();
        $approve()->assertSessionHasNoErrors();

        $this->get(route('method-validations.show', $validation))->assertInertia(fn (Assert $page) => $page->component('QMS/MethodValidation')
            ->where('validation.status', 'approved')->where('studies.0.result.meets', true)->where('suggested', ['trueness', 'detection_limit']));
        $this->assertStringStartsWith('%PDF', $this->get(route('method-validations.pdf', $validation))->assertOk()->getContent());

        $this->send('put', 'method-validations.studies.note', [$validation->id, $repeatability->id], [
            'parent_revision' => $validation->refresh()->revision(), 'notes' => 'Amostra fortificada',
        ], $repeatability->refresh())->assertSessionHasNoErrors();
        $this->assertSame('approved', $validation->fresh()->status);
        $record($repeatability, ['readings' => [[10.1, 9.9, 10, 10.2, 9.7]]])->assertSessionHasErrors('workflow');
        $transition('replan', ['reason' => 'Repetir a avaliação.'])->assertSessionHasNoErrors();
        $this->assertSame(['draft', null], [$validation->fresh()->status, $validation->fresh()->approved_by_id]);
        $transition('start')->assertSessionHasNoErrors();
        $record($repeatability, ['readings' => [[10.1, 9.9, 10, 10.2, 9.7]], 'change_reason' => 'Nova avaliação.'])->assertSessionHasNoErrors();
        $this->assertNull($validation->fresh()->approved_by_id);
    }

    public function test_the_competence_matrix_shows_where_one_person_stands_alone(): void
    {
        $authorise = fn (User $user, string $capability, ?string $until) => PersonnelQualification::query()->create(['lab_id' => $this->lab->id, 'user_id' => $user->id, 'capability' => $capability, 'authorized_from' => '2025-01-01', 'authorized_until' => $until, 'is_active' => true]);
        $authorise($this->manager, 'Operar o ICP-MS', '2027-12-31');
        $authorise($this->colleague, 'operar o ICP-MS ', '2026-01-31');
        $authorise(User::factory()->create(), 'De outro laboratório', null);

        $this->get(route('competence-matrix.index'))->assertInertia(fn (Assert $page) => $page->component('QMS/Competence')->has('capabilities', 1)
            ->where('capabilities.0.able', 1)->where("capabilities.0.holders.{$this->colleague->id}.monitoring_status", 'expired')->has('people', 2));
        $this->assertStringStartsWith('%PDF', $this->get(route('competence-matrix.pdf'))->assertOk()->getContent());
        $this->actingAs($this->colleague)->get(route('competence-matrix.index'))->assertForbidden();
    }

    public function test_the_tools_feed_the_hub_the_management_review_and_the_uncertainty_budgets(): void
    {
        InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'planned_from' => '2026-11-02', 'planned_until' => '2026-11-04']);
        InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'planned_from' => '2027-06-01', 'planned_until' => '2027-06-02']);
        QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'likelihood' => 4, 'impact' => 5, 'next_review_at' => '2027-05-01']);
        QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'likelihood' => 1, 'impact' => 2, 'next_review_at' => '2027-05-01']);
        QualityObjective::factory()->create(['lab_id' => $this->lab->id, 'frequency' => 'quarterly', 'starts_on' => '2026-07-01']);
        $parameter = Parameter::query()->create(['code' => 'PB-SGQ', 'name' => 'Chumbo', 'price' => 1, 'active' => true]);
        $validation = MethodValidation::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $parameter->id, 'unit' => 'µg/L', 'status' => MethodValidation::APPROVED, 'review_due_at' => '2026-12-01']);
        MethodValidationStudy::factory()->create(['lab_id' => $this->lab->id, 'validation_id' => $validation->id, 'readings' => [[9, 11]]]);
        MethodValidationStudy::factory()->create(['lab_id' => $this->lab->id, 'validation_id' => $validation->id, 'characteristic' => 'trueness', 'readings' => [[9, 11]], 'reference_value' => 8, 'reference_uncertainty' => 0]);
        InternalAudit::factory()->create(['planned_from' => '2026-11-02', 'planned_until' => '2026-11-04']);

        $this->manager->givePermissionTo(Permission::findOrCreate('view_activity_log', 'web'), Permission::findOrCreate('view_parameters', 'web'));
        $this->get(route('qms.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('agenda', fn ($items): bool => collect($items)->map(fn (array $item): array => [$item['tool'], $item['due']])->all() === [['audits', '2026-11-04'], ['risks', null], ['objectives', '2026-09-30'], ['validations', '2026-12-01']])
            ->where('counts.audits', 1)->where('counts.risks', 2)->where('counts.validations', 1));

        $review = ManagementReview::query()->create(['lab_id' => $this->lab->id, 'reference' => 'RG-1', 'title' => 'Revisão', 'review_date' => '2026-11-16', 'status' => 'planned']);
        $this->get(route('management-reviews.show', $review))->assertInertia(fn (Assert $page) => $page->where('inputs', function ($inputs): bool {
            $inputs = collect($inputs)->keyBy('key');

            return $inputs['audits']['detail'] === '1 por encerrar' && $inputs['risks']['detail'] === '1 risco alto ou crítico' && $inputs['objectives']['detail'] === 'Sem valores no período';
        }));

        $budget = UncertaintyBudget::query()->create(['lab_id' => $this->lab->id, 'parameter_id' => $parameter->id, 'title' => 'Chumbo', 'unit' => 'µg/L', 'level' => 10, 'expression' => 'absolute']);
        $this->get(route('uncertainty-budgets.show', $budget))->assertInertia(fn (Assert $page) => $page->has('evidence.sources', 2)
            ->where('evidence.sources.0.value', fn ($value): bool => abs($value - sqrt(2)) < 1e-9)->where('evidence.sources.0.degrees_of_freedom', 1)
            // Bias of 2, and the standard error of two readings: sqrt(4 + 1).
            ->where('evidence.sources.1.value', fn ($value): bool => abs($value - sqrt(5)) < 1e-9));
    }

    /** @param class-string<Model> $model */
    #[DataProvider('records')]
    public function test_records_stay_in_their_laboratory_and_behind_their_permission(string $model, string $name, array $values): void
    {
        $record = $model::factory()->create(['lab_id' => $this->lab->id])->refresh();
        $foreign = $model::factory()->create()->refresh();

        $this->get(route("{$name}.show", $foreign->id))->assertNotFound();
        $this->send('put', "{$name}.update", $foreign->id, $values, $foreign)->assertNotFound();
        $this->send('delete', "{$name}.destroy", $foreign->id, [], $foreign)->assertNotFound();

        $this->send('put', "{$name}.update", $record->id, $values, $record)->assertSessionHasNoErrors();
        $this->send('put', "{$name}.update", $record->id, $values, $record)->assertSessionHasErrors('revision');

        $reader = $this->member('view_occurrences', 'view_parameters');
        $this->actingAs($reader)->get(route("{$name}.show", $record->id))->assertInertia(fn (Assert $page) => $page->where('canManage', false)->missing('people'));
        $this->get(route("{$name}.index"))->assertOk();
        $this->send('put', "{$name}.update", $record->id, $values, $record->refresh())->assertForbidden();
        $this->actingAs($this->colleague)->get(route("{$name}.index"))->assertForbidden();

        $this->actingAs($this->manager)->send('delete', "{$name}.destroy", $record->id, [], $record->refresh())->assertSessionHasNoErrors();
        $this->assertSoftDeleted($record);
        $this->assertSame('archived', ISOActivityLog::withoutGlobalScopes()->where('log_name', $model::LOG)->where('subject_id', $record->id)->latest('id')->value('event'));
    }

    /** @return iterable<string, array{class-string<Model>, string, array<string, mixed>}> */
    public static function records(): iterable
    {
        yield 'audits' => [InternalAudit::class, 'internal-audits', ['title' => 'Outra', 'kind' => 'witness', 'planned_from' => '2026-12-10', 'planned_until' => '2026-12-10']];
        yield 'risks' => [QualityRisk::class, 'risks', ['title' => 'Outro', 'kind' => 'risk', 'area' => 'data']];
        yield 'objectives' => [QualityObjective::class, 'quality-objectives', ['title' => 'Outro', 'source' => 'manual', 'direction' => 'at_most', 'target' => 3, 'frequency' => 'yearly', 'starts_on' => '2026-01-01']];
        yield 'validations' => [MethodValidation::class, 'method-validations', ['title' => 'Outro', 'kind' => 'validation']];
    }

    private function member(string ...$permissions): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function nonConformity(string $description): VAPNonConformity
    {
        return VAPNonConformity::query()->create([
            'lab_id' => $this->lab->id, 'nc_number' => 'NC-AI-1', 'title' => 'Compromissos por assinar', 'description' => $description, 'status' => 'opened',
            'severity' => 'medium', 'reported_at' => now(), 'reported_by' => $this->manager->id,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function send(string $method, string $route, mixed $parameters, array $values = [], ?Model $record = null): TestResponse
    {
        return $this->{$method}(route($route, $parameters), ['context_lab_id' => $this->lab->id, ...($record ? ['revision' => $record->revision()] : []), ...$values]);
    }
}
