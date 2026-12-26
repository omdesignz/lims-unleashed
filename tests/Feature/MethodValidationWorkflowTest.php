<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\Parameter;
use App\Models\ReferenceMaterialCertificate;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MethodValidationWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $staff;

    private Parameter $parameter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 10:00:00');
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);
        $this->lab = VAPLab::factory()->create();
        $this->staff = $this->member();
        $this->parameter = Parameter::create(['name' => 'Comprimento', 'code' => 'DIM-VM', 'price' => 1, 'active' => true]);
        $this->actingAs($this->staff)->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function member(?string $permission = null): User
    {
        $staff = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $staff->id]);
        if ($permission) {
            $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        } else {
            $staff->assignRole(Role::findOrCreate('admin', 'web'));
        }

        return $staff;
    }

    /** @param array<string,mixed> $values */
    private function storePlan(array $values = []): TestResponse
    {
        return $this->postJson(route('method-validations.store'), [
            'context_lab_id' => $this->lab->id, 'title' => 'Comprimento', 'method' => 'DIM 01', 'unit' => 'mm',
            'matrix' => 'Vidro', 'kind' => 'verification', 'parameter_id' => $this->parameter->id,
            'responsible_id' => $this->staff->id, 'requirements' => 'Confirmar o âmbito indicado.', 'plan_due_at' => '2027-01-03',
            'programme' => [['characteristic' => 'repeatability', 'limit_max' => '5,0', 'minimum_count' => 3]],
            ...$values,
        ]);
    }

    /** @param array<string,mixed> $values */
    private function plan(array $values = []): MethodValidation
    {
        $this->storePlan($values)->assertRedirect();

        return MethodValidation::where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    /** @param array<string,mixed> $values */
    private function decide(MethodValidation $method, string $event, array $values = []): TestResponse
    {
        return $this->postJson(route('method-validations.'.$event, $method), [
            'context_lab_id' => $this->lab->id, 'revision' => $method->refresh()->revision(),
            ...match ($event) {
                'submit' => ['conclusion' => 'O método serve para o âmbito indicado.'],
                'approve' => ['review_note' => 'Evidência revista e aceite.', 'confirmed' => true, 'review_due_at' => '2027-06-01'],
                default => [],
            }, ...$values,
        ]);
    }

    /** @param array<string,mixed> $values */
    private function record(MethodValidation $method, array $values = [], ?MethodValidationStudy $study = null): TestResponse
    {
        $row = $study ?: $method->studies()->firstOrFail();

        return $this->putJson(route('method-validations.studies.record', [$method, $row]), [
            'context_lab_id' => $this->lab->id, 'revision' => $row->revision(), 'parent_revision' => $method->refresh()->revision(),
            'performed_by_id' => $this->staff->id, 'performed_at' => '2026-12-12', 'readings' => [[5.1, 5.1, 5.12]], ...$values,
        ]);
    }

    /** @return array<string,mixed> */
    private function dossier(MethodValidation $method): array
    {
        return $this->get(route('method-validations.show', $method))->assertOk()->viewData('page')['props'];
    }

    public function test_a_signed_plan_is_frozen_and_a_second_reviewer_can_return_and_approve_corrected_results(): void
    {
        $reviewer = $this->member();
        $method = $this->plan();
        $this->assertSame(['by' => null, 'at' => null], $this->dossier($method)['validation']['submission']);
        $this->record($method)->assertJsonValidationErrors('workflow');
        $this->decide($method, 'approve')->assertJsonValidationErrors('workflow');
        $this->decide($method, 'start')->assertRedirect();
        $this->assertSame(1, $method->refresh()->plan_version);
        $before = $method->revision();
        $row = $method->studies()->sole();
        $this->putJson(route('method-validations.studies.update', [$method, $row]), [
            'context_lab_id' => $this->lab->id, 'revision' => $row->revision(), 'parent_revision' => $before,
            'characteristic' => 'repeatability', 'limit_max' => 10,
        ])->assertJsonValidationErrors('workflow');
        $this->record($method, ['readings' => [[5.1, 5.11]]])->assertRedirect();
        $this->assertNull($this->dossier($method)['studies'][0]['result']['meets']);
        $this->decide($method, 'submit')->assertJsonValidationErrors('approval');
        $this->record($method, ['parent_revision' => $before])->assertJsonValidationErrors('parent_revision');
        $this->record($method, [], $row)->assertJsonValidationErrors('revision');
        $this->record($method)->assertJsonValidationErrors('change_reason');
        $this->record($method, ['change_reason' => 'Concluir a série.'])->assertRedirect();
        $this->decide($method, 'submit', ['revision' => $before])->assertJsonValidationErrors('revision');
        $this->decide($method, 'submit')->assertRedirect();
        $this->record($method)->assertJsonValidationErrors('workflow');
        $pending = $this->dossier($method)['validation'];
        $this->assertTrue($pending['independent']);
        $this->assertFalse($pending['self_review']);
        $this->decide($method, 'approve')->assertJsonValidationErrors('approval');
        $this->actingAs($reviewer);
        $this->decide($method, 'return', ['reason' => 'Falta a identificação do registo.'])->assertRedirect();
        $this->assertSame('returned', $this->dossier($method)['validation']['stage']);
        $this->actingAs($this->staff);
        $this->record($method, ['change_reason' => 'Acrescentar identificação.', 'notes' => 'Registo 003.'])->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->actingAs($reviewer);
        $this->decide($method, 'approve', ['confirmed' => false, 'review_due_at' => today()->toDateString()])->assertJsonValidationErrors(['confirmed', 'review_due_at']);
        $this->decide($method, 'approve')->assertRedirect();
        $props = $this->dossier($method);
        $this->assertSame('approved', $props['validation']['stage']);
        $this->assertFalse($props['validation']['approved_by_submitter']);
        $this->assertSame($reviewer->id, $method->refresh()->approved_by_id);
        $this->assertSame('Registo 003.', $method->approval['results'][0]['notes']);
        $this->assertCount(2, $props['studies'][0]['previous']);
        $this->assertSame('Concluir a série.', $props['studies'][0]['previous'][1]['reason']);
        $this->travelTo('2027-06-02 10:00:00');
        $this->assertSame('review', $this->dossier($method)['validation']['stage']);
    }

    public function test_a_revised_plan_preserves_the_original_decision_and_requires_reassessment(): void
    {
        $method = $this->plan();
        $this->decide($method, 'start')->assertRedirect();
        $this->record($method)->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $pending = $this->dossier($method)['validation'];
        $this->assertTrue($pending['self_review']);
        $this->assertSame('2026-12-13', $pending['earliest_review_date']);
        $this->decide($method, 'approve')->assertRedirect();
        $this->assertTrue($this->dossier($method)['validation']['approved_by_submitter']);
        $this->decide($method, 'replan')->assertJsonValidationErrors('reason');
        $this->decide($method, 'replan', ['reason' => 'Rever o limite.'])->assertRedirect();
        $row = $method->studies()->sole();
        $this->putJson(route('method-validations.studies.update', [$method, $row]), [
            'context_lab_id' => $this->lab->id, 'revision' => $row->revision(), 'parent_revision' => $method->refresh()->revision(),
            'characteristic' => 'repeatability', 'limit_max' => '0,01',
        ])->assertRedirect();
        $this->decide($method, 'start')->assertRedirect();
        $this->assertSame(2, $method->refresh()->plan_version);
        $this->assertNull($method->approved_at);
        $this->assertSame(1, $method->approval['version']);
        $this->assertSame(5.0, (float) $method->approval['plan']['protocol']['studies'][0]['limit_max']);
        $this->assertFalse($this->dossier($method)['studies'][0]['confirmed']);
        $this->decide($method, 'submit')->assertJsonValidationErrors('approval');
        $this->record($method, ['change_reason' => 'Reavaliar pelo novo plano.'])->assertRedirect();
        $result = $this->dossier($method);
        $this->assertSame('failed', $result['validation']['stage']);
        $this->assertTrue($result['studies'][0]['previous'][0]['result']['meets']);
        $this->assertSame(5.0, (float) $result['studies'][0]['previous'][0]['limit_max']);
        $prior = $result['priorApprovals'][0];
        $this->assertSame(1, $prior['version']);
        $this->assertTrue($prior['approved_by_submitter']);
        $this->assertSame('Evidência revista e aceite.', $prior['note']);
        $this->assertTrue($prior['results'][0]['result']['meets']);
        $this->assertSame(5.0, (float) $prior['results'][0]['limit_max']);
        $this->assertContains($prior['note'], array_column($result['history'], 'note'));
        $this->decide($method, 'submit')->assertJsonValidationErrors('approval');
        $this->record($method, ['change_reason' => 'Nova série.', 'readings' => [[5.1, 5.1, 5.1]]])->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $this->assertSame(1, $this->dossier($method)['priorApprovals'][0]['version']);
        $this->decide($method, 'replan', ['reason' => 'Nova versão.'])->assertRedirect();
        $this->assertSame([2, 1], array_column($this->dossier($method)['priorApprovals'], 'version'));
    }

    public function test_plan_and_access_checks_cover_nested_criteria_other_labs_and_read_only_members(): void
    {
        $this->storePlan(['programme' => [['characteristic' => 'selectivity'], ['characteristic' => 'linearity', 'limit_min' => '1,1']]])
            ->assertJsonValidationErrors('programme.1.criteria');
        $this->assertSame(0, MethodValidation::where('lab_id', $this->lab->id)->count());
        $this->assertSame(0, MethodValidationStudy::where('lab_id', $this->lab->id)->count());
        $method = $this->plan(['programme' => [['characteristic' => 'selectivity']]]);
        $this->decide($method, 'start')->assertJsonValidationErrors('plan');
        $other = MethodValidation::factory()->create();
        $this->get(route('method-validations.show', $other))->assertNotFound();
        $this->decide($other, 'start')->assertNotFound();
        $this->decide($method, 'start', ['context_lab_id' => $other->lab_id])->assertJsonValidationErrors('context_lab_id');
        $this->actingAs($this->member('view_parameters'));
        $this->assertFalse($this->dossier($method)['canManage']);
        $this->decide($method, 'start')->assertForbidden();
        $this->getJson(route('method-validations.options', ['validation' => $method->id, 'kind' => 'control', 'context_lab_id' => $this->lab->id]))->assertForbidden();
    }

    /** @param array<string,mixed> $values */
    private function choices(MethodValidation $method, string $kind, array $values = []): TestResponse
    {
        return $this->getJson(route('method-validations.options', [
            'validation' => $method->id, 'context_lab_id' => $this->lab->id, 'kind' => $kind, ...$values,
        ]));
    }

    private function reviewCertificate(ReferenceMaterialCertificate $certificate, string $decision): void
    {
        $lot = $this->get(route('vap-inventory.lots.show', $certificate->batch_id))->assertOk()->viewData('page')['props'];
        $this->postJson(route('vap-inventory.reference-materials.review', [$certificate->batch_id, $certificate->id]), [
            'context_lab_id' => $this->lab->id, 'revision' => $lot['revision'], 'decision' => $decision,
            'review_note' => 'Decisão documentada pelo responsável do laboratório.',
            ...($decision === 'approved' ? ['release' => true, ...array_fill_keys(array_keys(ReferenceMaterialCertificate::CHECKS), true)] : []),
        ])->assertRedirect();
    }

    public function test_certificate_and_use_are_linked_atomically_and_a_withdrawal_reaches_the_accepted_study(): void
    {
        $method = $this->plan(['programme' => [['characteristic' => 'trueness', 'limit_min' => 98, 'limit_max' => 102]]]);
        $this->decide($method, 'start')->assertRedirect();
        $certificate = ReferenceMaterialCertificate::factory()->create(['lab_id' => $this->lab->id, 'expires_on' => today()->addDays(2)]);
        $lot = $certificate->batch->fresh();
        $values = ['batch_id' => $lot->id, 'material_certificate_id' => $certificate->id, 'quantity_used' => '1,5', 'property_index' => 0, 'reference_factor' => '2'];
        $this->choices($method, 'material')->assertOk()->assertExactJson([]);
        $this->record($method, $values)->assertJsonValidationErrors('batch_id');
        $this->reviewCertificate($certificate, 'approved');
        $this->choices($method, 'material', ['search' => $lot->batch_number])->assertOk()->assertJsonPath('0.certificate.id', $certificate->id);
        $this->record($method, [...$values, 'material_certificate_id' => $certificate->id + 1])->assertJsonValidationErrors('batch_id');
        $this->record($method, [...$values, 'reference_factor' => 3])->assertJsonValidationErrors('reference_factor');
        $this->record($method, [...$values, 'property_index' => 1])->assertJsonValidationErrors('property_index');
        $this->assertSame(4.0, (float) $lot->fresh()->qty_remaining);
        $this->assertSame(0, $lot->consumptions()->count());
        $this->record($method, [...$values, 'reference_value' => 99, 'reference_uncertainty' => 88])->assertRedirect();
        $use = $lot->consumptions()->sole();
        $this->assertSame(2.5, (float) $lot->fresh()->qty_remaining);
        $this->assertSame($certificate->id, $use->material_certificate_id);
        $this->assertStringContainsString($method->reference(), $use->project);
        $row = $method->studies()->sole();
        $this->assertSame(5.1, (float) $row->reference_value);
        $this->assertSame(0.005, (float) $row->reference_uncertainty);
        $this->choices($method, 'usage', ['search' => $method->reference()])->assertOk()->assertJsonPath('0.id', $use->id);
        $reuse = ['material_use_id' => $use->id, 'material_certificate_id' => $certificate->id, 'property_index' => 0, 'reference_factor' => 2, 'change_reason' => 'Corrigir a transcrição.'];
        $this->record($method, [...$reuse, 'performed_at' => '2026-12-11'])->assertJsonValidationErrors('material_use_id');
        $this->record($method, $reuse)->assertRedirect();
        $this->assertSame(2.5, (float) $lot->fresh()->qty_remaining);
        $this->assertSame(1, $lot->consumptions()->count());
        $this->assertSame(1, $this->dossier($method)['studies'][0]['material']['certificate']['version']);
        $this->assertSame($method->id, $this->get(route('vap-inventory.lots.show', $lot))->assertOk()->viewData('page')['props']['material']['methods'][0]['id']);
        $this->assertSame($method->id, $this->get(route('vap-inventory.reagents.consumption.show', $use))->assertOk()->viewData('page')['props']['methods'][0]['id']);
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $this->travel(3)->days();
        $this->assertSame('approved', $this->dossier($method)['validation']['stage']);
        $this->choices($method, 'material')->assertOk()->assertExactJson([]);
        $this->reviewCertificate($certificate, 'withdrawn');
        $result = $this->dossier($method);
        $this->assertSame('review', $result['validation']['stage']);
        $this->assertTrue($result['studies'][0]['materialChanged']);
        $this->assertSame($certificate->id, $result['studies'][0]['material']['certificate']['id']);
        $entry = $row->history()->withoutGlobalScopes()->where('event', 'record')->firstOrFail();
        $decision = $method->history()->withoutGlobalScopes()->where('event', 'approve')->firstOrFail();
        $this->getJson(route('systemactivity.show', $entry->id))->assertOk();
        $this->actingAs($this->member('manage_method_validations')->givePermissionTo(Permission::findOrCreate('view_activity_log', 'web')));
        $this->getJson(route('systemactivity.show', $entry->id))->assertNotFound();
        $this->getJson(route('systemactivity.show', $decision->id))->assertNotFound();
        $this->getJson(route('systemactivity.show', $method->history()->withoutGlobalScopes()->where('event', 'start')->firstOrFail()->id))
            ->assertOk()->assertDontSee('material_evidence');
        $this->choices($method, 'usage')->assertForbidden();
        $restricted = $this->dossier($method);
        $this->assertNull($restricted['studies'][0]['material']);
        $this->assertNull($restricted['studies'][0]['readings']);
        $this->assertNull($restricted['studies'][0]['reference_value']);
        $this->assertNull($restricted['studies'][0]['reference_uncertainty']);
        $this->assertNull($restricted['studies'][0]['result']['value']);
        $this->assertSame([], $restricted['studies'][0]['result']['figures']);
        $this->assertTrue($restricted['studies'][0]['result']['meets']);
        $this->assertNull($restricted['studies'][0]['previous'][0]['result']['value']);
        $this->assertFalse($restricted['validation']['canInspect']);
        $this->decide($method, 'replan', ['reason' => 'Rever a referência.'])->assertRedirect();
        $prior = $this->dossier($method)['priorApprovals'][0]['results'][0];
        $this->assertNull($prior['result']['value']);
        $this->assertSame([], $prior['links']);
        $this->actingAs($this->staff);
        $history = $this->dossier($method);
        $original = $history['priorApprovals'][0]['results'][0]['links'];
        $this->assertSame(ReferenceMaterialCertificate::versionUrl($lot->id, $certificate->version), $original[0]['url']);
        $this->assertSame(route('vap-inventory.reagents.consumption.show', $use), $original[1]['url']);
        $this->assertSame($original, $history['studies'][0]['previous'][0]['links']);
    }

    /** @param array<string,mixed> $values */
    private function budget(float $component, array $values = []): UncertaintyBudget
    {
        $budget = UncertaintyBudget::factory()->create([
            'lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id, 'unit' => 'mm', 'matrix' => 'Vidro',
            'method' => 'DIM 01', 'level' => 5, 'range_min' => 2, 'range_max' => 8, 'review_due_at' => '2027-01-02', ...$values,
        ]);
        UncertaintySource::factory()->quantified($component)->create(['lab_id' => $this->lab->id, 'budget_id' => $budget->id]);
        $this->approveBudget($budget)->assertRedirect();

        return $budget->refresh();
    }

    private function approveBudget(UncertaintyBudget $budget): TestResponse
    {
        $context = ['context_lab_id' => $this->lab->id];
        $submission = $this->postJson(route('uncertainty-budgets.submit', $budget), [
            ...$context, 'revision' => $budget->refresh()->revision(), 'conclusion' => 'Adequado ao método.',
            'independent_sources' => true, 'basis' => 'Referência dimensional verificada.',
        ]);
        if ($budget->refresh()->status !== UncertaintyBudget::SUBMITTED) {
            return $submission;
        }

        return $this->postJson(route('uncertainty-budgets.approve', $budget), [
            ...$context, 'revision' => $budget->revision(), 'review_note' => 'Valores conferidos.', 'confirmed' => true,
            'review_due_at' => ($budget->review_due_at ?? today()->addYear())->toDateString(),
        ]);
    }

    public function test_uncertainty_target_requires_a_current_matching_approval_below_or_at_the_limit(): void
    {
        $method = $this->plan(['uncertainty_max' => '0,5', 'uncertainty_expression' => 'absolute', 'range_min' => 3, 'range_max' => 6]);
        $this->decide($method, 'start')->assertRedirect();
        $this->record($method)->assertRedirect();
        $this->decide($method, 'submit')->assertJsonValidationErrors('approval');
        $link = fn (UncertaintyBudget $budget): TestResponse => $this->decide($method, 'budget', ['budget_id' => $budget->id, 'budget_revision' => $budget->revision()]);
        $wrong = $this->budget(0.05, ['unit' => 'Mm']);
        $link($wrong)->assertJsonValidationErrors('budget_id');
        $link($this->budget(0.2, ['matrix' => 'Papel']))->assertJsonValidationErrors('budget_id');
        $link($this->budget(0.2, ['range_min' => 4]))->assertJsonValidationErrors('budget_id');
        $link($this->budget(0.3))->assertRedirect();
        $this->assertStringContainsString('ultrapassa', $this->dossier($method)['validation']['budget_issue']);
        $this->decide($method, 'submit')->assertJsonValidationErrors('approval');
        $budget = $this->budget(0.25);
        $this->choices($method, 'budget', ['search' => $budget->title])->assertOk()->assertJsonPath('0.revision', $budget->revision())->assertJsonPath('0.issue', null);
        $this->decide($method, 'budget', ['budget_id' => $budget->id, 'budget_revision' => $wrong->revision()])->assertJsonValidationErrors('budget_id');
        $link($budget)->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $this->assertSame(0.5, $method->refresh()->approval['budget']['absolute']);
        $linked = $this->get(route('uncertainty-budgets.show', $budget))->assertOk()->viewData('page')['props'];
        $this->assertSame($method->id, $linked['methods'][0]['id']);
        $this->assertEmpty($linked['evidence']['sources']);
        $new = UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id,
            'method' => $method->method, 'matrix' => $method->matrix, 'unit' => $method->unit, 'level' => 5]);
        $suggestions = fn (): array => $this->get(route('uncertainty-budgets.show', $new))->assertOk()->viewData('page')['props']['evidence']['sources'];
        $this->assertSame('study-'.$method->studies()->sole()->id, $suggestions()[0]['key']);
        $this->travelTo('2027-01-03 10:00:00');
        $this->assertSame('review', $this->dossier($method)['validation']['stage']);
        $this->assertStringContainsString('atraso', $this->dossier($method)['validation']['budget_issue']);
        $this->assertEmpty($suggestions());
        $hub = $this->get(route('qms.index'))->assertOk()->viewData('page')['props'];
        $this->assertSame(0, $hub['counts']['validations']);
        $this->assertSame('Rever as evidências do método aprovado', collect($hub['agenda'])->firstWhere('tool', 'validations')['note']);
        $this->decide($method, 'replan', ['reason' => 'Rever orçamento.'])->assertRedirect();
        $former = $this->dossier($method)['priorApprovals'][0]['budget'];
        $this->assertSame($budget->reference(), $former['reference']);
        $this->assertSame(0.5, $former['absolute']);
        $this->assertStringStartsWith('%PDF', $this->get(route('method-validations.pdf', $method))->assertOk()->getContent());
        $this->actingAs($this->member('manage_method_validations'));
        $this->assertNull($this->dossier($method)['priorApprovals'][0]['budget']);
    }

    public function test_a_study_contribution_is_server_derived_versioned_and_withdrawn_from_live_results_on_replanning(): void
    {
        $method = $this->plan();
        $this->decide($method, 'start')->assertRedirect();
        $this->record($method)->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $budget = UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id,
            'method' => $method->method, 'matrix' => $method->matrix, 'unit' => $method->unit, 'level' => 5]);
        $props = fn (): array => $this->get(route('uncertainty-budgets.show', $budget))->assertOk()->viewData('page')['props'];
        $offer = $props()['evidence']['sources'][0];
        $row = $method->studies()->sole();
        $this->assertSame($row->id, $offer['method_study_id']);
        $import = fn (array $data = []): TestResponse => $this->postJson(route('uncertainty-sources.store'), [
            'context_lab_id' => $this->lab->id, 'budget_revision' => $budget->refresh()->revision(),
            'budget_id' => $budget->id, 'method_study_id' => $offer['method_study_id'], 'study_revision' => $offer['study_revision'],
            'title' => 'Repetibilidade', 'source_type' => 'equipment', 'value' => '99', 'distribution' => 'normal', 'is_relative' => true,
            'evidence' => 'Alterado', ...$data,
        ]);
        $import(['budget_revision' => str_repeat('0', 64)])->assertJsonValidationErrors('study');
        $import(['study_revision' => str_repeat('0', 64)])->assertJsonValidationErrors('study');
        $this->actingAs($this->member('manage_uncertainty_sources'));
        $import()->assertForbidden();
        $this->actingAs($this->staff);
        $import()->assertRedirect();
        $import()->assertJsonValidationErrors('study');
        $source = $budget->sources()->sole();
        $this->assertSame('method', $source->source_type);
        $this->assertSame($offer['evidence'], $source->evidence);
        $this->assertSame('standard', $source->distribution);
        $this->assertFalse($source->is_relative);
        $this->assertEqualsWithDelta($offer['value'], $source->value, 1e-12);
        $this->assertSame(route('method-validations.show', $method), $props()['sources'][0]['method_url']);
        $this->putJson(route('uncertainty-sources.update', $source), ['context_lab_id' => $this->lab->id, 'revision' => $source->revision(), 'budget_revision' => $budget->refresh()->revision(),
            'source_type' => 'method', 'title' => $source->title, 'distribution' => 'standard', 'value' => 77])
            ->assertJsonValidationErrors('study');
        $approve = fn (): TestResponse => $this->approveBudget($budget);
        $approve()->assertRedirect();
        $this->assertSame($row->id, $budget->refresh()->approved_studies[0]['study']);
        $dependent = $this->dossier($method)['validation']['dependentBudgets'][0];
        $this->assertSame($budget->id, $dependent['id']);
        $this->assertSame(1, $dependent['approved_version']);
        $this->assertSame(1, $dependent['active_version']);
        $this->getJson(route('results.uncertainty-options'))->assertOk()->assertJsonPath('0.id', $budget->id);
        $consumer = $this->plan(['uncertainty_max' => 1, 'uncertainty_expression' => 'absolute']);
        $this->decide($consumer, 'start')->assertRedirect();
        $this->record($consumer)->assertRedirect();
        $this->decide($consumer, 'budget', ['budget_id' => $budget->id, 'budget_revision' => $budget->revision()])->assertRedirect();
        $this->decide($consumer, 'submit')->assertRedirect();
        $this->decide($consumer, 'approve')->assertRedirect();
        $this->assertSame('approved', $this->dossier($consumer)['validation']['stage']);
        $this->decide($method, 'replan', ['reason' => 'Rever âmbito e limites.'])->assertRedirect();
        $this->assertTrue($props()['budget']['method_review']);
        $this->assertSame([$row->id], $props()['budget']['method_issues']);
        $hub = $this->get(route('qms.index'))->assertOk()->viewData('page')['props'];
        $this->assertSame(0, $hub['counts']['budgets']);
        $this->assertSame('Orçamento suspenso · Rever o estudo de origem', collect($hub['agenda'])->firstWhere('tool', 'budgets')['note']);
        $this->getJson(route('results.uncertainty-options'))->assertOk()->assertExactJson([]);
        $approve()->assertJsonValidationErrors('approval');
        $this->assertSame('review', $this->dossier($consumer)['validation']['stage']);
        $this->decide($method, 'start')->assertRedirect();
        $this->decide($method, 'budget', ['budget_id' => $budget->id, 'budget_revision' => $budget->refresh()->revision()])->assertJsonValidationErrors('budget_id');
        $this->record($method, ['change_reason' => 'Reconfirmação na nova versão.'])->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $this->assertTrue($props()['budget']['method_review']);
        $this->getJson(route('results.uncertainty-options'))->assertOk()->assertExactJson([]);
        $toggle = fn (bool $active): TestResponse => $this->putJson(route('uncertainty-sources.update', $source), [
            'title' => $source->title, 'source_type' => $source->source_type, 'context_lab_id' => $this->lab->id,
            'revision' => $source->refresh()->revision(), 'budget_revision' => $budget->refresh()->revision(), 'is_active' => $active,
        ]);
        $this->deleteJson(route('uncertainty-sources.destroy', $source))->assertJsonValidationErrors('context_lab_id');
        $this->deleteJson(route('uncertainty-sources.destroy', $source), ['context_lab_id' => $this->lab->id])->assertJsonValidationErrors('revision');
        $toggle(false)->assertRedirect();
        $this->assertFalse($source->refresh()->is_active);
        $this->assertTrue($props()['budget']['method_review']);
        $this->assertSame([], $props()['budget']['method_issues']);
        $toggle(true)->assertJsonValidationErrors('study');
        $this->deleteJson(route('uncertainty-sources.destroy', $source), ['context_lab_id' => $this->lab->id, 'revision' => $source->revision(), 'budget_revision' => $budget->refresh()->revision()])->assertRedirect();
        $this->assertSame([], $props()['budget']['method_issues']);
        $this->assertTrue($props()['budget']['method_review']);
        $updated = $props()['evidence']['sources'][0];
        $import()->assertJsonValidationErrors('study');
        $import(['study_revision' => $updated['study_revision']])->assertRedirect();
        $approve()->assertRedirect();
        $this->getJson(route('results.uncertainty-options'))->assertOk()->assertJsonPath('0.id', $budget->id);
        $this->assertFalse($props()['budget']['method_review']);
        $this->assertSame('review', $this->dossier($consumer)['validation']['stage']);
        $this->deleteJson(route('method-validations.destroy', $method), ['context_lab_id' => $this->lab->id, 'revision' => $method->refresh()->revision()])->assertRedirect();
        $this->assertTrue($props()['budget']['method_review']);
        $this->getJson(route('results.uncertainty-options'))->assertOk()->assertExactJson([]);
        $this->get(route('method-validations.index'))->assertOk()->assertInertia(fn ($page) => $page->where('archivedCount', 1)->has('validations', 1));
        $this->get(route('method-validations.index', ['archived' => 1]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('validations.0.id', $method->id)->where('validations.0.stage', 'archived')->has('validations', 1));
        $this->assertFalse($this->dossier($method)['canManage']);
        $this->assertSame('archived', $this->dossier($method)['validation']['stage']);
        $this->assertStringStartsWith('%PDF', $this->get(route('method-validations.pdf', $method))->assertOk()->getContent());
        $this->postJson(route('method-validations.replan', $method), [
            'context_lab_id' => $this->lab->id, 'revision' => $method->revision(), 'reason' => 'Rever âmbito.',
        ])->assertNotFound();
    }

    public function test_scope_updates_and_the_frozen_approval_stay_consistent(): void
    {
        $method = $this->plan(['uncertainty_max' => 1, 'uncertainty_expression' => 'absolute', 'range_min' => 4, 'range_max' => 6]);
        $update = fn (array $changes): TestResponse => $this->putJson(route('method-validations.update', $method), [
            'context_lab_id' => $this->lab->id, 'revision' => $method->refresh()->revision(),
            'kind' => $method->kind, 'title' => $method->title, ...$changes,
        ]);
        $update(['range_min' => 7])->assertJsonValidationErrors('range_max');
        $update(['uncertainty_expression' => null])->assertJsonValidationErrors('uncertainty_expression');
        $update(['uncertainty_max' => null])->assertRedirect();
        $this->assertNull($method->refresh()->uncertainty_expression);
        $this->decide($method, 'start')->assertRedirect();
        $this->record($method)->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $study = $method->studies()->sole();
        $readings = $study->readings;
        $study->update(['readings' => [[5.09, 5.09, 5.09]]]);
        $this->decide($method, 'approve')->assertJsonValidationErrors('approval');
        $study->update(['readings' => $readings]);
        $this->decide($method, 'approve')->assertRedirect();
        $this->assertSame('approved', $this->dossier($method)['validation']['stage']);
        $method->refresh()->update(['review_due_at' => '2030-01-01']);
        $this->assertSame('review', $this->dossier($method)['validation']['stage']);
    }

    public function test_a_new_budget_can_be_reviewed_and_linked_on_return_to_the_same_study_only_by_authorised_staff(): void
    {
        $method = $this->plan();
        $this->decide($method, 'start')->assertRedirect();
        $request = ['title' => 'Verificação de dimensões', 'parameter_id' => $this->parameter->id, 'unit' => 'mm',
            'method' => $method->method, 'matrix' => $method->matrix, 'expression' => 'absolute', 'level' => 5,
            'origin_study' => $method->id, 'context_lab_id' => $this->lab->id];
        $foreign = MethodValidation::factory()->create(['lab_id' => VAPLab::factory()->create()->id]);
        $this->postJson(route('uncertainty-budgets.store'), [...$request, 'origin_study' => $foreign->id])->assertJsonValidationErrors('origin_study');
        $created = $this->postJson(route('uncertainty-budgets.store'), $request)->assertRedirect();
        $budget = UncertaintyBudget::where('lab_id', $this->lab->id)->sole();
        $url = route('uncertainty-budgets.show', ['budget' => $budget, 'study' => $method->id]);
        $created->assertRedirect($url);
        $origin = $this->get($url)->assertOk()->viewData('page')['props']['originStudy'];
        $this->assertSame($method->reference(), $origin['reference']);
        $this->assertTrue($origin['running']);
        $this->assertStringEndsWith('#method-uncertainty', $origin['url']);
        $back = fn (): array => $this->get(strtok($origin['url'], '#'))->assertOk()->viewData('page')['props']['validation'];
        $this->assertSame('Aguarda aprovação do orçamento.', $back()['candidateBudget']['issue']);
        UncertaintySource::factory()->quantified(0.1)->create(['lab_id' => $this->lab->id, 'budget_id' => $budget->id]);
        $this->approveBudget($budget)->assertRedirect();
        $candidate = $back()['candidateBudget'];
        $this->assertSame($budget->id, $candidate['id']);
        $this->assertNull($candidate['issue']);
        $this->assertFalse($back()['has_budget']);
        $this->actingAs($this->member('manage_method_validations'));
        $this->assertNull($back()['candidateBudget']);
        $this->actingAs($this->member('manage_uncertainty_sources'));
        $this->assertNull($this->get($url)->assertOk()->viewData('page')['props']['originStudy']);
        $this->actingAs($this->staff);
        $this->decide($method, 'budget', ['budget_id' => $candidate['id'], 'budget_revision' => $candidate['revision']])->assertRedirect();
        $this->assertNull($back()['candidateBudget']);
        $this->assertTrue($back()['has_budget']);
    }

    public function test_a_method_cannot_feed_the_budget_supporting_it_through_another_study(): void
    {
        $studyWithBudget = function (UncertaintyBudget $budget): MethodValidation {
            $method = $this->plan();
            $this->decide($method, 'start')->assertRedirect();
            $this->record($method)->assertRedirect();
            $this->decide($method, 'budget', ['budget_id' => $budget->id, 'budget_revision' => $budget->refresh()->revision()])->assertRedirect();
            $this->decide($method, 'submit')->assertRedirect();
            $this->decide($method, 'approve')->assertRedirect();

            return $method->refresh();
        };
        $offers = fn (UncertaintyBudget $budget): array => $this->get(route('uncertainty-budgets.show', $budget))->assertOk()->viewData('page')['props']['evidence']['sources'];
        $add = fn (UncertaintyBudget $budget, array $offer): TestResponse => $this->postJson(route('uncertainty-sources.store'), [
            'context_lab_id' => $this->lab->id, 'budget_id' => $budget->id, 'budget_revision' => $budget->refresh()->revision(),
            'method_study_id' => $offer['method_study_id'], 'study_revision' => $offer['study_revision'],
            'title' => $offer['title'], 'source_type' => $offer['source_type'],
        ]);
        $first = $this->budget(0.05);
        $source = $studyWithBudget($first);
        $second = $this->budget(0.08);
        $offer = $offers($second)[0];
        $this->assertSame($source->studies()->sole()->id, $offer['method_study_id']);
        $add($second, $offer)->assertRedirect();
        $this->approveBudget($second)->assertRedirect();
        $downstream = $studyWithBudget($second);
        $proposal = collect($offers($this->budget(0.09)))->firstWhere('method_study_id', $downstream->studies()->sole()->id);
        $this->assertNotNull($proposal);
        $this->assertSame([], $offers($first));
        $add($first, $proposal)->assertJsonValidationErrors('study');
        $this->assertSame(UncertaintyBudget::APPROVED, $first->refresh()->status);
        $this->assertSame('approved', $this->dossier($downstream)['validation']['stage']);
    }

    public function test_a_fresh_plan_from_another_study_preserves_the_origin_without_carrying_over_decisions_or_results(): void
    {
        $method = $this->plan();
        $revision = $method->revision();
        $this->decide($method, 'start')->assertRedirect();
        $this->record($method)->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $origin = ['template_id' => $method->id, 'template_revision' => $method->refresh()->revision()];
        $this->storePlan([...$origin, 'template_revision' => $revision])->assertJsonValidationErrors('template_revision');
        $this->storePlan([...$origin, 'template_id' => MethodValidation::factory()->create()->id])->assertNotFound();
        $this->storePlan([...$origin, 'programme' => [['characteristic' => 'repeatability', 'limit_max' => 5, 'readings' => [[1, 2]]]]])
            ->assertJsonValidationErrors('programme.0');
        $copy = $this->plan([...$origin, 'title' => 'Outras dimensões', 'approval' => $method->approval, 'status' => 'approved', 'programme' => [
            ['characteristic' => 'repeatability', 'title' => 'A', 'limit_max' => '1,5'],
            ['characteristic' => 'repeatability', 'title' => 'B', 'limit_max' => '2'],
            ['characteristic' => 'other', 'title' => 'Aspecto', 'criterion' => 'Conforme o padrão.'],
        ]]);
        $this->assertSame(2, MethodValidation::where('lab_id', $this->lab->id)->count());
        $this->assertSame(MethodValidation::DRAFT, $copy->status);
        $this->assertNull($copy->approval);
        $this->assertNull($copy->budget_id);
        $this->assertSame(0, $copy->plan_version);
        $this->assertSame([null, null, null], $copy->studies->pluck('readings')->all());
        $this->assertSame(['A', 'B', 'Aspecto'], $copy->studies->pluck('title')->all());
        $this->assertStringContainsString($method->reference().' v1', $this->dossier($copy)['history'][0]['description']);
        $this->assertSame(MethodValidation::APPROVED, $method->refresh()->status);
    }

    public function test_a_manual_reference_cannot_be_changed_with_an_annotation_after_approval(): void
    {
        $method = $this->plan(['programme' => [['characteristic' => 'trueness', 'limit_min' => 98, 'limit_max' => 102]]]);
        $this->decide($method, 'start')->assertRedirect();
        $values = ['reference_value' => 5.1, 'reference_uncertainty' => '0,005'];
        $this->record($method, $values)->assertRedirect();
        $this->decide($method, 'submit')->assertJsonValidationErrors('approval');
        $this->record($method, [...$values, 'change_reason' => 'Identificar o certificado.', 'notes' => 'DIM 195, folha 1.'])->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $row = $method->studies()->sole();
        $this->assertFalse($this->dossier($method)['studies'][0]['canAnnotate']);
        $this->putJson(route('method-validations.studies.note', [$method, $row]), [
            'context_lab_id' => $this->lab->id, 'revision' => $row->revision(), 'parent_revision' => $method->refresh()->revision(),
            'notes' => 'DIM 197, folha 2.',
        ])->assertJsonValidationErrors('workflow');
        $this->assertSame('DIM 195, folha 1.', $row->fresh()->notes);
        $row->update(['notes' => 'DIM 197, folha 2.']);
        $this->assertSame('review', $this->dossier($method)['validation']['stage']);
    }

    public function test_a_missing_history_entry_rolls_back_the_result_and_stock_movement_together(): void
    {
        $method = $this->plan();
        $this->decide($method, 'start')->assertRedirect();
        $certificate = ReferenceMaterialCertificate::factory()->create(['lab_id' => $this->lab->id, 'expires_on' => today()->addDays(2)]);
        $this->reviewCertificate($certificate, 'approved');
        $lot = $certificate->batch->fresh();
        $before = $method->refresh()->revision();
        ISOActivityLog::creating(function (ISOActivityLog $entry): void {
            if ($entry->log_name === MethodValidation::LOG && $entry->event === 'study_record') {
                $entry->description = 'Registo incompleto';
            }
        });
        $this->record($method, ['batch_id' => $lot->id, 'material_certificate_id' => $certificate->id, 'quantity_used' => '1,5'])
            ->assertJsonValidationErrors('history');
        $this->assertSame($before, $method->refresh()->revision());
        $this->assertSame(0, $lot->consumptions()->count());
        $this->assertSame(4.0, (float) $lot->fresh()->qty_remaining);
        $this->assertNull($method->studies()->sole()->readings);
        $this->assertNull($method->studies()->sole()->material_use_id);
    }

    public function test_a_full_worksheet_is_preserved_and_invalid_pastes_cannot_partially_replace_it(): void
    {
        $method = $this->plan();
        $this->decide($method, 'start')->assertRedirect();
        $sheet = array_fill(0, 200, array_fill(0, 200, 5.1));
        $sheet[199][199] = 5.12;
        $this->record($method, ['readings' => $sheet])->assertRedirect();

        $row = $method->studies()->sole();
        $this->assertSame(40000, $row->result()['figures']['count']);
        $this->assertSame($sheet, $row->readings);
        $revision = $method->refresh()->revision();
        foreach ([
            'readings' => array_fill(0, 201, [5.1]),
            'readings.0' => [array_fill(0, 201, 5.1)],
            'readings.0.1' => [[5.1, -100000000001]],
            'readings.1.0' => [[5.1], ['n.d.']],
        ] as $field => $invalid) {
            $this->record($method, ['readings' => $invalid, 'change_reason' => 'Corrigir a série.'])
                ->assertJsonValidationErrors($field);
        }
        $this->assertSame($revision, $method->refresh()->revision());
        $this->assertSame($sheet, $row->refresh()->readings);
    }

    public function test_a_method_stays_on_its_approved_version_until_the_replacement_is_approved(): void
    {
        $method = $this->plan(['uncertainty_max' => 1, 'uncertainty_expression' => 'absolute', 'range_min' => 4, 'range_max' => 6]);
        $this->decide($method, 'start')->assertRedirect();
        $this->record($method)->assertRedirect();
        $budget = $this->budget(0.25);
        $this->decide($method, 'budget', ['budget_id' => $budget->id, 'budget_revision' => $budget->revision()])->assertRedirect();
        $this->decide($method, 'submit')->assertRedirect();
        $this->decide($method, 'approve')->assertRedirect();
        $frozen = $method->refresh()->approval['budget'];
        $this->assertSame(1, $frozen['version']);
        $revise = fn (array $edits) => $this->putJson(route('uncertainty-budgets.update', $budget), [
            'context_lab_id' => $this->lab->id, 'revision' => $budget->refresh()->revision(),
            ...$budget->only(UncertaintyBudget::SCOPE), ...$edits,
        ]);
        $revise(['notes' => 'Anotação de trabalho.'])->assertRedirect();
        $this->assertSame('approved', $this->dossier($method)['validation']['stage']);
        $revise(['title' => 'Segunda edição', 'fixed_factor' => '2,5', 'factor_reason' => 'Conforme o plano técnico.'])->assertRedirect();
        $this->assertSame('draft', $budget->refresh()->status);
        $this->assertSame('approved', $this->dossier($method)['validation']['stage']);
        $this->approveBudget($budget)->assertRedirect();
        $this->assertSame(2, $budget->refresh()->approval_version);
        $this->assertSame('review', $this->dossier($method)['validation']['stage']);
        $this->assertStringContainsString('confirmar', $this->dossier($method)['validation']['budget_issue']);
        $this->assertSame($frozen, $method->refresh()->approval['budget']);
    }

    public function test_a_characteristic_leaves_the_plan_only_while_it_is_being_planned(): void
    {
        $method = $this->plan(['programme' => [
            ['characteristic' => 'repeatability', 'limit_max' => '5,0', 'minimum_count' => 3],
            ['characteristic' => 'trueness', 'limit_max' => '5,0', 'minimum_count' => 3],
        ]]);
        $study = $method->studies()->latest('id')->firstOrFail();
        $remove = fn (): TestResponse => $this->deleteJson(route('method-validations.studies.destroy', [$method, $study]), [
            'context_lab_id' => $this->lab->id, 'revision' => $study->revision(), 'parent_revision' => $method->refresh()->revision(),
        ]);

        $remove()->assertRedirect();
        $this->assertSoftDeleted($study);
        $this->assertSame(1, $method->studies()->count());
        $remove()->assertNotFound();
    }
}
