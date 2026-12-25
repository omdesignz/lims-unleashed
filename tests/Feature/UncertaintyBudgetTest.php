<?php

namespace Tests\Feature;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\ISOActivityLog;
use App\Models\Parameter;
use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class UncertaintyBudgetTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $manager;

    private Parameter $parameter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
        $this->manager = $this->member('manage_uncertainty_sources');
        $this->parameter = Parameter::query()->create(['code' => 'PB', 'name' => 'Chumbo', 'price' => 1, 'active' => true]);
        $this->actingAs($this->manager)->withSession(['active_lab_id' => $this->lab->id]);
    }

    public function test_a_budget_is_opened_filled_and_approved(): void
    {
        $this->post(route('uncertainty-budgets.store'), [
            'context_lab_id' => $this->lab->id, 'title' => 'Chumbo em água', 'parameter_id' => $this->parameter->id, 'unit' => 'µg/L', 'level' => '10,0',
            'range_min' => '1', 'range_max' => '50', 'expression' => 'relative', 'target_uncertainty' => '12,5',
        ])->assertSessionHasNoErrors();
        $budget = UncertaintyBudget::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame(10.0, $budget->level);

        $this->approve($budget)->assertSessionHasErrors('approval');
        $this->source($budget, ['value' => '0,3', 'distribution' => 'standard']);
        $pending = $this->source($budget, ['title' => 'Por medir']);
        $this->approve($budget)->assertSessionHasErrors('approval');
        $this->put(route('uncertainty-sources.update', $pending), [...$this->context($budget), 'revision' => $pending->revision(), 'title' => 'Padrão', 'source_type' => 'reference_material', 'budget_id' => $budget->id, 'value' => '8', 'is_relative' => true, 'distribution' => 'normal', 'coverage_factor' => '2'])
            ->assertSessionHasNoErrors();

        $this->approve($budget)->assertSessionHasNoErrors();

        $budget->refresh();
        $this->assertSame(UncertaintyBudget::APPROVED, $budget->status);
        $this->assertSame($this->manager->id, $budget->approved_by_id);
        $this->assertEqualsWithDelta(10.0, $budget->approved_result['relative'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $budget->approved_result['absolute'], 1e-9);
        $this->get(route('uncertainty-budgets.show', $budget))->assertInertia(fn (Assert $page) => $page
            ->component('QMS/UncertaintyBudget')->where('budget.status', 'approved')->has('sources', 2)->has('components', 2)->where('history.0.description', 'Aprovou o orçamento'));
        $this->assertStringStartsWith('%PDF', $this->get(route('uncertainty-budgets.pdf', $budget))->assertOk()->getContent());
    }

    public function test_a_change_reopens_an_approved_budget_without_touching_what_was_approved(): void
    {
        $budget = $this->approved();
        $approved = $budget->approved_result;
        $source = $budget->sources()->first();

        $this->put(route('uncertainty-sources.update', $source), [...$this->context($budget), 'revision' => $source->revision(), 'title' => $source->title, 'source_type' => 'method', 'budget_id' => $budget->id, 'value' => '0.9', 'distribution' => 'standard'])->assertSessionHasNoErrors();

        $this->assertSame(UncertaintyBudget::DRAFT, $budget->refresh()->status);
        $this->assertSame($approved, $budget->approved_result);
        $this->assertSame('reopened', ISOActivityLog::withoutGlobalScopes()->where('subject_type', $budget->getMorphClass())->where('subject_id', $budget->id)->latest('id')->value('event'));

        $this->approve($budget)->assertSessionHasNoErrors();
        $this->change($budget, ['notes' => 'Só uma nota'])->assertSessionHasNoErrors();
        $this->assertSame(UncertaintyBudget::APPROVED, $budget->refresh()->status);
        $this->change($budget, ['level' => '20'])->assertSessionHasNoErrors();
        $this->assertSame(UncertaintyBudget::DRAFT, $budget->refresh()->status);
    }

    public function test_an_uncertainty_above_the_maximum_needs_a_written_reason(): void
    {
        $budget = UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'target_uncertainty' => 0.5]);
        UncertaintySource::factory()->quantified(0.4)->create(['lab_id' => $this->lab->id, 'budget_id' => $budget->id]);

        $this->approve($budget)->assertSessionHasErrors('exception_reason');
        $this->change($budget, ['notes' => 'Aceite para rastreio; o limite legal é 5 mg/L.', 'target_uncertainty' => '0.5'])->assertSessionHasNoErrors();
        $this->approve($budget)->assertSessionHasErrors('exception_reason');
        $this->approve($budget, 'Utilização limitada ao rastreio.')->assertSessionHasNoErrors();
    }

    public function test_a_stale_or_foreign_budget_is_refused(): void
    {
        $budget = $this->approved();
        $foreign = UncertaintyBudget::factory()->create();
        $stale = $budget->revision();
        $this->change($budget, ['notes' => 'Outra versão']);

        $this->post(route('uncertainty-budgets.approve', $budget), [...$this->decision(), 'revision' => $stale])->assertSessionHasErrors('revision');
        $this->get(route('uncertainty-budgets.show', $foreign))->assertNotFound();
        $this->get(route('uncertainty-budgets.pdf', $foreign))->assertNotFound();
        $this->post(route('uncertainty-budgets.approve', $foreign), [...$this->decision(), 'revision' => $foreign->refresh()->revision()])->assertNotFound();
        $this->post(route('uncertainty-sources.store'), ['title' => 'X', 'source_type' => 'method', 'budget_id' => $foreign->id])->assertSessionHasErrors('budget_id');

        $this->actingAs($this->member('view_parameters'));
        $this->get(route('uncertainty-budgets.show', $budget))->assertInertia(fn (Assert $page) => $page->where('canManage', false)->missing('loose')->missing('parameters'));
        $this->post(route('uncertainty-budgets.store'), ['context_lab_id' => $this->lab->id, 'title' => 'X', 'expression' => 'absolute'])->assertForbidden();
        $this->actingAs($this->member('insert_results'))->get(route('uncertainty-budgets.show', $budget))->assertForbidden();
    }

    public function test_a_copy_is_a_draft_with_the_same_sources_and_archiving_keeps_them(): void
    {
        $budget = $this->approved();

        $this->post(route('uncertainty-budgets.duplicate', $budget), ['context_lab_id' => $this->lab->id, 'revision' => $budget->revision()])->assertSessionHasNoErrors();
        $copy = UncertaintyBudget::query()->where('lab_id', $this->lab->id)->whereKeyNot($budget->id)->sole();
        $this->assertSame([UncertaintyBudget::DRAFT, null, 1], [$copy->status, $copy->approved_result, $copy->sources()->count()]);

        $this->delete(route('uncertainty-budgets.destroy', $copy), ['context_lab_id' => $this->lab->id, 'revision' => $copy->revision()])->assertRedirect(route('uncertainty-sources.index'));
        $this->assertSoftDeleted($copy);
        $this->assertSame(1, UncertaintySource::query()->where('lab_id', $this->lab->id)->whereNull('budget_id')->count());
        $this->assertSame(UncertaintyBudget::APPROVED, $budget->refresh()->status);
    }

    public function test_control_charts_are_offered_as_sources_and_set_against_the_budget(): void
    {
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id, 'unit' => 'mg/L', 'reference_value' => 10, 'reference_uncertainty' => 0.2]);
        foreach (range(1, 24) as $index) {
            ControlChartPoint::query()->create(['control_chart_id' => $chart->id, 'measured_at' => today()->subDays(24 - $index), 'value' => 10 + ($index % 2 ? 0.5 : -0.5)]);
        }
        $this->get(route('uncertainty-sources.index'))->assertInertia(fn (Assert $page) => $page->has('uncovered', 1)->where('uncovered.0.id', $this->parameter->id));

        $budget = UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id]);

        $this->get(route('uncertainty-sources.index'))->assertInertia(fn (Assert $page) => $page->has('uncovered', 0));
        $evidence = $this->get(route('uncertainty-budgets.show', $budget))->viewData('page')['props']['evidence'];
        $this->assertSame(['chart-'.$chart->id, 'chart-bias-'.$chart->id], array_column($evidence['sources'], 'key'));
        $this->assertEqualsWithDelta(0.5108, $evidence['sources'][0]['value'], 0.001);
        $this->assertSame(23, $evidence['sources'][0]['degrees_of_freedom']);
        $this->assertCount(1, $evidence['comparisons']);
    }

    public function test_results_are_offered_only_what_was_approved_here(): void
    {
        $budget = $this->approved();
        UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id]);
        $analyst = $this->member('insert_results');

        $this->actingAs($analyst)->getJson(route('results.uncertainty-options'))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $budget->id)->assertJsonPath('0.parameter_id', $this->parameter->id)->assertJsonPath('0.approved_result.unit', 'mg/L');
        $this->actingAs($this->member('view_parameters'))->getJson(route('results.uncertainty-options'))->assertForbidden();
    }

    private function member(string $permission): User
    {
        $user = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['user_id' => $user->id, 'lab_id' => $this->lab->id]);
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return $user;
    }

    private function approved(): UncertaintyBudget
    {
        $budget = UncertaintyBudget::factory()->create(['lab_id' => $this->lab->id, 'parameter_id' => $this->parameter->id]);
        UncertaintySource::factory()->quantified(0.4)->create(['lab_id' => $this->lab->id, 'budget_id' => $budget->id]);
        $this->approve($budget)->assertSessionHasNoErrors();

        return $budget->refresh();
    }

    /** @return array<string,mixed> */
    private function context(UncertaintyBudget $budget): array
    {
        return ['context_lab_id' => $this->lab->id, 'budget_revision' => $budget->refresh()->revision()];
    }

    /** @return array<string,mixed> */
    private function decision(): array
    {
        return ['context_lab_id' => $this->lab->id, 'review_due_at' => today()->addYear()->toDateString(),
            'review_note' => 'Origem dos dados e valores confirmados.', 'confirmed' => true];
    }

    private function approve(UncertaintyBudget $budget, ?string $exception = null): TestResponse
    {
        $submission = $this->post(route('uncertainty-budgets.submit', $budget), ['context_lab_id' => $this->lab->id,
            'revision' => $budget->refresh()->revision(), 'conclusion' => 'Adequado ao âmbito indicado.',
            'independent_sources' => true, 'basis' => 'Caderno de registos 103.', 'exception_reason' => $exception]);
        if ($budget->refresh()->status !== UncertaintyBudget::SUBMITTED) {
            return $submission;
        }

        return $this->post(route('uncertainty-budgets.approve', $budget), [...$this->decision(), 'revision' => $budget->revision()]);
    }

    /** @param array<string, mixed> $values */
    private function change(UncertaintyBudget $budget, array $values): TestResponse
    {
        $budget->refresh();

        return $this->put(route('uncertainty-budgets.update', $budget), [
            ...$budget->only(['title', 'parameter_id', 'method', 'matrix', 'unit', 'level', 'range_min', 'range_max', 'expression', 'target_uncertainty', 'notes']), ...$values,
            'context_lab_id' => $this->lab->id, 'revision' => $budget->revision(),
        ]);
    }

    /** @param array<string, mixed> $values */
    private function source(UncertaintyBudget $budget, array $values): UncertaintySource
    {
        $this->post(route('uncertainty-sources.store'), $values + [...$this->context($budget), 'title' => 'Repetibilidade', 'source_type' => 'method', 'budget_id' => $budget->id])->assertSessionHasNoErrors();

        return $budget->sources()->reorder('id', 'desc')->first();
    }
}
