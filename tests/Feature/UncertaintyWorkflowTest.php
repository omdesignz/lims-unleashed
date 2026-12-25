<?php

namespace Tests\Feature;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\Parameter;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Models\VAPLab;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View as BudgetView;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class UncertaintyWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $author;

    private UncertaintyBudget $budget;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
        $this->author = $this->manager();
        $parameter = Parameter::create(['code' => fake()->unique()->bothify('ESP-#####'), 'name' => 'Espessura', 'active' => true]);
        $this->budget = UncertaintyBudget::factory()->create([
            'lab_id' => $this->lab->id, 'parameter_id' => $parameter->id, 'title' => 'Espessura de placas',
            'method' => 'DIM-08', 'unit' => 'mm', 'matrix' => 'Vidro', 'level' => 10, 'range_min' => 5, 'range_max' => 15,
        ]);
        $this->actingAs($this->author)->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function manager(): User
    {
        $manager = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['user_id' => $manager->id, 'lab_id' => $this->lab->id]);
        foreach (['manage_uncertainty_sources', 'view_results'] as $permission) {
            $manager->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $manager;
    }

    /** @return array<string,mixed> */
    private function context(): array
    {
        return ['context_lab_id' => $this->lab->id, 'revision' => $this->budget->refresh()->revision()];
    }

    /** @return array<string,mixed> */
    private function dossier(): array
    {
        return $this->get(route('uncertainty-budgets.show', $this->budget))->assertOk()->viewData('page')['props'];
    }

    /** @param array<string,mixed> $values */
    private function decision(string $event, array $values = []): TestResponse
    {
        return $this->postJson(route('uncertainty-budgets.'.$event, $this->budget), [
            ...$this->context(), ...match ($event) {
                'submit' => ['independent_sources' => true, 'conclusion' => 'Adequado ao âmbito indicado.'],
                'approve' => ['confirmed' => true, 'review_note' => 'Cálculo e evidências confirmados.', 'review_due_at' => today()->addYear()->toDateString()],
                default => [],
            }, ...$values,
        ]);
    }

    /** @param array<string,mixed> $values */
    private function updateBudget(array $values): TestResponse
    {
        return $this->putJson(route('uncertainty-budgets.update', $this->budget), [
            ...$this->context(), ...$this->budget->only(UncertaintyBudget::SCOPE), ...$values,
        ]);
    }

    /** @param array<string,mixed> $values */
    private function source(array $values = []): TestResponse
    {
        return $this->postJson(route('uncertainty-sources.store'), [
            'context_lab_id' => $this->lab->id, 'budget_revision' => $this->budget->refresh()->revision(),
            'budget_id' => $this->budget->id, 'title' => 'Resolução', 'source_type' => 'equipment', 'value' => '0,25',
            'distribution' => 'standard', 'evidence' => 'Ficha EQ-17', ...$values,
        ]);
    }

    /** @return array<string,mixed> */
    private function agenda(): array
    {
        return app(QualityAgenda::class)->workspace($this->author, $this->lab->id);
    }

    public function test_review_locks_all_writes_and_returns_to_the_author_before_an_independent_decision(): void
    {
        $reviewer = $this->manager();
        $stale = $this->context();
        $this->source()->assertRedirect();
        $source = $this->budget->sources()->sole();
        $this->source(['budget_revision' => $stale['revision']])->assertJsonValidationErrors('budget_revision');
        $this->decision('approve')->assertJsonValidationErrors('workflow');
        $this->decision('submit', $stale)->assertJsonValidationErrors('revision');
        $this->decision('submit', ['independent_sources' => false])->assertJsonValidationErrors('independent_sources');
        $this->decision('submit')->assertRedirect();
        $this->assertTrue($this->dossier()['independent']);
        $this->assertSame('Decidir sobre o orçamento submetido', collect($this->agenda()['agenda'])->firstWhere('tool', 'budgets')['note']);
        $this->decision('approve')->assertJsonValidationErrors('approval');
        $this->updateBudget(['level' => 9])->assertJsonValidationErrors('workflow');
        $this->deleteJson(route('uncertainty-budgets.destroy', $this->budget), $this->context())->assertJsonValidationErrors('workflow');
        $this->source()->assertJsonValidationErrors('workflow');
        $this->postJson(route('uncertainty-budgets.plan-sources', $this->budget), [...$this->context(), 'sources' => ['calibration']])
            ->assertJsonValidationErrors('workflow');
        $write = ['context_lab_id' => $this->lab->id, 'budget_revision' => $this->budget->refresh()->revision(), 'revision' => $source->revision()];
        $this->deleteJson(route('uncertainty-sources.destroy', $source), $write)->assertJsonValidationErrors('workflow');
        $this->putJson(route('uncertainty-sources.update', $source), [...$write, 'title' => 'Desligar', 'source_type' => 'method', 'budget_id' => null])
            ->assertJsonValidationErrors('workflow');
        $this->assertTrue($source->fresh()->is_active);
        $this->actingAs($reviewer);
        $this->decision('return')->assertJsonValidationErrors('reason');
        $this->decision('return', ['reason' => 'Confirmar o nível de trabalho.'])->assertRedirect();
        $this->assertSame('Confirmar o nível de trabalho.', $this->dossier()['budget']['feedback']['reason']);
        $this->actingAs($this->author);
        $this->updateBudget(['level' => 9])->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->actingAs($reviewer);
        $this->decision('approve', ['confirmed' => false, 'review_due_at' => today()->toDateString()])->assertJsonValidationErrors(['confirmed', 'review_due_at']);
        $this->decision('approve')->assertRedirect();
        $page = $this->dossier();
        $this->assertTrue($page['budget']['released']);
        $this->assertSame(1, $page['budget']['approval_version']);
        $this->assertSame(1, $this->agenda()['counts']['budgets']);
        $this->assertSame($this->author->name, $page['versions'][0]['submission']['by']);
        $this->assertSame($reviewer->name, $page['versions'][0]['by']);
        $this->assertFalse($page['versions'][0]['approved_by_submitter']);
        $this->assertEquals(9, $page['versions'][0]['scope']['level']);
        $this->assertEquals(0.25, $page['versions'][0]['sources'][0]['component']['contribution']);
    }

    public function test_repeated_readings_are_derived_only_from_raw_evidence_and_certificate_factors_are_explicit(): void
    {
        $this->source(['distribution' => 'normal'])->assertJsonValidationErrors('coverage_factor');
        $this->source(['replicates' => [4, 6]])->assertJsonValidationErrors('readings_per_result');
        $this->source(['replicates' => [4, 'x'], 'readings_per_result' => 2])->assertJsonValidationErrors('replicates.1');
        $this->source(['sensitivity' => '0.0'])->assertJsonValidationErrors('sensitivity');
        $this->updateBudget(['fixed_factor' => '2,025'])->assertJsonValidationErrors('factor_reason');
        $this->updateBudget(['fixed_factor' => '2,025', 'factor_reason' => 'Procedimento DIM-08, revisão 7.'])->assertRedirect();
        $this->source(['replicates' => [4, 6], 'readings_per_result' => 2, 'value' => 100, 'is_relative' => true,
            'distribution' => 'normal', 'coverage_factor' => 8, 'degrees_of_freedom' => 12, 'sensitivity' => -2])->assertRedirect();
        $source = $this->budget->sources()->sole();
        $this->assertEquals([4, 6], $source->replicates);
        $this->assertSame(1.0, $source->value);
        $this->assertSame(1.0, $source->degrees_of_freedom);
        $this->assertFalse($source->is_relative);
        $this->assertNull($source->coverage_factor);
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $page = $this->dossier();
        $this->assertEqualsWithDelta(4.05, $page['budget']['approved_result']['absolute'], 1e-10);
        $this->assertSame(2.025, $page['budget']['approved_result']['coverage_factor']);
        $this->assertTrue($page['versions'][0]['approved_by_submitter']);
        $this->assertSame(2, $page['versions'][0]['sources'][0]['readings_per_result']);
    }

    public function test_a_revision_cannot_relabel_the_previous_release_and_suspension_stops_result_use_immediately(): void
    {
        $this->source(['evidence' => null])->assertRedirect();
        $this->decision('submit')->assertJsonValidationErrors('basis');
        $this->decision('submit', ['basis' => 'Folha de trabalho 4.'])->assertRedirect();
        $review = today()->addDays(20)->toDateString();
        $this->decision('approve', ['review_due_at' => $review])->assertRedirect();
        $options = fn (): TestResponse => $this->getJson(route('results.uncertainty-options'))->assertOk();
        $revision = $options()->assertJsonPath('0.version', 1)->json('0.revision');
        $this->updateBudget(['unit' => 'cm', 'title' => 'Outro âmbito', 'matrix' => 'Aço', 'review_due_at' => today()->addYears(5)->toDateString()])->assertRedirect();
        $options()->assertJsonPath('0.title', 'Espessura de placas')->assertJsonPath('0.matrix', 'Vidro')
            ->assertJsonPath('0.approved_result.unit', 'mm')->assertJsonPath('0.revision', $revision);
        $this->assertSame('draft', $this->budget->refresh()->status);
        $revisionInProgress = $this->dossier()['budget'];
        $this->assertSame($review, $revisionInProgress['released_until']);
        $this->assertSame('soon', $revisionInProgress['review_state']);
        $this->decision('withdraw')->assertJsonValidationErrors('reason');
        $this->decision('withdraw', ['reason' => 'Referência em investigação.'])->assertRedirect();
        $options()->assertExactJson([]);
        $this->assertSame(0, $this->agenda()['counts']['budgets']);
        $this->decision('submit', ['basis' => 'Folha de trabalho 9.'])->assertJsonValidationErrors('approval');
        $source = $this->budget->sources()->sole();
        $this->assertSame('mm', $source->input_unit);
        $this->assertSame('unit_changed', $this->dossier()['components'][0]['issue']);
        $this->putJson(route('uncertainty-sources.update', $source), [
            'context_lab_id' => $this->lab->id, 'budget_revision' => $this->budget->refresh()->revision(),
            'revision' => $source->revision(), 'title' => 'Resolução', 'source_type' => 'equipment',
            'input_unit' => 'cm', 'value' => '0,025', 'distribution' => 'standard',
        ])->assertRedirect();
        $this->decision('submit', ['basis' => 'Folha de trabalho 9.'])->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $options()->assertJsonPath('0.version', 2)->assertJsonPath('0.approved_result.unit', 'cm');
        $this->assertSame([2, 1], array_column($this->dossier()['versions'], 'version'));
        $this->assertSame('mm', $this->dossier()['versions'][1]['scope']['unit']);
        $this->assertSame('Folha de trabalho 4.', $this->dossier()['versions'][1]['submission']['basis']);
        $this->assertStringStartsWith('%PDF', $this->get(route('uncertainty-budgets.pdf', $this->budget))->assertOk()->getContent());
        $this->travelTo(today()->addYear()->endOfDay());
        $options()->assertJsonCount(1);
        $this->travel(1)->days();
        $options()->assertExactJson([]);
        $this->assertSame(0, $this->agenda()['counts']['budgets']);
        $this->assertStringContainsString('atraso', $this->dossier()['budget']['release_issue']);
        $this->assertSame('due', $this->dossier()['budget']['review_state']);
    }

    public function test_chart_estimates_are_frozen_but_invalidated_by_changed_points_and_unresolved_signals(): void
    {
        $chart = ControlChart::factory()->create([
            'lab_id' => $this->lab->id, 'parameter_id' => $this->budget->parameter_id, 'unit' => 'mm',
            'method' => 'DIM-08', 'matrix' => 'Vidro', 'reference_value' => 10, 'reference_uncertainty' => 0.2,
        ]);
        foreach (range(0, 23) as $index) {
            ControlChartPoint::create(['control_chart_id' => $chart->id, 'measured_at' => today()->subDays(26 - $index),
                'value' => 10 + [0.2, -0.3, -0.2, 0.1, -0.2, 0.4][$index % 6]]);
        }
        $offer = $this->dossier()['evidence']['sources'][0];
        $this->assertNull($offer['url']);
        $this->assertNotNull($offer['issue']);
        $import = fn (array $choice, array $values = []): TestResponse => $this->source([
            'chart_id' => $chart->id, 'chart_component' => $choice['chart_component'], 'chart_revision' => $choice['chart_revision'],
            'title' => $choice['title'], 'value' => 777, ...$values,
        ]);
        $import($offer)->assertForbidden();
        $this->author->givePermissionTo(Permission::findOrCreate('view_control_charts', 'web'));
        $this->actingAs($this->author);
        [$precision, $bias] = $this->dossier()['evidence']['sources'];
        $this->assertNull($precision['issue']);
        $import($precision, ['chart_revision' => str_repeat('0', 64)])->assertJsonValidationErrors('control');
        $import($precision)->assertRedirect();
        $import($precision)->assertJsonValidationErrors('control');
        $import($bias)->assertRedirect();
        $source = $this->budget->sources()->first();
        $this->assertEqualsWithDelta($precision['value'], $source->value, 1e-10);
        $this->assertSame(23.0, $source->degrees_of_freedom);
        $this->assertSame(24, $source->control_snapshot['count']);
        $this->assertSame('chart-'.$chart->id, $source->control_key);
        $this->putJson(route('uncertainty-sources.update', $source), [
            'title' => 'Alterar leitura', 'source_type' => 'method', 'value' => 10, 'distribution' => 'standard',
            'context_lab_id' => $this->lab->id, 'budget_revision' => $this->budget->refresh()->revision(), 'revision' => $source->revision(),
        ])->assertJsonValidationErrors('control');
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $this->assertTrue($this->dossier()['budget']['released']);
        $page = $this->get(route('control-charts.show', $chart))->assertOk()->viewData('page')['props'];
        $this->assertSame($this->budget->reference(), $page['uncertaintyBudgets'][0]['reference']);
        $this->assertSame($chart->parameter_id, $page['budgetDraft']['scope']['parameter_id']);
        $this->assertSame('DIM-08', $page['budgetDraft']['scope']['method']);
        ControlChartPoint::create(['control_chart_id' => $chart->id, 'measured_at' => today()->subDays(2), 'value' => 10.1]);
        $this->assertTrue($this->dossier()['budget']['released']);
        $alarm = ControlChartPoint::create(['control_chart_id' => $chart->id, 'measured_at' => today()->subDay(), 'value' => 14]);
        $this->assertTrue($this->dossier()['budget']['control_review']);
        $this->getJson(route('results.uncertainty-options'))->assertExactJson([]);
        $this->assertSame('Orçamento suspenso · Rever o controlo interno', collect($this->agenda()['agenda'])->firstWhere('tool', 'budgets')['note']);
        $alarm->update(['excluded' => true, 'exclusion_reason' => 'Registo incorrecto.']);
        $this->assertTrue($this->dossier()['budget']['released']);
        $chart->points()->first()->update(['excluded' => true, 'exclusion_reason' => 'Conferência da série.']);
        $stale = $this->dossier();
        $this->assertFalse($stale['budget']['released']);
        $this->assertCount(2, $stale['budget']['control_issues']);
        $this->decision('submit')->assertJsonValidationErrors('approval');
    }

    public function test_reassignment_invalidates_both_budgets_and_a_changed_source_invalidates_a_submitted_decision(): void
    {
        $this->source()->assertRedirect();
        $source = $this->budget->sources()->sole();
        $other = UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->budget->parameter_id, 'unit' => 'cm'])->fresh();
        $before = $this->budget->refresh()->revision();
        $move = fn (string $previous) => $this->putJson(route('uncertainty-sources.update', $source), [
            'title' => $source->title, 'source_type' => $source->source_type, 'budget_id' => $other->id,
            'context_lab_id' => $this->lab->id, 'revision' => $source->revision(),
            'budget_revision' => $other->revision(), 'previous_budget_revision' => $previous,
        ]);
        $move(str_repeat('b', 64))->assertJsonValidationErrors('previous_budget_revision');
        $move($before)->assertJsonValidationErrors('sensitivity');
        $this->assertSame($this->budget->id, $source->fresh()->budget_id);
        $other->update(['unit' => 'mm']);
        $target = $other->refresh()->revision();
        $move($before)->assertRedirect();
        $this->assertNotSame($before, $this->budget->refresh()->revision());
        $this->assertNotSame($target, $other->refresh()->revision());
        $this->budget = $other;
        $this->decision('submit')->assertRedirect();
        $source->refresh()->update(['value' => 0.9]);
        $this->decision('approve')->assertJsonValidationErrors('approval');
        $this->assertNull($this->budget->fresh()->approved_at);
    }

    public function test_a_change_to_the_submitted_basis_or_previous_approved_scope_blocks_use_even_with_a_new_draft(): void
    {
        $this->source()->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->budget->refresh()->forceFill(['submission' => [...$this->budget->submission, 'conclusion' => 'Âmbito alargado.']])->save();
        $this->decision('approve')->assertJsonValidationErrors('approval');
        $this->decision('return', ['reason' => 'Confirmar a conclusão.'])->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $this->updateBudget(['unit' => 'cm'])->assertRedirect();
        $signed = $this->budget->refresh()->approval;
        $signed['scope']['matrix'] = 'Metal';
        $this->budget->forceFill(['approval' => $signed])->save();
        $this->getJson(route('results.uncertainty-options'))->assertOk()->assertExactJson([]);
        $this->assertStringContainsString('diferem', $this->dossier()['budget']['release_issue']);
    }

    public function test_an_approval_is_rolled_back_if_its_audit_record_is_incomplete(): void
    {
        $this->source()->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $before = $this->context();
        ISOActivityLog::creating(function (ISOActivityLog $entry): void {
            if ($entry->log_name === UncertaintyBudget::LOG && $entry->event === 'approved') {
                $entry->description = 'Registo incompleto';
            }
        });
        $this->decision('approve')->assertJsonValidationErrors('history');
        $this->assertSame($before, $this->context());
        $this->assertSame('submitted', $this->budget->status);
        $this->assertSame(0, $this->budget->approval_version);
        $this->assertSame([], $this->dossier()['versions']);
    }

    public function test_a_version_pdf_reproduces_the_original_labels_figures_and_raw_readings_after_revision_and_archive(): void
    {
        $this->source(['replicates' => [9, 10, 11], 'readings_per_result' => 1])->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $this->budget->parameter->update(['name' => 'Novo nome no catálogo']);
        $this->updateBudget(['title' => 'Outro título', 'fixed_factor' => '2,5', 'factor_reason' => 'Revisão DIM-08'])->assertRedirect();
        $this->source(['title' => 'Outra origem'])->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $url = fn (int $version): string => route('uncertainty-budgets.pdf', ['budget' => $this->budget->id, 'version' => $version]);
        $this->get($url(3))->assertNotFound();
        $this->get($url(0))->assertNotFound();
        $document = [];
        View::composer('PDFs.uncertainty-budget', function (BudgetView $view) use (&$document): void {
            $document = $view->getData();
        });
        $this->get($url(1))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(1, $document['documentRevision']);
        $this->assertTrue($document['superseded']);
        $this->assertCount(1, $document['sources']);
        $this->assertEquals(1, $document['result']['combined']);
        $html = view('PDFs.uncertainty-budget', $document)->render();
        foreach (['Rev. 1', 'Espessura de placas', '9 · 10 · 11', 'Versão substituída'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        foreach (['Outro título', 'Novo nome no catálogo', 'Outra origem'] as $label) {
            $this->assertStringNotContainsString($label, $html);
        }
        $this->deleteJson(route('uncertainty-budgets.destroy', $this->budget), $this->context())->assertRedirect();
        $this->get(route('uncertainty-budgets.pdf', $this->budget))->assertNotFound();
        $this->get($url(1))->assertOk();
        $this->author->revokePermissionTo('manage_uncertainty_sources');
        $this->get($url(1))->assertForbidden();
    }

    public function test_source_units_require_a_documented_coefficient_and_do_not_change_with_the_budget(): void
    {
        $base = ['input_unit' => 'µm', 'value' => 50];
        $this->source($base)->assertJsonValidationErrors('sensitivity');
        $this->source([...$base, 'sensitivity' => '0,001'])->assertJsonValidationErrors('estimation_method');
        $this->source([...$base, 'sensitivity' => '0,001', 'estimation_method' => 'Conversão de µm em mm.'])->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $this->assertEqualsWithDelta(0.1, $this->budget->refresh()->approved_result['absolute'], 1e-10);
        $this->assertSame('µm', $this->budget->approval['sources'][0]['input_unit']);
        $this->assertSame('mm', $this->budget->approval['sources'][0]['output_unit']);
        $this->updateBudget(['unit' => 'cm'])->assertRedirect();
        $this->assertNull($this->dossier()['budget']['result']['combined']);
        $this->assertTrue($this->dossier()['budget']['released']);
        $this->decision('submit')->assertJsonValidationErrors('approval');
    }

    public function test_an_earlier_source_without_recorded_units_keeps_the_original_unit_when_the_budget_changes(): void
    {
        $source = UncertaintySource::factory()->quantified(0.25)->create(['lab_id' => $this->lab->id, 'budget_id' => $this->budget->id]);
        $this->updateBudget(['unit' => 'cm'])->assertRedirect();
        $this->assertSame('mm', $source->refresh()->input_unit);
        $this->assertSame('unit_changed', $this->dossier()['components'][0]['issue']);
        $this->assertNull($this->dossier()['budget']['result']['reported']);
        $this->decision('submit')->assertJsonValidationErrors('approval');
    }

    public function test_a_source_plan_registers_only_selected_contributions_and_keeps_unmeasured_sources_out_of_the_total(): void
    {
        $this->assertArrayHasKey('calibration', $this->dossier()['sourcePrompts']);
        $initial = $this->context();
        $plan = fn (array $sources, array $extras = []) => $this->postJson(route('uncertainty-budgets.plan-sources', $this->budget), [
            ...$this->context(), 'sources' => $sources, ...$extras,
        ]);
        $plan([])->assertJsonValidationErrors('sources');
        $plan(['repeatability', 'repeatability'])->assertJsonValidationErrors('sources.0');
        $plan(['calibration', 'unknown'])->assertJsonValidationErrors('sources.1');
        $plan(['repeatability', 'calibration'], ['context_lab_id' => $this->lab->id + 1])->assertJsonValidationErrors('context_lab_id');
        $plan(['calibration', 'repeatability'], ['value' => 15])->assertRedirect();
        $plan(['resolution'], $initial)->assertJsonValidationErrors('revision');
        $plan(['resolution', 'calibration'])->assertJsonValidationErrors('sources');
        $page = $this->dossier();
        $this->assertArrayNotHasKey('calibration', $page['sourcePrompts']);
        $this->assertSame(['equipment', 'method'], array_column($page['sources'], 'source_type'));
        $this->assertSame(2, $page['budget']['result']['missing']);
        $this->assertNull($page['budget']['result']['reported']);
        $this->decision('submit')->assertJsonValidationErrors('approval');
        $this->assertSame(2, $this->budget->sources()->count());
        foreach ($this->budget->sources()->get() as $source) {
            $this->assertSame($this->budget->parameter_id, $source->parameter_id);
            $this->assertNull($source->value);
            $this->assertSame(1, $source->history()->withoutGlobalScopes()->where('event', 'created')->count());
        }
    }

    public function test_inconsistent_older_links_never_expose_a_different_laboratory_in_a_budget_or_approval(): void
    {
        $other = VAPLab::factory()->create();
        $foreign = InventoryItem::create(['lab_id' => $other->id, 'name' => 'Instrumento externo']);
        $local = InventoryItem::create(['lab_id' => $this->lab->id, 'name' => 'Instrumento interno']);
        UncertaintySource::factory()->quantified(99)->create([
            'lab_id' => $other->id, 'budget_id' => $this->budget->id, 'title' => 'Fonte externa',
        ]);
        $source = UncertaintySource::factory()->quantified(0.5)->create([
            'lab_id' => $this->lab->id, 'budget_id' => $this->budget->id, 'inventory_item_id' => $foreign->id,
            'evidence' => 'Certificado 20',
        ]);
        $page = $this->dossier();
        $this->assertSame([$source->id], array_column($page['sources'], 'id'));
        $this->assertNull($page['sources'][0]['inventory_item']);
        $this->assertSame(0.5, $page['budget']['result']['combined']);
        $this->assertStringContainsString('equipamento', implode(' ', $page['budget']['problems']));
        $this->get(route('uncertainty-sources.index'))->assertOk()->assertDontSee('Fonte externa')->assertDontSee('Instrumento externo');
        $this->decision('submit')->assertJsonValidationErrors('approval');

        $this->putJson(route('uncertainty-sources.update', $source), [
            'context_lab_id' => $this->lab->id, 'budget_revision' => $this->budget->refresh()->revision(),
            'revision' => $page['sources'][0]['revision'], 'title' => 'Calibração', 'source_type' => 'equipment', 'inventory_item_id' => $local->id,
        ])->assertRedirect();
        $this->decision('submit')->assertRedirect();
        $this->decision('approve')->assertRedirect();
        $this->assertSame(['Instrumento interno'], array_column($this->dossier()['versions'][0]['sources'], 'equipment'));
    }

    public function test_copy_and_archive_are_atomic_when_a_source_write_is_vetoed(): void
    {
        $this->source()->assertRedirect();
        $source = $this->budget->sources()->sole();
        UncertaintySource::saving(static fn (UncertaintySource $record): ?bool => $record->lab_id === $source->lab_id ? false : null);

        $this->postJson(route('uncertainty-budgets.duplicate', $this->budget), $this->context())->assertConflict();
        $this->assertSame(1, UncertaintyBudget::where('lab_id', $this->lab->id)->count());
        $this->deleteJson(route('uncertainty-budgets.destroy', $this->budget), $this->context())->assertConflict();
        $this->assertFalse($this->budget->refresh()->trashed());
        $this->assertSame($this->budget->id, $source->refresh()->budget_id);
    }
}
